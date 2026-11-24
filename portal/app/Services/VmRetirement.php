<?php

namespace App\Services;

use App\Models\Application;
use App\Models\AuditEvent;
use App\Models\Deployment;
use App\Models\InfrastructureRun;
use App\Models\KumaMonitor;
use App\Models\ManagedServer;
use App\Models\ManagementRun;
use App\Models\Setting;
use App\Models\StackMove;
use App\Models\TestDatabaseAccess;
use App\Models\User;
use App\Models\VmProvision;
use App\Models\ZabbixHostRegistration;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

class VmRetirement
{
    public function eligible(ManagedServer $server, ?VmProvision $provision): bool
    {
        return ! $server->isHub() && $provision !== null && $provision->state === 'succeeded'
            && $provision->vmid > 0 && ! empty($provision->plan['node']) && ! empty($provision->plan['name']);
    }

    private function canDeleteGuest(VmProvision $provision): bool
    {
        return ($provision->plan['engine'] ?? null) === 'opentofu' && ! empty($provision->plan['infrastructure']['uuid']);
    }

    public function preview(ManagedServer $server, VmProvision $provision): array
    {
        $api = $this->api($provision);
        $guest = $this->guest($api, $provision);
        $retirement = $provision->result['retirement'] ?? [];

        return ['name' => $server->name, 'vmid' => $provision->vmid, 'node' => $provision->plan['node'],
            'state' => $guest ? ($guest['status'] ?? 'unknown') : 'missing',
            'canDeleteGuest' => $this->canDeleteGuest($provision),
            'pending' => isset($retirement['task']) || isset($retirement['shutdownTask']),
            'uncertain' => in_array($retirement['phase'] ?? '', ['submitting', 'starting_shutdown'], true),
            'blockers' => $this->blockers($server, $provision),
            'kuma' => (bool) $server->kuma_monitor_id,
            'coolify' => $this->canUnlinkCoolify($server),
            'database' => $server->database_host,
            'zabbix' => ZabbixHostRegistration::where('server_id', $server->id)->exists()];
    }

