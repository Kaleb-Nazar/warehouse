<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/** Crea (o resetea) un usuario del panel interno. Imprime una contrasena generada. */
class AdminCreate extends Command
{
    protected $signature = 'warehouse:admin-create {email} {--name=Admin}';

    protected $description = 'Crea un usuario del panel interno con contrasena aleatoria';

    public function handle(): int
    {
        $password = Str::password(20, symbols: false);
        User::updateOrCreate(
            ['email' => $this->argument('email')],
            ['name' => $this->option('name'), 'password' => Hash::make($password)]
        );
        $this->info('Usuario listo: '.$this->argument('email'));
        $this->line("Contrasena: $password");

        return self::SUCCESS;
    }
}
