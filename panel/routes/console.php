<?php

use Illuminate\Support\Facades\Schedule;

// En el servidor basta un cron cada minuto: php artisan schedule:run
$alert = config('warehouse.alert_email');

$backup = Schedule::command('warehouse:backup')->dailyAt('02:30')->withoutOverlapping(1440);
$check = Schedule::command('warehouse:check')->dailyAt('08:00');

if ($alert) {
    $backup->emailOutputOnFailure($alert);
    $check->emailOutputOnFailure($alert);
}
