<?php

namespace App\Services\Warehouse;

use Aws\CommandPool;
use Aws\S3\MultipartUploader;
use Aws\S3\S3Client;
use Closure;
use RuntimeException;
use Throwable;

/**
 * Sube archivos locales y comprueba cada uno: el ETag que devuelve el motor es el MD5 de lo que guardo,
 * y se compara con el MD5 calculado aqui. Lo usan la importacion de carpetas y la restauracion de respaldos.
 */
class Transfer
{
    private const CONCURRENCY = 8;

    public function __construct(private S3Client $s3) {}

    /** ETag que debe dar el motor: MD5 simple, o "MD5 de los MD5"-N si va por partes. */
    public static function expectedEtag(string $file, int $size): string
    {
        $part = Warehouse::partSize($size);

        return $size <= $part ? md5_file($file) : self::multipartEtag($file, $part);
    }

    public static function multipartEtag(string $file, int $partSize): string
    {
        $in = fopen($file, 'rb');
        $digests = '';
        $n = 0;
        while (! feof($in)) {
            $ctx = hash_init('md5');
            $read = hash_update_stream($ctx, $in, $partSize);
            if ($read === 0) {
                break;
            }
            $digests .= hash_final($ctx, true);
            $n++;
        }
        fclose($in);

        return md5($digests).'-'.$n;
    }

    /**
     * @param  iterable<array{file: string, key: string, size: int, etag: string, params?: array}>  $items
     * @param  Closure(array $item, ?string $error): void  $done
     */
    public function upload(string $bucket, iterable $items, Closure $done): void
    {
        $big = [];
        $inFlight = [];
        $commands = function () use ($items, $bucket, &$big, &$inFlight) {
            $i = 0;
            foreach ($items as $item) {
                if ($item['size'] > Warehouse::partSize($item['size'])) {
                    $big[] = $item;

                    continue;
                }
                $inFlight[$i] = $item;
                yield $i++ => $this->s3->getCommand('PutObject', ['Bucket' => $bucket, 'Key' => $item['key'], 'SourceFile' => $item['file']] + ($item['params'] ?? []));
            }
        };

        (new CommandPool($this->s3, $commands(), [
            'concurrency' => self::CONCURRENCY,
            'fulfilled' => function ($result, $i) use (&$inFlight, $done) {
                $this->finish($inFlight[$i], $result['ETag'] ?? '', $done);
                unset($inFlight[$i]);
            },
            'rejected' => function ($reason, $i) use (&$inFlight, $done) {
                $done($inFlight[$i], $reason instanceof Throwable ? $reason->getMessage() : 'error desconocido');
                unset($inFlight[$i]);
            },
        ]))->promise()->wait();

        foreach ($big as $item) {
            try {
                $result = (new MultipartUploader($this->s3, $item['file'], [
                    'bucket' => $bucket,
                    'key' => $item['key'],
                    'part_size' => Warehouse::partSize($item['size']),
                    'concurrency' => self::CONCURRENCY / 2,
                    'params' => $item['params'] ?? [],
                ]))->upload();
                $this->finish($item, $result['ETag'] ?? '', $done);
            } catch (Throwable $e) {
                $done($item, $e->getMessage());
            }
        }
    }

    private function finish(array $item, string $etag, Closure $done): void
    {
        $etag = trim($etag, '"');
        $done($item, $etag === $item['etag'] ? null : "el motor guardo algo distinto (ETag $etag, se esperaba {$item['etag']})");
    }

    /** Lee la llave S3 de una ruta local sin escapar de la carpeta base. */
    public static function keyFor(string $base, string $path, string $prefix = ''): string
    {
        $rel = str_replace('\\', '/', substr($path, strlen(rtrim($base, '/\\')) + 1));
        if (! mb_check_encoding($rel, 'UTF-8')) {
            throw new RuntimeException('Nombre de archivo que no es UTF-8: '.bin2hex($rel));
        }

        return $prefix.$rel;
    }
}
