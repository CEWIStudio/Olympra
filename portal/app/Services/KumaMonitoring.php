<?php

namespace App\Services;

use App\Models\AuditEvent;
use App\Models\KumaMonitor;
use App\Models\KumaSample;
use App\Models\ManagedServer;
use App\Models\Setting;
use App\Models\User;
use App\Models\VmProvision;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class KumaMonitoring
{
    private const HUB_HEALTH_URL = 'http://app:8000/up';

    public function settings(): array
    {
        return array_replace(['enabled' => false, 'autoRegister' => true, 'controlToken' => ''], Setting::current()['kuma'] ?? []);
    }

    public function poll(): void
    {
        $config = $this->settings();
        if (! $config['enabled'] || ! $config['controlToken']) {
            return;
        }
        $lock = Cache::lock('kuma:poll', 90);
        if (! $lock->get()) {
            return;
        }
        $socket = app(KumaSocket::class);
        try {
            $socket->authenticate($config['controlToken']);
            $this->ingest($socket);
            $this->migrateLegacyNames($socket);
        } catch (\Throwable) {
            Cache::put('kuma:health', ['ok' => false, 'observedAt' => now()->toIso8601String(), 'error' => 'Kuma kon niet worden uitgelezen. Controleer de service en koppel zo nodig opnieuw.'], now()->addDays(2));
        } finally {
            $socket->close();
            $lock->release();
        }
    }

    public function ingest(KumaSocket $socket): void
    {
        $socket->awaitMonitorList();
        $rows = app(KumaMetrics::class)->normalize($socket);
        abort_if(count($rows) > 1000, 502, 'Te veel Kuma-monitors voor deze koppeling.');
        DB::transaction(function () use ($rows): void {
            foreach ($rows as $id => $row) {
                KumaMonitor::updateOrCreate(['id' => $id], ['name' => $row['name'], 'type' => $row['type'], 'active' => $row['active'],
                    'maintenance' => $row['maintenance'], 'interval' => $row['interval'], 'status' => $row['status'], 'present' => true,
                    'ping' => $row['ping'], 'uptime_24h' => $row['uptime24h'], 'checked_at' => $row['checkedAt'], 'observed_at' => now()]);
                $samples = [];
                foreach ($row['beats'] as $beat) {
                    if ($beat['time']->lt(now()->subDay())) {
                        continue;
                    }
                    $samples[] = ['kuma_monitor_id' => $id, 'checked_at' => $beat['time']->toDateTimeString(), 'status' => $beat['status'], 'ping' => $beat['ping']];
                }
                foreach (array_chunk($samples, 100) as $chunk) {
                    KumaSample::insertOrIgnore($chunk);
                }
            }
            KumaMonitor::whereNotIn('id', array_keys($rows))->update(['present' => false]);
            KumaSample::where('checked_at', '<', now()->subDay())->delete();
        });
        Cache::put('kuma:health', ['ok' => true, 'observedAt' => now()->toIso8601String()], now()->addDays(2));
    }

    public function dashboard(User $user, bool $summary = false): array
    {
        $config = $this->settings();
        $health = Cache::get('kuma:health');
        $visibleServers = ManagedServer::all()->filter(fn ($server) => $server->visibleTo($user))->pluck('id')->all();
        $monitors = $config['enabled'] ? KumaMonitor::with(['server', 'application'])->orderBy('name')->get()->filter(fn ($monitor) => $monitor->visibleTo($user, $visibleServers)) : collect();
        $history = [];
        foreach ($summary ? [] : array_chunk($monitors->pluck('id')->all(), 200) as $ids) {
            foreach (DB::table('kuma_samples')->whereIn('kuma_monitor_id', $ids)->where('checked_at', '>=', now()->subDay())->orderBy('checked_at')->cursor() as $sample) {
                $time = CarbonImmutable::parse($sample->checked_at, 'UTC');
                $bucket = (int) floor($time->timestamp / 300);
                $id = (int) $sample->kuma_monitor_id;
                if (! isset($history[$id][$bucket])) {
                    $history[$id][$bucket] = ['at' => $time->toIso8601String(), 'status' => (int) $sample->status, 'sum' => 0, 'count' => 0];
                }
                $point = &$history[$id][$bucket];
                $priority = [1 => 0, 3 => 1, 2 => 2, 0 => 3];
                if (($priority[(int) $sample->status] ?? 0) > ($priority[$point['status']] ?? 0)) {
                    $point['status'] = (int) $sample->status;
                }
                if ($sample->ping !== null) {
                    $point['sum'] += (float) $sample->ping;
                    $point['count']++;
                }
                unset($point);
            }
        }
        $rows = $monitors->map(function ($monitor) use ($history, $health, $visibleServers, $user): array {
            $stale = ! $health || ! $health['ok'] || ! $monitor->observed_at || $monitor->observed_at->lt(now()->subMinutes(3));
            $heartbeatStale = ! $monitor->checked_at || $monitor->checked_at->lt(now()->subSeconds(max(180, $monitor->interval * 3)));
            $state = ! $monitor->present || $stale ? 'unknown' : (! $monitor->active ? 'paused' : ($monitor->maintenance ? 'maintenance' : ($heartbeatStale ? 'unknown' : ([0 => 'down', 1 => 'up', 2 => 'pending', 3 => 'maintenance'][$monitor->status] ?? 'unknown'))));
            $points = collect($history[$monitor->id] ?? [])->map(fn ($point) => ['at' => $point['at'], 'status' => $point['status'], 'ping' => $point['count'] ? round($point['sum'] / $point['count'], 2) : null]);

            return ['id' => $monitor->id, 'name' => $monitor->displayName(), 'type' => $monitor->type, 'serverId' => $user->role === 'admin' || in_array($monitor->server_id, $visibleServers, true) ? $monitor->server_id : null,
                'applicationId' => $monitor->application_id, 'state' => $state, 'stale' => $stale || $heartbeatStale, 'ping' => $state === 'up' ? $monitor->ping : null,
                'uptime24h' => $stale || $heartbeatStale ? null : $monitor->uptime_24h, 'checkedAt' => $monitor->checked_at?->toIso8601String(), 'interval' => $monitor->interval,
                'history' => $points->values()];
        })->values();
        $counts = [];
        foreach (['up', 'down', 'pending', 'maintenance', 'paused', 'unknown'] as $state) {
            $counts[$state] = $rows->where('state', $state)->count();
        }

        return ['generatedAt' => now()->toIso8601String(), 'configured' => (bool) ($config['enabled'] && $config['controlToken']), 'enabled' => (bool) $config['enabled'],
            'observedAt' => $health['observedAt'] ?? null, 'healthy' => (bool) (($health['ok'] ?? false) && CarbonImmutable::parse($health['observedAt'])->gte(now()->subMinutes(3))),
            'error' => $health['error'] ?? null, 'counts' => $counts, 'monitors' => $summary
                ? $rows->where('state', 'down')->take(4)->values()->map(fn (array $row) => array_intersect_key($row,
                    array_flip(['id', 'name', 'serverId', 'applicationId']))) : $rows];
    }

    public function queueRegistration(ManagedServer $server): void
    {
        $config = $this->settings();
        $server->update(['kuma_registration_state' => ! $config['enabled'] || ! $config['autoRegister'] ? 'not_configured' : (! $config['controlToken'] ? 'needs_connection' : 'queued')]);
    }

    private function ownershipMarker(ManagedServer $server): string
    {
        return '[olympra:'.$server->id.']';
    }

    public function ownsMonitor(ManagedServer $server, array $monitor): bool
    {
        $marker = $this->ownershipMarker($server);

        return str_ends_with($monitor['name'] ?? '', ' '.$marker)
            || in_array($marker, preg_split('/\r?\n/', $monitor['description'] ?? ''), true);
    }

    private function migrateLegacyNames(KumaSocket $socket): void
    {
        $legacy = array_filter($socket->monitors, fn ($monitor) => str_contains($monitor['name'] ?? '', ' [olympra:'));
        if (! $legacy) {
            return;
        }
        foreach (ManagedServer::whereIn('kuma_monitor_id', array_keys($legacy))->whereNull('retiring_at')->get() as $server) {
            $id = (int) $server->kuma_monitor_id;
            $suffix = ' '.$this->ownershipMarker($server);
            if (! str_ends_with($legacy[$id]['name'] ?? '', $suffix)) {
                continue;
            }
            $lock = Cache::lock('kuma:register:'.$server->id, 60);
            if (! $lock->get()) {
                continue;
            }
            try {
                $details = $socket->call('getMonitor', [$id]);
                $monitor = $details['monitor'] ?? [];
                $matchesTarget = $server->isHub()
                    ? ($monitor['type'] ?? '') === 'http' && ($monitor['url'] ?? '') === self::HUB_HEALTH_URL
                    : ($monitor['type'] ?? '') === 'port' && ($monitor['hostname'] ?? '') === $server->host
                        && (int) ($monitor['port'] ?? 0) === ($server->external_vmid !== null ? $server->port : 22);
                if (($details['ok'] ?? false) !== true || (int) ($monitor['id'] ?? 0) !== $id
                    || ! $matchesTarget || ! str_ends_with($monitor['name'] ?? '', $suffix)) {
                    continue;
                }
                $monitor['name'] = substr($monitor['name'], 0, -strlen($suffix));
                $description = rtrim($monitor['description'] ?? '');
                $marker = $this->ownershipMarker($server);
                if (! in_array($marker, preg_split('/\r?\n/', $description), true)) {
                    $monitor['description'] = $description === '' ? $marker : $description."\n".$marker;
                }
                $result = $socket->call('editMonitor', [$monitor]);
                abort_unless(($result['ok'] ?? false) === true, 502);
                AuditEvent::record('system', 'kuma.monitor.name_migrated', $server->id);
            } catch (\Throwable) {
                logger()->warning('Kuma-monitornaam kon niet worden bijgewerkt.', ['monitorId' => $id]);
            } finally {
                $lock->release();
            }
        }
    }

    public function registerPending(): void
    {
        $config = $this->settings();
        if (! $config['enabled'] || ! $config['controlToken']) {
            return;
        }
        if ($config['autoRegister']) {
            ManagedServer::where('host', 'host.docker.internal')->whereNull('retiring_at')->whereNull('kuma_monitor_id')
                ->where(fn ($query) => $query->whereNull('kuma_registration_state')->orWhereIn('kuma_registration_state', ['not_configured', 'needs_connection']))
                ->update(['kuma_registration_state' => 'queued']);
        }
        foreach (ManagedServer::where('kuma_registration_state', 'queued')->limit(10)->get() as $server) {
            $lock = Cache::lock('kuma:register:'.$server->id, 60);
            if (! $lock->get()) {
                continue;
            }
            $socket = app(KumaSocket::class);
            try {
                $server->refresh();
                if ($server->retiring_at || $server->kuma_registration_state !== 'queued') {
                    continue;
                }
                $hub = $server->isHub();
                if (! $hub) {
                    abort_unless($server->external_vmid !== null || VmProvision::where('server_id', $server->id)->where('state', 'succeeded')->exists(), 422);
                    abort_unless(filter_var($server->host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4), 422);
                    abort_unless($server->external_vmid !== null || $server->port === 22, 422);
                }
                $port = $server->external_vmid !== null ? $server->port : 22;
                $type = $hub ? 'http' : 'port';
                $target = $hub ? ['url' => self::HUB_HEALTH_URL, 'method' => 'GET', 'maxredirects' => 0] : ['hostname' => $server->host, 'port' => $port];
                $displayName = $hub ? ManagedServer::HUB_NAME : mb_substr('Olympra · '.$server->name, 0, 100);
                $server->update(['kuma_registration_state' => 'running']);
                $socket->authenticate($config['controlToken']);
                $socket->awaitMonitorList();
                $matches = array_filter($socket->monitors, fn ($monitor) => $this->ownsMonitor($server, $monitor));
                abort_if(count($matches) > 1, 409);
                $existing = reset($matches);
                abort_if(isset($socket->monitors[$server->kuma_monitor_id])
                    && (int) ($existing['id'] ?? 0) !== (int) $server->kuma_monitor_id, 409);
                if ($existing) {
                    $matchesTarget = $hub ? ($existing['url'] ?? '') === self::HUB_HEALTH_URL
                        : ($existing['hostname'] ?? '') === $server->host && (int) ($existing['port'] ?? 0) === $port;
                    abort_unless(($existing['type'] ?? '') === $type && $matchesTarget, 409);
                    $id = (int) $existing['id'];
                } else {
                    $result = $socket->call('add', [[
                        'name' => $displayName, 'description' => $this->ownershipMarker($server), 'type' => $type, ...$target,
                        'interval' => 60, 'retryInterval' => 60, 'resendInterval' => 0, 'maxretries' => 1, 'timeout' => 10,
                        'active' => true, 'accepted_statuscodes' => ['200-299'], 'notificationIDList' => [], 'parent' => null,
                        'kafkaProducerBrokers' => [], 'kafkaProducerSaslOptions' => [], 'conditions' => [], 'rabbitmqNodes' => [],
                    ]]);
                    abort_unless(($result['ok'] ?? false) && is_numeric($result['monitorID'] ?? null), 502);
                    $id = (int) $result['monitorID'];
                }
                KumaMonitor::firstOrCreate(['id' => $id], ['name' => $hub ? $displayName : $server->name.' · SSH', 'type' => $type]);
                KumaMonitor::whereKey($id)->update(['server_id' => $server->id]);
                $server->update(['kuma_registration_state' => 'registered', 'kuma_monitor_id' => $id]);
                AuditEvent::record('system', 'kuma.monitor.registered', $server->id);
            } catch (\Throwable) {
                $server->update(['kuma_registration_state' => 'failed']);
                AuditEvent::record('system', 'kuma.monitor.registration.failed', $server->id);
            } finally {
                $socket->close();
                $lock->release();
            }
        }
    }
}
