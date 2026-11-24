<?php

use App\Services\PersonalSshKeys;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Artisan::command('olympra:ssh-keys-prune', function (PersonalSshKeys $keys) {
    $keys->prune();
})->purpose('Ruim verlopen tijdelijke SSH-sleutels op');

Schedule::command('olympra:inventory-collect')->everyMinute()->withoutOverlapping(10);

Schedule::command('olympra:monitoring-poll')->everyMinute()->withoutOverlapping(10);
Schedule::command('olympra:ssh-reconcile')->everyMinute()->withoutOverlapping(10);
Schedule::command('olympra:coolify-poll')->everyMinute()->withoutOverlapping(10);

Artisan::command('olympra:database-revocations', function () {
    app(\App\Services\TestDatabaseAccessService::class)->retryRevocations();
})->purpose('Trek openstaande persoonlijke databasetoegang in');

Schedule::command('olympra:database-revocations')->everyMinute()->withoutOverlapping()->runInBackground();
