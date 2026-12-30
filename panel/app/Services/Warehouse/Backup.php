<?php

namespace App\Services\Warehouse;

use App\Models\Client;
use Aws\CommandPool;
use Aws\Exception\AwsException;
use Aws\S3\S3Client;
use Closure;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Respaldo incremental de los buckets a una carpeta (de preferencia, montada desde OTRO equipo).
 *
 *   clientes/<bucket>/datos/ab/<id>          contenido de cada version, una sola vez
 *   clientes/<bucket>/indice.jsonl           id -> sha256, tamano, tipo y metadatos
 *   clientes/<bucket>/copias/<fecha>.jsonl   foto completa del bucket (archivos, versiones y borrados)
 *   panel/<fecha>.sqlite                     base de datos del panel
 *
 * Una version de S3 nunca cambia, asi que cada noche solo se bajan las nuevas.
 */
class Backup
{
    private string $root;

    public function __construct(?string $root = null)
    {
        $root ??= config('warehouse.backup_path');
        if (! $root) {
            throw new RuntimeException('Falta WAREHOUSE_BACKUP_PATH en el .env del panel.');
        }
        // La carpeta debe existir: si es un disco remoto sin montar, crearla llenaria el disco local sin avisar.
        if (! is_dir($root)) {
            throw new RuntimeException("No existe la carpeta de respaldo $root (¿disco sin montar?).");
        }
        $this->root = rtrim($root, '/\\');
    }

    // ---------- Respaldar ----------

    /** @return array{snapshot: string, versions: int, new: int, bytes: int} */
    public function client(Client $client, ?Closure $progress = null): array
    {
        $s3 = $client->warehouse()->s3();
        $dir = $this->dir($client->bucket);
        $this->ensureDir("$dir/copias");
        $index = $this->index($dir);

        $entries = [];
        $missing = [];
        foreach ($s3->getPaginator('ListObjectVersions', ['Bucket' => $client->bucket]) as $page) {
            foreach ($page['Versions'] ?? [] as $v) {
                $id = sha1($v['Key']."\n".$v['VersionId']."\n".$v['ETag']);
                $entries[] = $e = [
                    'key' => $v['Key'], 'version' => $v['VersionId'], 'latest' => (bool) $v['IsLatest'],
                    'at' => $v['LastModified']->format('Y-m-d\TH:i:s.vP'), 'id' => $id, 'size' => (int) $v['Size'], 'etag' => trim($v['ETag'], '"'),
                ];
                if (! isset($index[$id]) || ! is_file($this->blob($dir, $id)) || filesize($this->blob($dir, $id)) !== $e['size']) {
                    $missing[$id] = $e;
                }
            }
            foreach ($page['DeleteMarkers'] ?? [] as $d) {
                $entries[] = ['key' => $d['Key'], 'version' => $d['VersionId'], 'latest' => (bool) $d['IsLatest'],
                    'at' => $d['LastModified']->format('Y-m-d\TH:i:s.vP'), 'deleted' => true];
            }
        }

        [$bytes, $gone] = $this->download($s3, $client->bucket, $dir, $missing, $progress);

        // Versiones que el motor borro (regla de antiguedad) mientras corria el respaldo.
        $entries = array_filter($entries, fn ($e) => ! isset($e['id']) || ! isset($gone[$e['id']]));
        $name = now()->format('Ymd-His');
        $this->writeAtomic("$dir/copias/$name.jsonl", implode('', array_map(fn ($e) => $this->json($e), $entries)));

        return ['snapshot' => $name, 'versions' => count($entries), 'new' => count($missing) - count($gone), 'bytes' => $bytes];
    }

