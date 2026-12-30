<?php

namespace App\Console\Commands;

use App\Models\Client;
use App\Services\Warehouse\Backup;
use Illuminate\Console\Command;
use Throwable;

/** php artisan warehouse:backup [cliente] [--verify] */
class BackupRun extends Command
{
    protected $signature = 'warehouse:backup {client? : slug; sin nombre respalda todos} {--verify : Al terminar, releer el respaldo y confirmar que esta intacto}';

    protected $description = 'Respalda los buckets (solo lo nuevo) y la base del panel en WAREHOUSE_BACKUP_PATH';

    public const STATUS_FILE = 'app/private/ultimo-respaldo.json';

    public function handle(): int
    {
        $clients = Client::when($this->argument('client'), fn ($q, $slug) => $q->where('slug', $slug))->orderBy('slug')->get();
        if ($this->argument('client') && $clients->isEmpty()) {
            $this->error('No existe ese cliente.');

            return self::FAILURE;
        }
        $failed = [];
        try {
            $backup = new Backup;
        } catch (Throwable $e) {
            return $this->finish([$e->getMessage()]);
        }

        foreach ($clients as $c) {
            $t = microtime(true);
            try {
                $r = $backup->client($c);
                $this->info(sprintf('%s: %d versiones, %d nuevas (%.2f GB) en %d s.', $c->slug, $r['versions'], $r['new'], $r['bytes'] / 1024 ** 3, microtime(true) - $t));
                if ($this->option('verify')) {
                    $bad = $backup->verify($c->bucket);
                    $bad ? $failed[] = "$c->slug: ".count($bad).' archivos con problema. '.$bad[0] : $this->info("$c->slug: respaldo releido, todo intacto.");
                }
                if ($n = $backup->prune($c->bucket, config('warehouse.backup_days'))) {
                    $this->line("$c->slug: se quitaron $n versiones que ya no usa ningun respaldo vigente.");
                }
            } catch (Throwable $e) {
                $failed[] = "$c->slug: ".$e->getMessage();
            }
        }
        try {
            $file = $backup->panelDatabase();
            $file ? $this->info("Base del panel: $file") : $this->warn('La base del panel no es SQLite: respaldala con sus propias herramientas.');
        } catch (Throwable $e) {
            $failed[] = 'base del panel: '.$e->getMessage();
        }

        return $this->finish($failed);
    }

    private function finish(array $failed): int
    {
        foreach ($failed as $f) {
            $this->error($f);
        }
        if (! $this->argument('client')) {
            $file = storage_path(self::STATUS_FILE);
            $last = is_file($file) ? json_decode(file_get_contents($file), true) : [];
            file_put_contents($file, json_encode([
                'at' => now()->toIso8601String(),
                'errors' => $failed,
                'last_ok' => $failed ? ($last['last_ok'] ?? null) : now()->toIso8601String(),
            ]));
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
