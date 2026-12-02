<?php

use App\Services\PersonalSshKeys;
use App\Models\ManagedServer;
use App\Services\AutomaticSshAccess;
use App\Services\VmManagementTarget;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Artisan::command('olympra:ssh-keys-prune', function (PersonalSshKeys $keys) {
    $keys->prune();
})->purpose('Ruim verlopen tijdelijke SSH-sleutels op');

Artisan::command('olympra:hub-ssh-policy', function (AutomaticSshAccess $access, PersonalSshKeys $keys) {
    $hub = ManagedServer::where('host', 'host.docker.internal')->firstOrFail();
    $this->line(json_encode(['olympra_users' => $keys->accounts($access->grants($hub))], JSON_THROW_ON_ERROR));
})->purpose('Exporteer persoonlijke SSH-rechten voor de lokale hub');

Artisan::command('olympra:ssh-host-key {server : Geregistreerd VM-adres}', function (VmManagementTarget $target) {
    $server = ManagedServer::where('host', $this->argument('server'))->sole();
    [, , $key] = $target->inspect($server, true);
    $host = $server->port === 22 ? $server->host : '['.$server->host.']:'.$server->port;
    $this->line($host.' '.$key);
})->purpose('Exporteer de via Proxmox geverifieerde SSH-hostsleutel');

Artisan::command('olympra:pgadmin-branding {host : Olympra server-ID van de Test-databasehost}', function () {
    app(\App\Services\TestDatabaseHost::class)->enableBranding(\App\Models\Setting::current(), $this->argument('host'));
    $this->info('Olympra-branding is gekoppeld aan pgAdmin.');
})->purpose('Koppel een bestaande Test-databasehost aan de Olympra-branding');

Schedule::command('olympra:inventory-collect')->everyMinute()->withoutOverlapping(10);

Schedule::command('olympra:monitoring-poll')->everyMinute()->withoutOverlapping(10);
Schedule::command('olympra:ssh-reconcile')->everyMinute()->withoutOverlapping(10);
Schedule::command('olympra:coolify-poll')->everyMinute()->withoutOverlapping(10);

Artisan::command('olympra:database-revocations', function () {
    app(\App\Services\TestDatabaseAccessService::class)->retryRevocations();
})->purpose('Trek openstaande persoonlijke databasetoegang in');

Schedule::command('olympra:database-revocations')->everyMinute()->withoutOverlapping()->runInBackground();
