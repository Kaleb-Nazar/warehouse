<?php

namespace App\Console\Commands;

use App\Services\Warehouse\Warehouse;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Paso 1 del plan: probar en cada motor subir, descargar, versionar, restaurar y enlaces temporales.
 *   php artisan warehouse:engine-test            (los dos motores)
 *   php artisan warehouse:engine-test rustfs
 */
class EngineTest extends Command
{
    protected $signature = 'warehouse:engine-test {engine?* : rustfs, seaweedfs} {--keep : No borrar el bucket de prueba}';

    protected $description = 'Prueba de punta a punta de un motor S3 (versiones, restaurar, URLs prefirmadas, lifecycle)';

    public function handle(): int
    {
        $engines = $this->argument('engine') ?: array_keys(config('warehouse.engines'));
        $summary = [];

        foreach ($engines as $engine) {
            $this->newLine();
            $this->info("=== $engine ===");
            $summary[$engine] = $this->runChecks(Warehouse::engine($engine));
        }

        $this->newLine();
        $checks = array_keys(reset($summary) ?: []);
        $this->table(
            array_merge(['Prueba'], array_keys($summary)),
            array_map(fn ($c) => array_merge([$c], array_map(fn ($r) => $r[$c] ?? '-', $summary)), $checks)
        );

        return self::SUCCESS;
    }

    private function runChecks(Warehouse $w): array
    {
        $bucket = 'prueba-'.date('His').'-'.substr(md5(uniqid()), 0, 4);
        $key = 'docs/contrato final (v).txt';
        $r = [];

        $step = function (string $name, callable $fn) use (&$r) {
            $t = microtime(true);
            try {
                $out = $fn();
                $ok = $out !== false;
                $r[$name] = ($ok ? 'OK' : 'FALLA').($out && is_string($out) ? " ($out)" : '');
            } catch (Throwable $e) {
                $r[$name] = 'ERROR: '.mb_strimwidth($e->getMessage(), 0, 90, '...');
            }
            $this->line(sprintf('  %-28s %s  [%d ms]', $name, $r[$name], (microtime(true) - $t) * 1000));
        };

        $v1 = $v2 = null;

        $step('crear bucket + versiones', function () use ($w, $bucket) {
            $w->provisionBucket($bucket);

            return $w->versioningStatus($bucket) === 'Enabled' ? 'Enabled' : false;
        });

        $step('subir v1', function () use ($w, $bucket, $key, &$v1) {
            $v1 = $w->put($bucket, $key, 'version uno', 'text/plain');

            return $v1 !== '' && $v1 !== 'null';
        });

        $step('subir v2 (mismo nombre)', function () use ($w, $bucket, $key, &$v1, &$v2) {
            $v2 = $w->put($bucket, $key, 'version DOS', 'text/plain');

            return $v2 !== '' && $v2 !== $v1;
        });

        $step('listar versiones', function () use ($w, $bucket, $key) {
            $n = count($w->versions($bucket, $key));

            return $n === 2 ? "$n versiones" : false;
        });

        $step('descargar version vieja', fn () => $w->get($bucket, $key, $v1) === 'version uno');

        $step('restaurar v1', function () use ($w, $bucket, $key, $v1) {
            $w->restoreVersion($bucket, $key, $v1);

            return $w->get($bucket, $key) === 'version uno' && count($w->versions($bucket, $key)) === 3;
        });

        $step('borrar y recuperar', function () use ($w, $bucket, $key, $v2) {
            $w->delete($bucket, $key); // deja una marca de borrado
            $hasMarker = collect($w->versions($bucket, $key))->contains('IsDeleteMarker', true);
            $w->restoreVersion($bucket, $key, $v2);

            return $hasMarker && $w->get($bucket, $key) === 'version DOS';
        });

        $step('URL prefirmada GET', function () use ($w, $bucket, $key, $v1) {
            $res = Http::get($w->presignedGet($bucket, $key, $v1, 5));

            return $res->ok() && $res->body() === 'version uno';
        });

        $step('URL prefirmada PUT', function () use ($w, $bucket) {
            $url = $w->presignedPut($bucket, 'subida/directa.bin', 'application/octet-stream', 5);
            $body = random_bytes(256 * 1024);
            $put = Http::withBody($body, 'application/octet-stream')->put($url);

            return $put->successful() && $w->get($bucket, 'subida/directa.bin') === $body;
        });

        $step('archivo binario 5 MB intacto', function () use ($w, $bucket) {
            $body = random_bytes(5 * 1024 * 1024);
            $w->put($bucket, 'binario/5mb.bin', $body);

            return hash('sha256', $w->get($bucket, 'binario/5mb.bin')) === hash('sha256', $body);
        });

        $step('regla de versiones viejas', fn () => $w->applyVersionRules($bucket, config('warehouse.version_days'), config('warehouse.max_versions')) ? 'lifecycle aceptado' : false);

        $step('espacio usado', function () use ($w, $bucket) {
            $u = $w->usage($bucket);

            return sprintf('%s en %d versiones', number_format($u['bytes'] / 1048576, 2).' MB', $u['versions']);
        });

        if (! $this->option('keep')) {
            $this->purge($w, $bucket);
        }

        return $r;
    }

    private function purge(Warehouse $w, string $bucket): void
    {
        try {
            $s3 = $w->s3();
            foreach ($s3->getPaginator('ListObjectVersions', ['Bucket' => $bucket]) as $page) {
                foreach (array_merge($page['Versions'] ?? [], $page['DeleteMarkers'] ?? []) as $v) {
                    $s3->deleteObject(['Bucket' => $bucket, 'Key' => $v['Key'], 'VersionId' => $v['VersionId']]);
                }
            }
            $s3->deleteBucket(['Bucket' => $bucket]);
        } catch (Throwable $e) {
            $this->warn("  No se pudo borrar $bucket: ".$e->getMessage());
        }
    }
}
