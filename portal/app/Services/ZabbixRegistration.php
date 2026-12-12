<?php

namespace App\Services;

use App\Jobs\RegisterZabbixHost;
use App\Models\AuditEvent;
use App\Models\ManagedServer;
use App\Models\ManagementRun;
use App\Models\Setting;
use App\Models\ZabbixHostRegistration;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class ZabbixRegistration
{
    public function settings(): array
    {
        return array_replace(['enabled' => false, 'url' => '', 'token' => '', 'groupIds' => [], 'templateIds' => [], 'proxyId' => null, 'verifiedKey' => null, 'generation' => null, 'instanceId' => null], Setting::current()['zabbixRegistration'] ?? []);
    }

    public function fingerprint(array $config): string
    {
        return hash('sha256', json_encode([$config['url'], $config['token'], $config['caFile'] ?? null], JSON_THROW_ON_ERROR));
    }

    public function publicSettings(): array
    {
        $config = $this->settings();
        $catalog = Cache::get('zabbix:catalog:'.$this->fingerprint($config));

        return ['enabled' => (bool) $config['enabled'], 'url' => $config['url'], 'token' => '', 'hasToken' => ! empty($config['token']), 'hasCa' => ! empty($config['caFile']), 'groupIds' => $config['groupIds'], 'templateIds' => $config['templateIds'], 'proxyId' => $config['proxyId'], 'verified' => hash_equals($this->fingerprint($config), (string) $config['verifiedKey']), 'catalog' => $catalog];
    }

    public function testConnection(): array
    {
        $config = $this->settings();
        $key = $this->fingerprint($config);
        $catalog = (new ZabbixApi($config))->catalog();
        DB::transaction(function () use ($key): void {
            $stored = Setting::whereKey(1)->lockForUpdate()->first()?->value ?? Setting::current();
            abort_unless(hash_equals($key, $this->fingerprint($this->settings())), 409, 'De API-instellingen zijn intussen gewijzigd. Test opnieuw.');
            $stored['zabbixRegistration']['verifiedKey'] = $key;
            Setting::saveCurrent($stored);
        });
        Cache::put('zabbix:catalog:'.$key, $catalog, now()->addDays(2));

        return $catalog;
    }

    private function plan(ManagedServer $server, array $config): array
    {
        abort_unless($config['enabled'] && $config['generation'] && $config['instanceId'] && hash_equals($this->fingerprint($config), (string) $config['verifiedKey']) && $config['groupIds'] && $config['templateIds'], 422, 'Schakel hostregistratie in na de API-test en kies een hostgroep en template.');
        abort_unless($server->supportsVmManagement(), 422, 'Deze VM is nog niet ingericht voor beheer.');
        $lastSoftware = ManagementRun::where('server_id', $server->id)->where('action', 'software')->latest()->first();
        abort_if($server->external_vmid !== null && ! $lastSoftware, 422, 'Installeer eerst de agent via Ansible.');
        abort_if($lastSoftware && $lastSoftware->state !== 'succeeded', 422, 'Rond eerst het softwareprofiel via Ansible succesvol af.');
        $agent = $server->software_profile['zabbix'] ?? [];
        abort_unless(! empty($agent['enabled']), 422, 'De Zabbix-agent is voor deze VM niet ingericht.');
        $name = ($agent['hostname'] ?? '') ?: $server->name;
        abort_unless(filter_var($server->host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) && preg_match('/^[A-Za-z0-9_.-]{1,128}$/D', $name), 422, 'De VM heeft geen geldige agenthostnaam of IPv4-adres.');

        return ['generation' => $config['generation'], 'endpointKey' => $this->fingerprint($config), 'instanceId' => $config['instanceId'], 'name' => $name, 'ip' => $server->host, 'groups' => $config['groupIds'], 'templates' => $config['templateIds'], 'proxy' => $config['proxyId'], 'psk' => $agent['psk'] ?? '', 'pskIdentity' => $agent['pskIdentity'] ?? 'olympra'];
    }

    public function queueAfterInstall(ManagedServer $server): void
    {
        try {
            $this->queue($server);
        } catch (\Throwable $error) {
            ZabbixHostRegistration::firstOrCreate(['server_id' => $server->id], ['state' => 'failed', 'plan' => [], 'result' => ['error' => 'Hostregistratie kon niet worden ingepland. Controleer de API-instellingen en probeer registratie opnieuw.']]);
            AuditEvent::record('system:zabbix', 'zabbix.registration.not_queued', $server->id);
            report($error);
        }
    }

    public function queue(ManagedServer $server, bool $retry = false): ?ZabbixHostRegistration
    {
        $config = $this->settings();
        if (! $config['enabled']) {
            return null;
        }
        if (empty($server->software_profile['zabbix']['enabled'])) {
            return null;
        }
        $plan = $this->plan($server, $config);

        return DB::transaction(function () use ($server, $plan, $retry): ZabbixHostRegistration {
            $current = ManagedServer::whereKey($server->id)->lockForUpdate()->firstOrFail();
            abort_if($current->retiring_at, 409, 'Deze VM wordt verwijderd.');
            $row = ZabbixHostRegistration::where('server_id', $server->id)->first();
            if ($row && (! $retry || in_array($row->state, ['queued', 'running', 'registered'], true))) {
                return $row;
            }
            if (! $row) {
                $row = new ZabbixHostRegistration(['server_id' => $server->id]);
            }
            $row->fill(['state' => 'queued', 'plan' => $plan, 'result' => null])->save();
            RegisterZabbixHost::dispatch($row->id)->afterCommit();
            AuditEvent::record('system:zabbix', 'zabbix.registration.queued', $row->id);

            return $row;
        });
    }

    public function isCurrent(array $plan): bool
    {
        $config = $this->settings();

        return $config['enabled'] && $config['generation'] === ($plan['generation'] ?? null) && hash_equals($this->fingerprint($config), (string) ($plan['endpointKey'] ?? '')) && hash_equals($this->fingerprint($config), (string) $config['verifiedKey']);
    }

    public function profileKey(array $plan): string
    {
        $groups = $plan['groups'];
        $templates = $plan['templates'];
        sort($groups);
        sort($templates);

        return hash('sha256', json_encode([$plan['name'], $plan['ip'], $groups, $templates, $plan['proxy'], $plan['psk'], $plan['pskIdentity']], JSON_THROW_ON_ERROR));
    }

    public function register(ZabbixHostRegistration $row): array
    {
        $plan = $row->plan;
        abort_unless($this->isCurrent($plan), 409, 'Hostregistratie uitgeschakeld of instellingen gewijzigd.');
        $server = ManagedServer::findOrFail($row->server_id);
        abort_if($server->retiring_at, 409, 'Deze VM wordt verwijderd.');
        abort_unless($server->host === $plan['ip'], 409, 'VM-adres gewijzigd. Start registratie opnieuw.');
        if ($server->external_vmid !== null) {
            app(VmManagementTarget::class)->inspect($server, true);
        }
        $currentPlan = $this->plan($server, $this->settings());
        abort_unless($currentPlan === $plan, 409, 'Agentprofiel of VM-gegevens gewijzigd. Controleer Ansible en start registratie opnieuw.');
        $api = new ZabbixApi($this->settings());
        $catalog = $api->catalog();
        foreach ([['groups', $plan['groups']], ['templates', $plan['templates']], ['proxies', empty($plan['proxy']) ? [] : [$plan['proxy']]]] as [$key,$ids]) {
            abort_unless(! array_diff($ids, array_column($catalog[$key], 'id')), 422, 'De gekozen hostgroep, template of proxy is niet toegankelijk.');
        }
        $hosts = $api->call('host.get', ['output' => ['hostid', 'host'], 'filter' => ['host' => [$plan['name']]], 'selectTags' => ['tag', 'value'], 'selectInterfaces' => ['type', 'main', 'useip', 'ip', 'port']]);
        abort_unless(is_array($hosts) && count($hosts) <= 1, 409, 'Zabbix-hostnaam is niet eenduidig.');
        if ($hosts) {
            $host = $hosts[0];
            $tags = collect($host['tags'] ?? [])->pluck('value', 'tag');
            abort_unless(($host['host'] ?? '') === $plan['name'] && $tags->get('olympra.instance') === $plan['instanceId'] && $tags->get('olympra.server') === $server->id && $tags->get('olympra.profile') === $this->profileKey($plan) && preg_match('/^[1-9][0-9]{0,19}$/D', (string) ($host['hostid'] ?? '')) && collect($host['interfaces'] ?? [])->contains(fn ($interface) => (int) ($interface['type'] ?? 0) === 1 && (int) ($interface['main'] ?? 0) === 1 && (int) ($interface['useip'] ?? 0) === 1 && ($interface['ip'] ?? '') === $plan['ip'] && (string) ($interface['port'] ?? '') === '10050'), 409, 'Er bestaat al een host met deze naam die niet bij deze Olympra-VM hoort. Die host wordt niet gewijzigd.');

            return ['hostId' => (string) $host['hostid'], 'created' => false];
        }
        $body = ['host' => $plan['name'], 'name' => $server->name, 'interfaces' => [['type' => 1, 'main' => 1, 'useip' => 1, 'ip' => $plan['ip'], 'dns' => '', 'port' => '10050']], 'groups' => array_map(fn ($id) => ['groupid' => $id], $plan['groups']), 'templates' => array_map(fn ($id) => ['templateid' => $id], $plan['templates']), 'tags' => [['tag' => 'olympra.instance', 'value' => $plan['instanceId']], ['tag' => 'olympra.server', 'value' => $server->id], ['tag' => 'olympra.profile', 'value' => $this->profileKey($plan)]], 'tls_connect' => empty($plan['psk']) ? 1 : 2, 'tls_accept' => empty($plan['psk']) ? 1 : 2];
        if (version_compare($catalog['version'], '7.0.0', '>=')) {
            $body['monitored_by'] = 0;
        }
        if (! empty($plan['psk'])) {
            $body['tls_psk_identity'] = $plan['pskIdentity'];
            $body['tls_psk'] = $plan['psk'];
        }
        if (! empty($plan['proxy'])) {
            if (version_compare($catalog['version'], '7.0.0', '>=')) {
                $body['monitored_by'] = 1;
                $body['proxyid'] = $plan['proxy'];
            } else {
                $body['proxy_hostid'] = $plan['proxy'];
            }
        }
        abort_unless($this->isCurrent($plan), 409, 'Hostregistratie is intussen uitgeschakeld of gewijzigd.');
        $result = $api->call('host.create', $body);
        $id = $result['hostids'][0] ?? null;
        abort_unless(is_string($id) && preg_match('/^[1-9][0-9]{0,19}$/D', $id), 502, 'Zabbix-hostaanmaak niet bevestigd. Controleer Zabbix voordat je opnieuw probeert.');

        return ['hostId' => $id, 'created' => true];
    }

    public function removeOwnedHost(ZabbixHostRegistration $row): void
    {
        $plan = $row->plan;
        if (empty($plan['name'])) {
            return;
        }
        $settings = $this->settings();
        abort_unless(hash_equals((string) ($plan['endpointKey'] ?? ''), $this->fingerprint($settings)), 409, 'De Zabbix-koppeling is gewijzigd. Controleer de hostregistratie.');
        $api = new ZabbixApi($settings);
        $hostId = $row->host_id;
        $selector = $hostId ? ['hostids' => [$hostId]] : ['filter' => ['host' => [$plan['name']]]];
        $hosts = $api->call('host.get', ['output' => ['hostid', 'host'], 'selectTags' => ['tag', 'value'], ...$selector]);
        abort_unless(is_array($hosts) && count($hosts) <= 1, 409, 'De Zabbix-host is niet eenduidig.');
        if (! $hosts) {
            return;
        }
        $host = $hosts[0];
        $id = (string) ($host['hostid'] ?? '');
        $tags = collect($host['tags'] ?? [])->pluck('value', 'tag');
        abort_unless(preg_match('/^[1-9][0-9]{0,19}$/D', $id) && ($hostId !== null || ($host['host'] ?? '') === $plan['name'])
            && ($hostId ?? $id) === $id
            && $tags->get('olympra.instance') === $plan['instanceId'] && $tags->get('olympra.server') === $row->server_id
            && $tags->get('olympra.profile') === $this->profileKey($plan), 409, 'De Zabbix-host komt niet overeen met de Olympra-registratie.');
        $result = $api->call('host.delete', [$id]);
        abort_unless(in_array($id, $result['hostids'] ?? [], true), 502, 'Zabbix heeft het verwijderen van de host niet bevestigd.');
    }
}
