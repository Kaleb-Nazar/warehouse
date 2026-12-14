<?php

namespace App\Console\Commands;

use App\Services\Warehouse\ClientProvisioner;
use Illuminate\Console\Command;

/** php artisan warehouse:client-create "Cliente Piloto" --quota=40 */
class ClientCreate extends Command
{
    protected $signature = 'warehouse:client-create {name} {--quota= : Limite en GB} {--engine= : rustfs | seaweedfs}';

    protected $description = 'Da de alta un cliente: bucket privado con versiones y reglas';

    public function handle(ClientProvisioner $provisioner): int
    {
        $res = $provisioner->create($this->argument('name'), $this->option('quota') ? (int) $this->option('quota') : null, $this->option('engine'));
        $c = $res['client'];
        $cfg = config("warehouse.engines.{$c->engine}");

        $this->info("Cliente listo: {$c->name}");
        $this->table(['Dato', 'Valor'], [
            ['Motor', $c->engine],
            ['Endpoint S3', $cfg['public_endpoint']],
            ['Bucket', $c->bucket],
            ['Region', config('warehouse.region')],
            ['Limite', round($c->quota_bytes / 1024 ** 3).' GB'],
            ['Versiones', "ultimas {$c->max_versions}, borrar viejas a los {$c->version_days} dias"],
            ['Regla aplicada en el motor', $res['lifecycle'] ? 'si' : 'NO (revisar)'],
        ]);
        $this->warn('Llaves propias por cliente: pendiente hasta elegir motor (ver docs/02-decisiones.md).');

        return self::SUCCESS;
    }
}