    public function retire(ManagedServer $server, VmProvision $provision, User $actor, string $mode, string $confirmation): array
    {
        $lock = Cache::lock('server:'.$server->id, 180);
        abort_unless($lock->get(), 409, 'Er loopt al een taak voor deze server.');
        $step = 'VM en koppelingen controleren';
        try {
            $server->refresh();
            $provision->refresh();
            abort_unless($actor->isSuperUser() && $this->eligible($server, $provision), 403);
            abort_unless(hash_equals((string) $provision->vmid, $confirmation), 422, 'Typ het VMID om te bevestigen.');
            $blockers = $this->blockers($server, $provision);
            abort_if($blockers, 409, implode(' ', $blockers));
            $api = $this->api($provision);
            $guest = $this->guest($api, $provision);
            $retirement = $provision->result['retirement'] ?? [];
            $base = '/nodes/'.rawurlencode($provision->plan['node']).'/qemu/'.$provision->vmid;
            if ($mode === 'cancel') {
                abort_unless($server->retiring_at && $guest && $this->canDeleteGuest($provision), 409, 'Alleen een nog bestaande, geïdentificeerde VM kan worden vrijgegeven.');
                app(OpenTofuRunner::class)->assertOwnership($provision);
                if (isset($retirement['task'])) {
                    $task = $this->task($api, $provision, $retirement['task']);
                    abort_unless(($task['status'] ?? '') === 'stopped' && ($task['exitstatus'] ?? '') !== 'OK' && ! empty($task['exitstatus']), 409, 'Proxmox heeft de taak nog niet als mislukt bevestigd.');
                } elseif (isset($retirement['shutdownTask'])) {
                    $task = $this->task($api, $provision, $retirement['shutdownTask']);
                    abort_unless(($task['status'] ?? '') === 'stopped', 409, 'De shutdown-taak loopt nog.');
                } else {
                    abort_unless($server->retiring_at < now()->subMinutes(3)->toDateTimeString(), 409, 'Wacht minimaal drie minuten en controleer de Proxmox-taken.');
                    $tasks = $api->request('GET', '/nodes/'.rawurlencode($provision->plan['node']).'/tasks', ['source' => 'active', 'vmid' => $provision->vmid]);
                    abort_unless($tasks === [], 409, 'Proxmox meldt nog actieve of onbekende taken voor deze VM.');
                }
                if (! empty($retirement['restoreProtection'])) {
                    $api->request('PUT', $base.'/config', ['protection' => 1]);
                }
                $this->releaseReservation($server, $provision, $actor);

                return ['state' => 'cancelled'];
            }
            if (isset($retirement['task'])) {
                $task = $this->task($api, $provision, $retirement['task']);
                if (($task['status'] ?? '') !== 'stopped') {
                    return ['state' => 'pending'];
                }
                if (($task['exitstatus'] ?? '') !== 'OK') {
                    abort_unless(! $guest && $mode === 'cleanup', 409, 'De Proxmox-taak is mislukt. Controleer de taak in Proxmox en hervat het VM-beheer indien de VM behouden is.');
                    $this->assertFreeVmid($api, $provision);
                }
                abort_if($guest, 409, 'De VM is nog zichtbaar in Proxmox. Controleer de Proxmox-taak en het VMID.');
            } elseif ($guest && $mode === 'delete') {
                abort_unless($this->canDeleteGuest($provision), 409, 'Verwijder deze oudere VM eerst in Proxmox. De oorspronkelijke OpenTofu-identiteit ontbreekt.');
                abort_if(in_array($retirement['phase'] ?? '', ['submitting', 'starting_shutdown'], true), 409, 'Een eerder Proxmox-verzoek is niet bevestigd. Controleer de taakstatus.');
                $status = $guest['status'] ?? '';
                abort_unless(in_array($status, ['running', 'stopped'], true), 409, 'Proxmox meldt geen ondersteunde VM-status voor verwijdering.');
                app(OpenTofuRunner::class)->assertOwnership($provision);
                if (isset($retirement['shutdownTask'])) {
                    $shutdown = $this->task($api, $provision, $retirement['shutdownTask']);
                    if (($shutdown['status'] ?? '') !== 'stopped') {
                        return ['state' => 'pending', 'phase' => 'shutdown'];
                    }
                    if (($shutdown['exitstatus'] ?? '') !== 'OK'
                        || ($api->request('GET', $base.'/status/current')['status'] ?? '') !== 'stopped') {
                        $this->releaseReservation($server, $provision, $actor);
                        abort(409, 'De VM is niet netjes uitgeschakeld. De verwijdering is gestopt.');
                    }
                    $status = 'stopped';
                }
                if ($this->canUnlinkCoolify($server)) {
                    $this->reserve($server, $provision, $actor, ['phase' => 'preparing']);
                    $step = 'Coolify-koppeling controleren';
                    app(CoolifyIntegration::class)->unlink($server, checkOnly: true);
                }
                if ($status === 'running') {
                    $step = 'VM netjes uitschakelen';
                    $this->reserve($server, $provision, $actor, ['phase' => 'starting_shutdown']);
                    $shutdown = $api->request('POST', $base.'/status/shutdown', ['timeout' => 60, 'forceStop' => 0]);
                    abort_unless(is_string($shutdown) && str_starts_with($shutdown, 'UPID:'), 502, 'Proxmox heeft de shutdown-taak niet bevestigd.');
                    $provision->update(['result' => [...($provision->result ?? []), 'retirement' => ['phase' => 'shutdown', 'shutdownTask' => $shutdown]]]);

                    return ['state' => 'pending', 'phase' => 'shutdown'];
                }
                $step = 'Verwijderbeveiliging controleren';
                $config = $api->request('GET', $base.'/config');
                $restoreProtection = ! empty($config['protection']);
                $this->reserve($server, $provision, $actor, ['phase' => 'submitting', 'restoreProtection' => $restoreProtection]);
                if ($restoreProtection) {
                    $api->request('PUT', $base.'/config', ['protection' => 0]);
                }
                $step = 'Verwijderverzoek naar Proxmox sturen';
                try {
                    $task = $api->request('DELETE', $base);
                } catch (HttpExceptionInterface $error) {
                    if ($error->getStatusCode() === 422) {
                        if ($restoreProtection) {
                            $api->request('PUT', $base.'/config', ['protection' => 1]);
                        }
                        $this->releaseReservation($server, $provision, $actor);
                    }
                    throw $error;
                }
                abort_unless(is_string($task) && str_starts_with($task, 'UPID:'), 502, 'De Proxmox-taak is niet bevestigd. Controleer Proxmox voordat je verdergaat.');
                $provision->update(['result' => [...($provision->result ?? []), 'retirement' => ['phase' => 'pending', 'task' => $task, 'restoreProtection' => $restoreProtection]]]);

                return ['state' => 'pending'];
            } else {
                abort_unless(! $guest && $mode === 'cleanup', 409, 'Gebruik Registratie opruimen alleen als de VM al uit Proxmox is verdwenen.');
                $this->assertFreeVmid($api, $provision);
                $this->reserve($server, $provision, $actor, ['phase' => 'cleanup']);
            }

            if ($this->canUnlinkCoolify($server)) {
                $step = 'Coolify ontkoppelen';
                app(CoolifyIntegration::class)->unlink($server, removeGuestSshKey: false);
            }
            $step = 'Kuma-monitor opruimen';
            $monitorId = $this->removeKumaMonitor($server);
            $step = 'Zabbix-registratie opruimen';
            $zabbix = ZabbixHostRegistration::where('server_id', $server->id)->first();
            if ($zabbix) {
                app(ZabbixRegistration::class)->removeOwnedHost($zabbix);
            }
            $step = 'Olympra-registratie opruimen';
            DB::transaction(function () use ($server, $provision, $actor, $monitorId, $zabbix): void {
                if ($monitorId) {
                    KumaMonitor::whereKey($monitorId)->where('server_id', $server->id)->delete();
                }
                KumaMonitor::where('server_id', $server->id)->update(['server_id' => null]);
                $zabbix?->delete();
                if ($server->database_host) {
                    TestDatabaseAccess::where('host_id', $server->id)->delete();
                    $configuration = Setting::query()->lockForUpdate()->find(1)?->value ?? [];
                    if (($configuration['databaseHostSetup']['hostId'] ?? null) === $server->id) {
                        unset($configuration['databaseHostSetup']);
                        Setting::saveCurrent($configuration);
                    }
                }
                $provision->update(['state' => 'retired', 'stage' => 'retired',
                    'result' => [...($provision->result ?? []), 'retirement' => [...($provision->result['retirement'] ?? []), 'phase' => 'complete']]]);
                $server->delete();
                AuditEvent::record($actor->subject, 'vm.retirement.completed', $server->id);
            });

            return ['state' => 'complete'];
        } catch (HttpExceptionInterface $error) {
            if ($error->getMessage() !== '') {
                throw $error;
            }
            abort($error->getStatusCode(), $step.' mislukt (HTTP '.$error->getStatusCode().').');
        } catch (\Throwable $error) {
            report($error);
            abort(500, $step.' mislukt. Controleer het portal-log voor VMID '.$provision->vmid.'.');
        } finally {
            $lock->release();
        }
    }

