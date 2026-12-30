<?php

namespace App\Console\Commands;

use App\Services\Warehouse\ClientProvisioner;
use Illuminate\Console\Command;
use InvalidArgumentException;

/** php artisan warehouse:client-create "Cliente Piloto" --quota=40 */
class ClientCreate extends Command
{
    protected $signature = 'warehouse:client-create {name} {--quota= : Limite en GB} {--engine= : rustfs | seaweedfs}';

    protected $description = 'Da de alta un cliente: bucket privado con versiones, limite de espacio y su propia llave';

    public function handle(ClientProvisioner $provisioner): int
    {
        try {
            $res = $provisioner->create($this->argument('name'), $this->option('quota') ? (int) $this->option('quota') : null, $this->option('engine'));
        } catch (InvalidArgumentException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
        $c = $res['client'];

        $this->info("Cliente listo: {$c->name}");
        $this->table(['Dato', 'Valor'], [
            ['Motor', $c->engine],
            ['Bucket', $c->bucket],
            ['Limite', round($c->quota_bytes / 1024 ** 3).' GB'],
            ['Versiones', "conserva las ultimas {$c->max_versions}; las demas se borran a los {$c->version_days} dias"],
            ['Regla aceptada por el motor', $res['lifecycle'] ? 'si' : 'NO (revisar)'],
        ]);
        if ($res['credentials']) {
            $this->line("\nPara el .env del proyecto (el secreto solo se muestra esta vez):\n");
            $this->line($provisioner->envBlock($c, $res['credentials']));
        } else {
            $this->warn("Sin llave propia: {$c->engine} no la soporta en este panel.");
        }

        return self::SUCCESS;
    }
}
