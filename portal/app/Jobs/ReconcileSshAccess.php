<?php

namespace App\Jobs;

use App\Services\AutomaticSshAccess;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;

class ReconcileSshAccess implements ShouldQueue
{
    use Queueable;

    public int $timeout = 800;

    public int $tries = 1;

    /**
     * Execute the job.
     */
    public function handle(AutomaticSshAccess $policy): void
    {
        $lock = Cache::lock('ssh-policy:reconcile', 840);
        if (! $lock->get()) {
            return;
        }
        try {
            $policy->reconcile();
        } finally {
            $lock->release();
        }
    }
}