    private function download(S3Client $s3, string $bucket, string $dir, array $missing, ?Closure $progress): array
    {
        $bytes = 0;
        $gone = $errors = [];
        $index = fopen("$dir/indice.jsonl", 'ab');

        $commands = function () use ($s3, $bucket, $dir, $missing) {
            foreach ($missing as $id => $e) {
                $this->ensureDir(dirname($this->blob($dir, $id)));
                yield $id => $s3->getCommand('GetObject', [
                    'Bucket' => $bucket, 'Key' => $e['key'], 'VersionId' => $e['version'],
                    '@http' => ['sink' => $this->blob($dir, $id).'.tmp', 'timeout' => 0],
                ]);
            }
        };
        (new CommandPool($s3, $commands(), [
            'concurrency' => 6,
            'preserve_iterator_keys' => true,
            'fulfilled' => function ($r, $id) use ($s3, $bucket, $dir, $missing, $index, &$bytes, &$errors, $progress) {
                $e = $missing[$id];
                $r['Body']->close();
                $tmp = $this->blob($dir, $id).'.tmp';
                if ($error = $this->checkDownload($s3, $bucket, $e, $tmp)) {
                    $errors[] = "{$e['key']}: $error";
                    @unlink($tmp);

                    return;
                }
                $sha = hash_file('sha256', $tmp);
                if (! rename($tmp, $this->blob($dir, $id))) {
                    $errors[] = "{$e['key']}: no se pudo guardar en el respaldo";

                    return;
                }
                fwrite($index, $this->json(['id' => $id, 'sha256' => $sha, 'size' => $e['size'], 'type' => $r['ContentType'] ?? null, 'meta' => $r['Metadata'] ?? []]));
                $bytes += $e['size'];
                $progress && $progress($e, $bytes);
            },
            'rejected' => function ($reason, $id) use ($missing, $dir, &$gone, &$errors) {
                @unlink($this->blob($dir, $id).'.tmp');
                if ($reason instanceof AwsException && $reason->getStatusCode() === 404) {
                    $gone[$id] = true;

                    return;
                }
                $errors[] = $missing[$id]['key'].': '.(is_object($reason) && method_exists($reason, 'getMessage') ? $reason->getMessage() : 'error desconocido');
            },
        ]))->promise()->wait();
        fclose($index);

        if ($errors) {
            throw new RuntimeException(count($errors).' archivos no se pudieron respaldar. Primero: '.mb_strimwidth($errors[0], 0, 300, '...'));
        }

        return [$bytes, $gone];
    }

    /** Compara lo descargado con el ETag del motor (MD5, o MD5 por partes si se subio asi). */
    private function checkDownload(S3Client $s3, string $bucket, array $e, string $file): ?string
    {
        clearstatcache(true, $file);
        if (filesize($file) !== $e['size']) {
            return 'llego incompleto';
        }
        if (preg_match('/^[0-9a-f]{32}$/', $e['etag'])) {
            return md5_file($file) === $e['etag'] ? null : 'llego danado (MD5 distinto)';
        }
        if (preg_match('/^[0-9a-f]{32}-\d+$/', $e['etag'])) {
            $get = ['Bucket' => $bucket, 'Key' => $e['key'], 'VersionId' => $e['version'], '@http' => ['stream' => true, 'timeout' => 0]];
            // El tamano de la primera parte; RustFS solo lo da con GET, no con HEAD.
            $first = $s3->getObject($get + ['PartNumber' => 1]);
            $part = (int) $first['ContentLength'];
            $first['Body']->close();
            if ($part > 0 && Transfer::multipartEtag($file, $part) === $e['etag']) {
                return null;
            }

            // Otro programa pudo usar partes de tamanos distintos: se compara contra una segunda lectura.
            $again = hash_init('sha256');
            $body = $s3->getObject($get)['Body'];
            while (! $body->eof()) {
                hash_update($again, $body->read(1024 * 1024));
            }

            return hash_final($again) === hash_file('sha256', $file) ? null : 'llego danado (dos lecturas distintas)';
        }

        return null; // ETag que no es MD5: queda la comprobacion de tamano.
    }

