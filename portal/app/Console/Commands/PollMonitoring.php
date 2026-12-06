<?php

namespace App\Console\Commands;

use App\Services\KumaMonitoring;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('olympra:monitoring-poll')]
#[Description('Collect Kuma heartbeats and process explicitly queued VM monitors')]
class PollMonitoring extends Command
{
    public function handle(KumaMonitoring $kuma): int
    {
        $kuma->registerPending();
        app(\App\Services\StackKumaMonitoring::class)->reconcile();
        $kuma->poll();
        $this->info('Kuma-monitoringcyclus afgerond.');

        return self::SUCCESS;
    }
}
