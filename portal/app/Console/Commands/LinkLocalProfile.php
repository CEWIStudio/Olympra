<?php

namespace App\Console\Commands;

use App\Models\Application;
use App\Models\Deployment;
use App\Services\LocalProfileHost;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

class LinkLocalProfile extends Command
{
    protected $signature = 'olympra:local-profile {application} {active} {--link}';
    protected $description = 'Controleer een lokaal Compose-profiel en koppel het desgewenst aan de actieve versie';

    public function handle(LocalProfileHost $host): int
    {
        return Cache::lock('stack-reservation', 60)->block(3, function () use ($host) {
            $app = Application::findOrFail($this->argument('application'));
            $jobs = Deployment::where('application_id', $app->id)->where('server_id', $app->server_id);
            if ($app->auto_deploy || isset($app->provider_data['promotionSource'])
                || (clone $jobs)->whereIn('state', ['queued', 'running', 'submitted'])->exists()
                || ! $jobs->where('action', 'deploy')->where('state', 'succeeded')->exists()) {
                $this->error('Controleer automatische uitrol, promoties en de deploymentgeschiedenis.');
                return self::FAILURE;
            }
            $app->provider_data = [...$app->provider_data, 'localProfile' => true];
            $active = $this->argument('active');
            if ($host->inspect($app, $active)['commit'] !== $active) {
                $this->error('De actieve versie wijkt af.');
                return self::FAILURE;
            }
            if ($this->option('link')) {
                $app->saveOrFail();
            }
            $this->info(($this->option('link') ? 'Gekoppeld' : 'Gecontroleerd').' · '.$app->slug.' · '.$active);
            return self::SUCCESS;
        });
    }
}