    public function panelDatabase(): ?string
    {
        if (DB::connection()->getDriverName() !== 'sqlite') {
            return null; // Con PostgreSQL o MySQL se respalda con sus propias herramientas.
        }
        $this->ensureDir("$this->root/panel");
        $file = "$this->root/panel/".now()->format('Ymd-His').'.sqlite';
        DB::statement('VACUUM INTO ?', [$file]);

        return $file;
    }

    // ---------- Comprobar y limpiar ----------

    /** Relee el respaldo completo y confirma que cada archivo sigue intacto. @return string[] errores */
    public function verify(string $bucket, ?string $snapshot = null): array
    {
        $dir = $this->dir($bucket);
        $index = $this->index($dir);
        $errors = [];
        foreach ($this->snapshot($bucket, $snapshot) as $e) {
            if (! isset($e['deleted']) && $error = $this->checkBlob($dir, $index, $e)) {
                $errors[] = "{$e['key']}: $error";
            }
        }

        return $errors;
    }

    private function checkBlob(string $dir, array $index, array $e): ?string
    {
        $file = $this->blob($dir, $e['id']);
        if (! isset($index[$e['id']]) || ! is_file($file)) {
            return 'falta en el respaldo';
        }

        return hash_file('sha256', $file) === $index[$e['id']]['sha256'] ? null : 'danado en el respaldo';
    }

    /** Quita fotos con mas de N dias (siempre deja la ultima) y el contenido que ya ninguna foto usa. */
    public function prune(string $bucket, int $days): int
    {
        $dir = $this->dir($bucket);
        $limit = now()->subDays($days)->format('Ymd-His');
        $names = $this->snapshots($bucket);
        array_pop($names);
        $old = array_filter($names, fn ($n) => $n < $limit);
        if (! $old) {
            return 0;
        }
        foreach ($old as $n) {
            unlink("$dir/copias/$n.jsonl");
        }

        $used = [];
        foreach ($this->snapshots($bucket) as $n) {
            foreach ($this->snapshot($bucket, $n) as $e) {
                isset($e['id']) && $used[$e['id']] = true;
            }
        }
        $removed = 0;
        $keep = '';
        foreach ($this->index($dir) as $id => $row) {
            if (isset($used[$id])) {
                $keep .= $this->json($row);
            } elseif (@unlink($this->blob($dir, $id))) {
                $removed++;
            }
        }
        $this->writeAtomic("$dir/indice.jsonl", $keep);

        return $removed;
    }

    // ---------- Restaurar ----------