    private function task(Proxmox $api, VmProvision $provision, string $upid): mixed
    {
        return $api->request('GET', '/nodes/'.rawurlencode($provision->plan['node']).'/tasks/'.rawurlencode($upid).'/status');
    }

    private function assertFreeVmid(Proxmox $api, VmProvision $provision): void
    {
        $unused = $api->request('GET', '/cluster/nextid', ['vmid' => $provision->vmid]);
        abort_unless((string) $unused === (string) $provision->vmid, 409, 'Proxmox heeft niet bevestigd dat het VMID vrij is.');
    }

    private function releaseReservation(ManagedServer $server, VmProvision $provision, User $actor): void
    {
        DB::transaction(function () use ($server, $provision, $actor): void {
            $result = $provision->result ?? [];
            unset($result['retirement']);
            $provision->update(['result' => $result]);
            $server->refresh()->update(['retiring_at' => null]);
            AuditEvent::record($actor->subject, 'vm.retirement.released', $server->id);
        });
    }

    private function reserve(ManagedServer $server, VmProvision $provision, User $actor, array $retirement): void
    {
        $reserve = fn () => Cache::lock('stack-reservation', 10)->block(2, fn () => DB::transaction(function () use ($server, $provision, $actor, $retirement): void {
            $server = ManagedServer::whereKey($server->id)->lockForUpdate()->firstOrFail();
            $blockers = $this->blockers($server, $provision);
            abort_if($blockers, 409, implode(' ', $blockers));
            $server->update(['retiring_at' => $server->retiring_at ?? now()]);
            $provision->update(['result' => [...($provision->result ?? []), 'retirement' => $retirement]]);
            AuditEvent::record($actor->subject, 'vm.retirement.requested', $server->id);
        }));
        if ($server->database_host) {
            Cache::lock('test-database-setup', 120)->block(5, $reserve);
        } else {
            $reserve();
        }
    }

