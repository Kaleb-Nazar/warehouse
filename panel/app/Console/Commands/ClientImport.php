<?php

namespace App\Console\Commands;

use App\Models\Client;
use App\Services\Warehouse\Transfer;
use FilesystemIterator;
use GuzzleHttp\Psr7\MimeType;
use Illuminate\Console\Command;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * Copia una carpeta a la bodega y comprueba archivo por archivo. Se puede repetir: lo que ya esta igual se salta.
 *   php artisan warehouse:import sofimex C:\ruta\archivos --prefix=archivos/
 */
class ClientImport extends Command
{
    protected $signature = 'warehouse:import {client : slug del cliente} {path : carpeta local} {--prefix= : carpeta destino dentro del bucket} {--dry-run : Solo decir que haria}';

    protected $description = 'Copia una carpeta a la bodega, con verificacion y sin repetir lo que ya esta';

    public function handle(): int
    {
        $client = Client::where('slug', $this->argument('client'))->firstOrFail();
        $base = realpath($this->argument('path'));
        if (! $base || ! is_dir($base)) {
            $this->error('No existe la carpeta '.$this->argument('path'));

            return self::FAILURE;
        }
        $prefix = $this->option('prefix') ? trim($this->option('prefix'), '/').'/' : '';
        $s3 = $client->warehouse()->s3();
        $t0 = microtime(true);

        $existing = [];
        foreach ($s3->getPaginator('ListObjectsV2', ['Bucket' => $client->bucket, 'Prefix' => $prefix]) as $page) {
            foreach ($page['Contents'] ?? [] as $o) {
                $existing[$o['Key']] = [(int) $o['Size'], trim($o['ETag'], '"')];
            }
        }

        $files = [];
        $total = 0;
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($base, FilesystemIterator::SKIP_DOTS)) as $f) {
            if ($f->isFile() && ! $f->isLink()) {
                $files[Transfer::keyFor($base, $f->getPathname(), $prefix)] = [$f->getPathname(), $f->getSize()];
                $total += $f->getSize();
            }
        }
        $this->info(sprintf('%d archivos, %s. En la bodega ya hay %d bajo "%s".', count($files), $this->size($total), count($existing), $prefix));

        $skipped = $uploaded = 0;
        $bytes = 0;
        $errors = [];
        $pending = function () use ($files, $existing, &$skipped) {
            foreach ($files as $key => [$path, $size]) {
                $key = (string) $key;
                $etag = Transfer::expectedEtag($path, $size);
                if (($existing[$key] ?? null) === [$size, $etag]) {
                    $skipped++;

                    continue;
                }
                yield ['file' => $path, 'key' => $key, 'size' => $size, 'etag' => $etag,
                    'params' => ['ContentType' => MimeType::fromFilename($path) ?? 'application/octet-stream']];
            }
        };

        if ($this->option('dry-run')) {
            $n = 0;
            foreach ($pending() as $item) {
                $n++;
                $bytes += $item['size'];
            }
            $this->info("Se subirian $n archivos ({$this->size($bytes)}); $skipped ya estan iguales.");

            return self::SUCCESS;
        }

        (new Transfer($s3))->upload($client->bucket, $pending(), function (array $item, ?string $error) use (&$uploaded, &$bytes, &$errors) {
            if ($error) {
                $errors[] = [$item['key'], mb_strimwidth($error, 0, 200, '...')];

                return;
            }
            $bytes += $item['size'];
            if (++$uploaded % 500 === 0) {
                $this->line("  $uploaded subidos, {$this->size($bytes)}");
            }
        });
        $client->refreshUsage();

        $sec = max(0.001, microtime(true) - $t0);
        $this->info(sprintf('Subidos y verificados: %d (%s) en %d s (%.0f MB/s). Ya estaban iguales: %d. Con error: %d.',
            $uploaded, $this->size($bytes), $sec, $bytes / 1048576 / $sec, $skipped, count($errors)));
        if ($errors) {
            $this->table(['Archivo', 'Error'], array_slice($errors, 0, 50));
            $this->error('Repite el mismo comando: solo sube lo que falta.');

            return self::FAILURE;
        }

        return self::SUCCESS;
    }

    private function size(int $b): string
    {
        return number_format($b / 1024 ** 3, 2).' GB';
    }
}
