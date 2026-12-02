<?php

namespace App\Jobs;

use App\Models\AuditEvent;
use App\Models\ManagedServer;
use App\Models\ManagementRun;
use App\Models\Setting;
use App\Models\User;
use App\Models\VmProvision;
use App\Models\ZabbixHostRegistration;
use App\Services\AnsibleRunner;
use App\Services\AutomaticSshAccess;
use App\Services\Branding;
use App\Services\GuestBootstrap;
use App\Services\Identity;
use App\Services\KumaMonitoring;
use App\Services\OpenTofuRunner;
use App\Services\PlaybookSource;
use App\Services\ProvisionRecovery;
use App\Services\Proxmox;
use App\Services\Target;
use App\Services\VmLayout;
use App\Services\ZabbixRegistration;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

class ProvisionVm implements ShouldQueue
{
    use Queueable;

    public int $timeout = 4200;

    public int $tries = 1;

    public function __construct(public string $provisionId) {}

    /**
     * Execute the job.
     */
    public function handle(GuestBootstrap $bootstrap, Identity $identity, Target $target): void
    {
        $row = VmProvision::findOrFail($this->provisionId);
        $lock = Cache::lock('provision:'.$row->id, 4280);
        if (! $lock->get()) {
            return;
        }
        try {
            $row->refresh();
            if ($row->state !== 'queued' || ($row->plan['kind'] ?? 'vm') !== 'vm') {
                return;
            }
            $recovering = ! empty($row->plan['recoveryIdentity']);
            $row->update(['state' => 'running', 'stage' => $recovering ? 'recovering' : 'checking']);
            $user = User::findOrFail($row->user_id);
            $identity->refresh($user, true);
            abort_unless($user->role === 'admin', 403);
            $settings = Setting::current()['proxmox'] ?? [];
            abort_unless(hash('sha256', $settings['url'] ?? '') === $row->cluster_key, 409, 'Proxmox-koppeling is gewijzigd.');
            $api = new Proxmox($settings);
            $plan = $row->plan;
            if (isset($plan['sourceAccess'])) {
                app(PlaybookSource::class)->assertCompatible($plan['sourceAccess']);
            }
            if (isset($plan['sourceSoftware'])) {
                app(PlaybookSource::class)->assertCompatible($plan['sourceSoftware']);
            }
            if (! empty($plan['recoveryIdentity'])) {
                [$base, $config, $identityHash] = app(ProvisionRecovery::class)->inspect($api, $row);
                abort_unless(hash_equals($plan['recoveryIdentity'], $identityHash), 409, 'VM-identiteit of SSH-hostsleutel gewijzigd; herstel afgebroken.');
            } else {
                $resources = $api->resources();
                abort_if(collect($resources)->contains(fn ($item) => (int) ($item['vmid'] ?? 0) === $row->vmid), 409);
                abort_unless(collect($resources)->contains(fn ($item) => (int) ($item['vmid'] ?? 0) === $plan['template'] && ! empty($item['template']) && ($item['node'] ?? '') === $plan['sourceNode']), 409);
                $source = '/nodes/'.rawurlencode($plan['sourceNode']).'/qemu/'.$plan['template'];
                $templateConfig = $api->request('GET', $source.'/config');
                abort_unless(collect($templateConfig)->contains(fn ($value, $key) => preg_match('/^(ide|scsi|sata)\d+$/D', $key) && is_string($value) && str_contains($value, 'cloudinit')), 422, 'Template heeft geen cloud-init-drive.');
                $api->assertNodeOptions($plan['node'], $plan['storage'], $plan['bridge']);
                if (($plan['engine'] ?? '') === 'opentofu') {
                    $row->update(['stage' => 'opentofu']);
                    $summary = app(OpenTofuRunner::class)->create($row, $plan['infrastructure']);
                    $row->update(['result' => ['infrastructure' => $summary]]);
                    $base = '/nodes/'.rawurlencode($plan['node']).'/qemu/'.$row->vmid;
                    $config = $api->request('GET', $base.'/config');
                } else {
                    $row->update(['stage' => 'cloning']);
                    $upid = $api->request('POST', $source.'/clone', ['newid' => $row->vmid, 'name' => $plan['name'], 'full' => 1,
                        'target' => $plan['node'], 'storage' => $plan['storage'], ...(empty($plan['pool']) ? [] : ['pool' => $plan['pool']])]);
                    $row->update(['result' => ['cloneTask' => $upid]]);
                    $api->waitTask($plan['sourceNode'], $upid);
                    $base = '/nodes/'.rawurlencode($plan['node']).'/qemu/'.$row->vmid;
                    $row->update(['stage' => 'configuring']);
                    $network = 'virtio,bridge='.$plan['bridge'].(empty($plan['vlan']) ? '' : ',tag='.$plan['vlan']);
                    $ip = empty($plan['ipv4']) ? 'ip=dhcp' : 'ip='.$plan['ipv4'].',gw='.$plan['gateway'];
                    $api->request('PUT', $base.'/config', ['cores' => $plan['cores'], 'memory' => $plan['memory'], 'net0' => $network,
                        'agent' => 'enabled=1', 'ciuser' => 'olympra-bootstrap', 'sshkeys' => rawurlencode($bootstrap->publicKey()), 'ipconfig0' => $ip,
                        ...(isset($plan['displayName']) ? ['description' => $plan['displayName']] : [])]);
                    $config = $api->request('GET', $base.'/config');
                    if (! empty($plan['diskGiB'])) {
                        $disk = $config['bootdisk'] ?? collect(['scsi0', 'virtio0', 'sata0'])->first(fn ($disk) => isset($config[$disk]));
                        abort_unless(in_array($disk, ['scsi0', 'virtio0', 'sata0'], true), 422, 'Onbekende systeemschijf.');
                        $resize = $api->request('PUT', $base.'/resize', ['disk' => $disk, 'size' => $plan['diskGiB'].'G']);
                        if (is_string($resize) && str_starts_with($resize, 'UPID:')) {
                            $api->waitTask($plan['node'], $resize);
                        }
                    }
                    $row->update(['stage' => 'starting']);
                    $start = $api->request('POST', $base.'/status/start');
                    $api->waitTask($plan['node'], $start, 120);
                }
            }
            $row->update(['stage' => 'waiting_agent']);
            $api->waitAgent($base);
            $row->update(['stage' => 'bootstrapping']);
            $guestScript = isset($plan['vmRoot']) ? $bootstrap->script($plan['sshUsers'], $plan['vmRoot']) : $bootstrap->script($plan['sshUsers']);
            $process = $api->request('POST', $base.'/agent/exec', ['command' => ['/usr/bin/timeout', '600', '/bin/bash', '-s'], 'input-data' => $guestScript]);
            $api->waitExec($base, (int) $process['pid']);
            $databaseEngine = $row->databaseEngine();
            $interfaces = $api->request('GET', $base.'/agent/network-get-interfaces');
            preg_match('/(?:virtio=|macaddr=)([a-f0-9:]{17})/i', $config['net0'] ?? '', $mac);
            abort_unless(isset($mac[1]), 502, 'MAC-adres ontbreekt.');
            $interface = collect($interfaces['result'] ?? [])->first(fn ($item) => strcasecmp($item['hardware-address'] ?? '', $mac[1]) === 0);
            $address = collect($interface['ip-addresses'] ?? [])->first(fn ($item) => ($item['ip-address-type'] ?? '') === 'ipv4' && filter_var($item['ip-address'], FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | FILTER_FLAG_NO_RES_RANGE));
            abort_unless($address, 502, 'Geen IPv4-adres op de primaire interface.');
            $host = $address['ip-address'];
            abort_if(ManagedServer::where('host', $host)->exists(), 409, 'Gast-IP is al geregistreerd in Olympra.');
            if (! empty($plan['ipv4'])) {
                abort_unless(explode('/', $plan['ipv4'])[0] === $host, 409, 'Gast-IP wijkt af van aanvraag.');
            }
            if ($databaseEngine !== null) {
                $row->update(['stage' => 'database_setup']);
                [$filename, $arguments] = match ($databaseEngine) {
                    'postgresql' => ['database-host.sh', [$row->environment() ?? 'test', $host, Branding::pgAdminOrigin()]],
                    'mariadb' => ['mariadb-host.sh', [$host]],
                };
                $script = file_get_contents(resource_path('provisioning/'.$filename));
                abort_unless(is_string($script) && $script !== '', 503, 'Database-installatiescript ontbreekt.');
                $process = $api->request('POST', $base.'/agent/exec', ['command' => ['/usr/bin/timeout', '600', '/bin/bash', '-s', '--', ...$arguments], 'input-data' => $script]);
                $api->waitExec($base, (int) $process['pid']);
                if ($databaseEngine === 'mariadb') {
                    $row->update(['stage' => 'adminer_setup']);
                    $script = file_get_contents(resource_path('provisioning/adminer-host.sh'));
                    abort_unless(is_string($script) && $script !== '', 503, 'Adminer-installatiescript ontbreekt.');
                    $process = $api->request('POST', $base.'/agent/exec', ['command' => ['/usr/bin/timeout', '300', '/bin/bash', '-s', '--', $host, Branding::pgAdminOrigin()], 'input-data' => $script]);
                    $api->waitExec($base, (int) $process['pid']);
                }
            }
            $row->update(['stage' => 'registering']);
            $hostKey = $api->request('GET', $base.'/agent/file-read', ['file' => '/etc/ssh/ssh_host_ed25519_key.pub', 'count' => 4096]);
            $bootstrap->trustHost($host, $hostKey['content']);
            $server = new ManagedServer(['name' => $plan['displayName'] ?? $plan['name'], 'host' => $host, 'port' => 22, 'ssh_user' => 'olympra-apps',
                ...($databaseEngine !== null ? ['database_host' => true] : []),
                'ansible_ready' => true, 'software_profile' => $plan['softwareProfile'] ?? null, 'ssh_access' => $plan['sshAccounts'] ?? [], 'ssh_sync_state' => 'applied', 'groups' => $plan['groups'], 'subjects' => $plan['subjects']]);
            $server->ssh_access = app(AutomaticSshAccess::class)->grants($server);
            $row->update(['stage' => 'ansible']);
            $accessSource = $plan['sourceAccess'] ?? app(PlaybookSource::class)->snapshot('access');
            $pathProfile = isset($plan['vmRoot']) ? ['paths' => app(VmLayout::class)->describe($plan['vmRoot'])] : [];
            $accessResult = app(AnsibleRunner::class)->run($server, 'access', $accessSource, $pathProfile);
            $softwareResult = null;
            if (! empty($plan['applySoftware'])) {
                $softwareResult = app(AnsibleRunner::class)->run($server, 'software', $plan['sourceSoftware'], [...$plan['softwareProfile'], ...$pathProfile]);
            }
            $snapshot = $target->run($server, ['action' => 'inventory']);
            $server->snapshot = $snapshot;
            DB::transaction(function () use ($server, $row, $user, $accessResult, $softwareResult, $accessSource, $plan, $host): void {
                $server->save();
                foreach (['access' => $accessResult, 'software' => $softwareResult] as $action => $ansibleResult) {
                    if ($ansibleResult !== null) {
                        ManagementRun::create(['server_id' => $server->id, 'user_id' => $action === 'access' ? null : $user->id, 'system_access' => $action === 'access', 'action' => $action, 'state' => 'succeeded',
                            'plan' => ['source' => $action === 'access' ? $accessSource : $plan['sourceSoftware'], ...($action === 'access' ? ['policyHash' => app(AutomaticSshAccess::class)->fingerprint($server->ssh_access)] : [])], 'result' => $ansibleResult]);
                    }
                }
                $row->update(['state' => 'succeeded', 'stage' => 'ready', 'server_id' => $server->id,
                    'result' => [...($row->result ?? []), 'address' => $host, 'message' => 'VM, Ansible-beheer, SSH-gebruikers en geselecteerde standaardsoftware zijn ingericht.']]);
            });
        } catch (\Throwable $exception) {
            $reason = $exception instanceof HttpExceptionInterface ? $exception->getMessage().' ' : '';
            $row->refresh();
            $row->update(['state' => 'failed', 'result' => [...($row->result ?? []), 'error' => 'Uitrol mislukt bij '.$row->stage.'. '.$reason.'VMID '.$row->vmid.' wordt niet automatisch verwijderd of opnieuw gebruikt. Controleer Proxmox en eventueel /var/log/olympra-bootstrap.log op de gast.']]);
            AuditEvent::record((string) $row->user_id, 'vm.failed', $row->id);

            return;
        } finally {
            $lock->release();
        }

        foreach ([
            fn () => app(KumaMonitoring::class)->queueRegistration($server),
            fn () => AutomaticSshAccess::changed(),
            fn () => $this->queueZabbix($server),
            fn () => AuditEvent::record($user->subject, 'vm.succeeded', $row->id),
        ] as $followUp) {
            try {
                $followUp();
            } catch (\Throwable $error) {
                report($error);
            }
        }
    }

    private function queueZabbix(ManagedServer $server): void
    {
        try {
            app(ZabbixRegistration::class)->queue($server);
        } catch (\Throwable $error) {
            ZabbixHostRegistration::firstOrCreate(['server_id' => $server->id], ['state' => 'failed', 'plan' => [], 'result' => ['error' => 'Hostregistratie kon niet worden ingepland. Controleer de API-instellingen en probeer registratie opnieuw.']]);
            AuditEvent::record('system:zabbix', 'zabbix.registration.not_queued', $server->id);
            report($error);
        }
    }

    public function failed(?\Throwable $exception): void
    {
        VmProvision::whereKey($this->provisionId)->whereIn('state', ['queued', 'running'])->update(['state' => 'interrupted', 'result' => json_encode(['error' => 'Worker gestopt of timeout bereikt. Controleer het VMID op Proxmox; geen automatische herhaling.'])]);
    }
}
