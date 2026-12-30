<?php

namespace App\Console\Commands;

use App\Models\Client;
use App\Services\Warehouse\ClientProvisioner;
use Illuminate\Console\Command;

/** php artisan warehouse:client-key sofimex */
class ClientKey extends Command
{
    protected $signature = 'warehouse:client-key {client : slug del cliente} {--force : No pedir confirmacion}';

    protected $description = 'Genera una llave nueva para un cliente y anula la anterior';

    public function handle(ClientProvisioner $provisioner): int
    {
        $client = Client::where('slug', $this->argument('client'))->firstOrFail();
        if ($client->access_key && ! $this->option('force')
            && ! $this->confirm("La llave actual ({$client->access_key}) dejara de funcionar en cuanto se cree la nueva. ¿Seguir?")) {
            return self::FAILURE;
        }
        $credentials = $provisioner->rotateKey($client);
        $this->line("Para el .env del proyecto (el secreto solo se muestra esta vez):\n");
        $this->line($provisioner->envBlock($client, $credentials));

        return self::SUCCESS;
    }
}
