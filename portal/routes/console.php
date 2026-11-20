<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('olympra:inventory-collect')->everyMinute()->withoutOverlapping(10);

Schedule::command('olympra:monitoring-poll')->everyMinute()->withoutOverlapping(10);
Schedule::command('olympra:ssh-reconcile')->everyMinute()->withoutOverlapping(10);
Schedule::command('olympra:coolify-poll')->everyMinute()->withoutOverlapping(10);