    private function api(VmProvision $provision): Proxmox
    {
        $settings = Setting::current()['proxmox'] ?? [];
        abort_unless(hash_equals($provision->cluster_key, hash('sha256', $settings['url'] ?? '')), 409, 'De oorspronkelijke Proxmox-koppeling is gewijzigd.');

        return new Proxmox($settings);
    }

    private function guest(Proxmox $api, VmProvision $provision): ?array
    {
        $guest = collect($api->resources())->first(fn ($item) => (int) ($item['vmid'] ?? 0) === $provision->vmid);
        abort_if($guest && (($guest['type'] ?? '') !== 'qemu' || ! empty($guest['template'])
            || ($guest['node'] ?? '') !== $provision->plan['node'] || ($guest['name'] ?? '') !== $provision->plan['name']),
            409, 'VMID, naam of node wijkt af van de oorspronkelijke VM.');

        return $guest;
    }

    private function blockers(ManagedServer $server, VmProvision $provision): array
    {
        $messages = [];
        if (Application::where('server_id', $server->id)->exists() || StackMove::where(fn ($q) => $q->where('source_id', $server->id)->orWhere('target_id', $server->id))
            ->whereNotIn('state', ['planned', 'completed', 'cancelled'])->exists()) {
            $messages[] = 'Ruim gekoppelde applicaties op of verhuis ze eerst. Rond openstaande stackverhuizingen af.';
        }
        $coolify = $server->coolify ?? [];
        if (! $this->canUnlinkCoolify($server) && (! empty($coolify['uuid']) || ! empty($coolify['project']) || ! empty($coolify['key']) || str_starts_with($coolify['stage'] ?? '', 'creating_')
            || in_array($coolify['state'] ?? '', ['queued', 'running', 'ready', 'unlinking'], true))) {
            $messages[] = 'De Coolify-koppeling is onvolledig of wordt gewijzigd. Controleer de koppeling eerst.';
        }
        if (Deployment::where('server_id', $server->id)->whereIn('state', ['queued', 'running', 'submitted'])->exists()
            || ManagementRun::where('server_id', $server->id)->whereIn('state', ['queued', 'running'])->exists()
            || InfrastructureRun::where('provision_id', $provision->id)->whereIn('state', ['planning', 'queued', 'applying'])->exists()
            || ZabbixHostRegistration::where('server_id', $server->id)->whereIn('state', ['queued', 'running'])->exists()
            || $server->kuma_registration_state === 'running'
            || (! $server->retiring_at && $server->kuma_registration_state === 'queued')) {
            $messages[] = 'Wacht tot de openstaande taken zijn afgerond.';
        }

        return $messages;
    }

    private function canUnlinkCoolify(ManagedServer $server): bool
    {
        $coolify = $server->coolify ?? [];

        return in_array($coolify['state'] ?? '', ['ready', 'unlinking'], true)
            && ! empty($coolify['uuid']) && ! empty($coolify['project']) && ! empty($coolify['key']);
    }

    private function removeKumaMonitor(ManagedServer $server): ?int
    {
        $id = $server->kuma_monitor_id;
        if (! $id) {
            return null;
        }
        $token = app(KumaMonitoring::class)->settings()['controlToken'];
        abort_unless($token, 409, 'Koppel Uptime Kuma opnieuw om de VM-monitor op te ruimen.');
        $socket = app(KumaSocket::class);
        try {
            $socket->authenticate($token);
            $socket->awaitMonitorList();
            if ($monitor = $socket->monitors[$id] ?? null) {
                abort_unless(str_ends_with($monitor['name'] ?? '', ' [olympra:'.$server->id.']')
                    && ($monitor['type'] ?? '') === 'port' && ($monitor['hostname'] ?? '') === $server->host && (int) ($monitor['port'] ?? 0) === 22,
                    409, 'De Kuma-monitor komt niet overeen met de Olympra-registratie.');
                $result = $socket->call('deleteMonitor', [(int) $id]);
                abort_unless(($result['ok'] ?? false) === true, 502, 'Kuma heeft het verwijderen van de monitor niet bevestigd.');
            }
        } finally {
            $socket->close();
        }

        return (int) $id;
    }
}
