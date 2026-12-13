<?php

namespace App\Services;

use App\Models\Application;
use App\Models\Deployment;
use App\Models\KumaMonitor;
use Illuminate\Support\Facades\Cache;

class StackKumaMonitoring
{
    public const PATH_PATTERN = '#^/(?:[A-Za-z0-9_~-][A-Za-z0-9._~-]*(?:/[A-Za-z0-9_~-][A-Za-z0-9._~-]*)*/?)?$#D';

    // A redirect confirms an HTTP response, not the health of its destination.
    // Do not follow arbitrary redirects from the monitored application.
    private const ACCEPTED_HTTP_CODES = ['200-299', '301', '302', '303', '307', '308'];
    public function status(Application $app): array
    {
        $config = app(KumaMonitoring::class)->settings();
        $monitor = KumaMonitor::where('application_id', $app->id)->first();
        if (! $config['enabled'] || ! $config['controlToken']) {
            return ['state' => 'not_configured'];
        }
        if (! $monitor) {
            return ['state' => $config['autoRegister'] ? 'pending' : 'not_configured'];
        }
        $fresh = $monitor->present && $monitor->observed_at?->gte(now()->subMinutes(3))
            && $monitor->checked_at?->gte(now()->subSeconds(max(180, $monitor->interval * 3)));
        $state = ! $monitor->present ? 'unknown' : (! $monitor->active ? 'paused' : (! $fresh ? 'unknown' : ([0 => 'down', 1 => 'up', 2 => 'pending', 3 => 'maintenance'][$monitor->status] ?? 'unknown')));

        return ['state' => $state, 'ping' => $state === 'up' ? $monitor->ping : null,
            'uptime24h' => $fresh ? $monitor->uptime_24h : null];
    }

    public function reconcile(): void
    {
        $config = app(KumaMonitoring::class)->settings();
        if (! $config['enabled'] || ! $config['controlToken'] || ! $config['autoRegister']) {
            return;
        }
        $lock = Cache::lock('kuma:stack-reconcile', 60);
        if (! $lock->get()) {
            return;
        }
        $socket = app(KumaSocket::class);
        try {
            $socket->authenticate($config['controlToken']);
            $socket->awaitMonitorList();
            $apps = Application::withTrashed()->where('engine', 'coolify')->get();
            foreach ($apps as $app) {
                try {
                    $this->sync($socket, $app);
                } catch (\Throwable) {
                    logger()->warning('Stackmonitor kon niet worden gesynchroniseerd.', ['applicationId' => $app->id]);
                }
            }
        } catch (\Throwable) {
            logger()->warning('Kuma-stackmonitoring is niet bereikbaar.');
        } finally {
            $socket->close();
            $lock->release();
        }
    }

    private function sync(KumaSocket $socket, Application $app): void
    {
        $marker = '[olympra-stack:'.$app->id.']';
        $matches = array_filter($socket->monitors, fn ($m) => str_ends_with($m['name'] ?? '', ' '.$marker));
        $local = KumaMonitor::where('application_id', $app->id)->first();
        abort_if(count($matches) > 1, 409);
        $remote = reset($matches);
        // Never mutate a monitor merely because a saved ID happens to match.
        abort_if($local && isset($socket->monitors[$local->id]) && (int) ($remote['id'] ?? 0) !== (int) $local->id, 409);
        if ($remote) {
            abort_if(KumaMonitor::whereKey((int) $remote['id'])->where(fn ($q) => $q->whereNotNull('server_id')->orWhere(fn ($q) => $q->whereNotNull('application_id')->where('application_id', '!=', $app->id)))->exists(), 409);
        }
        if ($app->trashed()) {
            if ($remote) {
                abort_unless(($remote['type'] ?? '') === 'http', 409);
                $result = $socket->call('deleteMonitor', [(int) $remote['id']]);
                abort_unless(($result['ok'] ?? false) === true, 502);
            }
            $local?->delete();

            return;
        }
        $route = app(StackRouting::class)->shape($app);
        $url = ($route['state'] ?? '') === 'configured' && ($route['exposure'] ?? null) === ($route['appliedExposure'] ?? null) ? ($route['url'] ?? null) : null;
        $path = $app->monitor_path ?? '/';
        if ($url && $path !== '/') {
            abort_unless(strlen($path) <= 200 && preg_match(self::PATH_PATTERN, $path), 422);
            $url = rtrim($url, '/').$path;
        }
        $deployed = Deployment::where('application_id', $app->id)->where('action', 'deploy')->where('state', 'succeeded')->exists();
        $latest = Deployment::where('application_id', $app->id)->where('state', 'succeeded')->whereIn('action', ['deploy', 'coolify:start', 'coolify:stop', 'coolify:restart'])->latest()->orderByDesc('id')->first();
        $active = $url && $deployed && $latest?->action !== 'coolify:stop';
        if (! $remote && ! $active) {
            return;
        }
        if ($remote) {
            abort_unless(($remote['type'] ?? '') === 'http', 409);
            $id = (int) $remote['id'];
            if ($url && (($remote['url'] ?? null) !== $url || ($remote['accepted_statuscodes'] ?? null) !== self::ACCEPTED_HTTP_CODES || (int) ($remote['maxredirects'] ?? -1) !== 0)) {
                $details = $socket->call('getMonitor', [$id]);
                $monitor = $details['monitor'] ?? [];
                abort_unless(($details['ok'] ?? false) === true && (int) ($monitor['id'] ?? 0) === $id && str_ends_with($monitor['name'] ?? '', ' '.$marker), 409);
                if (($monitor['url'] ?? null) !== $url || ($monitor['accepted_statuscodes'] ?? null) !== self::ACCEPTED_HTTP_CODES || (int) ($monitor['maxredirects'] ?? -1) !== 0) {
                    $result = $socket->call('editMonitor', [[...$monitor, 'url' => $url, 'method' => 'GET', 'maxredirects' => 0, 'accepted_statuscodes' => self::ACCEPTED_HTTP_CODES]]);
                    abort_unless(($result['ok'] ?? false) === true, 502);
                }
            }
            if ((bool) ($remote['active'] ?? false) !== (bool) $active) {
                $result = $socket->call($active ? 'resumeMonitor' : 'pauseMonitor', [$id]);
                abort_unless(($result['ok'] ?? false) === true, 502);
            }
        } else {
            $result = $socket->call('add', [[
                'name' => mb_substr('Olympra · '.$app->slug, 0, 100).' '.$marker,
                'description' => $marker, 'type' => 'http', 'url' => $url, 'method' => 'GET', 'maxredirects' => 0,
                'interval' => 60, 'retryInterval' => 60, 'resendInterval' => 0, 'maxretries' => 1, 'timeout' => 10,
                'active' => true, 'accepted_statuscodes' => self::ACCEPTED_HTTP_CODES, 'notificationIDList' => [], 'parent' => null,
                'kafkaProducerBrokers' => [], 'kafkaProducerSaslOptions' => [], 'conditions' => [], 'rabbitmqNodes' => [],
            ]]);
            abort_unless(($result['ok'] ?? false) && is_numeric($result['monitorID'] ?? null), 502);
            $id = (int) $result['monitorID'];
        }
        if ($local && (int) $local->id !== $id) {
            $local->delete();
        }
        KumaMonitor::updateOrCreate(['id' => $id], ['name' => mb_substr('Olympra · '.$app->slug, 0, 100).' '.$marker,
            'type' => 'http', 'application_id' => $app->id]);
    }
}
