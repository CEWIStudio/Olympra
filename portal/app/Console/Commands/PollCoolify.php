<?php

namespace App\Console\Commands;

use App\Services\CoolifyIntegration;
use Illuminate\Console\Command;

class PollCoolify extends Command
{
    protected $signature = 'olympra:coolify-poll';

    protected $description = 'Refresh submitted Coolify deployment states';

    public function handle(CoolifyIntegration $integration): int
    {
        $this->info('Bijgewerkte Coolify-deployments: '.$integration->poll());
        $this->info('Bijgewerkte stackstatussen: '.$integration->refreshStatuses());

        return self::SUCCESS;
    }
}
