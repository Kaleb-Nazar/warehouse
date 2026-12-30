<?php

namespace App\Console\Commands;

use App\Models\Client;
use App\Services\Warehouse\Warehouse;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Throwable;

/** Revision diaria: motor, disco, respaldo y limites. Termina con error si algo necesita atencion. */
class WarehouseCheck extends Command
{
    protected $signature = 'warehouse:check';

    protected $description = 'Actualiza el espacio usado y avisa si el motor, el disco, el respaldo o un cliente necesitan atencion';

    public function handle(): int
    {
        $problems = self::problems(refresh: true);
        foreach ($problems as $p) {
            $this->error($p);
        }
        $problems || $this->info('Todo en orden.');

        return $problems ? self::FAILURE : self::SUCCESS;
    }

    /** @return string[] */
    public static function problems(bool $refresh = false): array
    {
        $out = [];
        if ($refresh) {
            try {
                Warehouse::engine()->listBuckets();
                Client::all()->each->refreshUsage();
            } catch (Throwable $e) {
                $out[] = 'El motor no responde: '.mb_strimwidth($e->getMessage(), 0, 200, '...');
            }
        }

        $path = config('warehouse.data_path');
        if ($path && ($free = @disk_free_space($path)) !== false && $free < config('warehouse.min_free_gb') * 1024 ** 3) {
            $out[] = sprintf('Quedan %.0f GB libres en %s.', $free / 1024 ** 3, $path);
        }

        if (! config('warehouse.backup_path')) {
            $out[] = 'Los respaldos no estan configurados (WAREHOUSE_BACKUP_PATH).';
        } else {
            $file = storage_path(BackupRun::STATUS_FILE);
            $s = is_file($file) ? json_decode(file_get_contents($file), true) : [];
            if (empty($s['last_ok'])) {
                $out[] = 'Todavia no hay ningun respaldo completo.';
            } elseif (Carbon::parse($s['last_ok'])->lt(now()->subHours(36))) {
                $out[] = 'El ultimo respaldo completo fue '.Carbon::parse($s['last_ok'])->locale('es')->diffForHumans().'.';
            }
            if (! empty($s['errors'])) {
                $out[] = 'El ultimo respaldo tuvo errores: '.$s['errors'][0];
            }
        }

        foreach (Client::all() as $c) {
            if ($c->usagePercent() >= 90) {
                $out[] = "{$c->name} usa {$c->usagePercent()}% de su limite.";
            }
        }

        return $out;
    }
}
