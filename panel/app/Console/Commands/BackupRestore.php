<?php

namespace App\Console\Commands;

use App\Models\Client;
use App\Services\Warehouse\Backup;
use App\Services\Warehouse\ClientProvisioner;
use App\Services\Warehouse\Warehouse;
use Illuminate\Console\Command;
use Throwable;

/**
 * php artisan warehouse:restore cli-sofimex                      (el bucket debe estar vacio o no existir)
 * php artisan warehouse:restore cli-sofimex --to=ensayo-sofimex  (ensayo, sin tocar el original)
 */
class BackupRestore extends Command
{
    protected $signature = 'warehouse:restore {bucket} {--to= : Bucket destino} {--snapshot= : Fecha, como 20261230-023000} {--list : Ver los respaldos que hay} {--engine=}';

    protected $description = 'Reconstruye un bucket desde el respaldo, con todas sus versiones';

    public function handle(ClientProvisioner $provisioner): int
    {
        $bucket = $this->argument('bucket');
        try {
            $backup = new Backup;
            if ($this->option('list')) {
                $this->line(implode("\n", $backup->snapshots($bucket)) ?: 'Sin respaldos.');

                return self::SUCCESS;
            }
            $target = $this->option('to') ?: $bucket;
            $t = microtime(true);
            $w = Warehouse::engine($this->option('engine'));
            $r = $backup->restore($bucket, $w, $target, $this->option('snapshot'), function ($n, $bytes) {
                if ($n % 1000 === 0) {
                    $this->line(sprintf('  %d versiones, %.2f GB', $n, $bytes / 1024 ** 3));
                }
            });
            $w->applyVersionRules($target, config('warehouse.version_days'), config('warehouse.max_versions'));
            // El limite se pierde junto con el bucket original.
            $client = Client::where('bucket', $target)->first();
            if ($client?->supportsKeys()) {
                $provisioner->applyQuota($client, $client->quota_bytes);
            }
            $this->info(sprintf('%s listo: %d versiones, %.2f GB, verificadas, en %d s.', $target, $r['objects'], $r['bytes'] / 1024 ** 3, microtime(true) - $t));
        } catch (Throwable $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