    /**
     * Reconstruye un bucket, con todas sus versiones y borrados en el orden original.
     *
     * @return array{objects: int, bytes: int}
     */
    public function restore(string $bucket, Warehouse $w, string $target, ?string $snapshot = null, ?Closure $progress = null): array
    {
        $dir = $this->dir($bucket);
        $index = $this->index($dir);
        $entries = iterator_to_array($this->snapshot($bucket, $snapshot), false);

        if ($w->bucketExists($target) && ! $this->isEmpty($w, $target)) {
            throw new RuntimeException("El bucket $target ya tiene archivos. Restaura a uno nuevo con --to para no mezclar.");
        }
        $w->provisionBucket($target);

        // De la version mas vieja a la mas nueva de cada archivo; la vigente siempre al final.
        $byKey = [];
        foreach ($entries as $e) {
            $byKey["k{$e['key']}"][] = $e;
        }
        foreach ($byKey as &$list) {
            usort($list, fn ($a, $b) => [$a['latest'], strtotime($a['at']), $a['at']] <=> [$b['latest'], strtotime($b['at']), $b['at']]);
        }
        unset($list);

        $bytes = $objects = 0;
        $errors = [];
        $transfer = new Transfer($w->s3());
        // Vuelta 1: primera version de cada archivo; vuelta 2: la segunda... asi va en paralelo sin perder el orden.
        for ($round = 0; $batch = array_filter(array_map(fn ($l) => $l[$round] ?? null, $byKey)); $round++) {
            $uploads = function () use ($batch, $dir, $index, &$errors) {
                foreach ($batch as $e) {
                    if (isset($e['deleted'])) {
                        continue;
                    }
                    if ($error = $this->checkBlob($dir, $index, $e)) {
                        $errors[] = "{$e['key']}: $error";

                        continue;
                    }
                    $file = $this->blob($dir, $e['id']);
                    yield ['file' => $file, 'key' => $e['key'], 'size' => $e['size'], 'etag' => Transfer::expectedEtag($file, $e['size']),
                        'params' => array_filter(['ContentType' => $index[$e['id']]['type'], 'Metadata' => $index[$e['id']]['meta']])];
                }
            };
            $transfer->upload($target, $uploads(), function ($item, $error) use (&$bytes, &$objects, &$errors, $progress) {
                if ($error) {
                    $errors[] = "{$item['key']}: $error";

                    return;
                }
                $objects++;
                $bytes += $item['size'];
                $progress && $progress($objects, $bytes);
            });
            foreach ($batch as $e) {
                if (isset($e['deleted'])) {
                    $w->delete($target, $e['key']);
                }
            }
        }
        if ($errors) {
            throw new RuntimeException(count($errors).' archivos no se restauraron. Primero: '.mb_strimwidth($errors[0], 0, 300, '...'));
        }

        return compact('objects', 'bytes');
    }

    private function isEmpty(Warehouse $w, string $bucket): bool
    {
        $r = $w->s3()->listObjectVersions(['Bucket' => $bucket, 'MaxKeys' => 1]);

        return empty($r['Versions']) && empty($r['DeleteMarkers']);
    }

    // ---------- Archivos del respaldo ----------

    /** @return string[] de la mas vieja a la mas nueva */
    public function snapshots(string $bucket): array
    {
        $names = array_map(fn ($f) => basename($f, '.jsonl'), glob($this->dir($bucket).'/copias/*.jsonl') ?: []);
        sort($names);

        return $names;
    }

    private function snapshot(string $bucket, ?string $name): iterable
    {
        $name ??= collect($this->snapshots($bucket))->last() ?? '';
        $file = $this->dir($bucket)."/copias/$name.jsonl";
        if ($name === '' || ! is_file($file)) {
            throw new RuntimeException("No hay respaldo de $bucket".($name ? " con fecha $name." : '.'));
        }

        return $this->lines($file);
    }

    private function index(string $dir): array
    {
        $index = [];
        if (is_file("$dir/indice.jsonl")) {
            foreach ($this->lines("$dir/indice.jsonl") as $row) {
                $index[$row['id']] = $row;
            }
        }

        return $index;
    }

    private function lines(string $file): iterable
    {
        $in = fopen($file, 'rb');
        while (($line = fgets($in)) !== false) {
            // Una linea cortada (apagon a media escritura) se ignora: ese archivo se vuelve a bajar.
            if (is_array($row = json_decode($line, true))) {
                yield $row;
            }
        }
        fclose($in);
    }

    private function json(array $row): string
    {
        return json_encode($row, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)."\n";
    }

    private function dir(string $bucket): string
    {
        return "$this->root/clientes/$bucket";
    }

    private function blob(string $dir, string $id): string
    {
        return "$dir/datos/".substr($id, 0, 2)."/$id";
    }

    private function ensureDir(string $dir): void
    {
        if (! is_dir($dir) && ! mkdir($dir, 0750, true) && ! is_dir($dir)) {
            throw new RuntimeException("No se pudo crear $dir");
        }
    }

    private function writeAtomic(string $file, string $content): void
    {
        if (file_put_contents("$file.tmp", $content) !== strlen($content) || ! rename("$file.tmp", $file)) {
            throw new RuntimeException("No se pudo escribir $file");
        }
    }
}
