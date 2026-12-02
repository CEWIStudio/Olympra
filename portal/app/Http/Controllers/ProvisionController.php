<?php

namespace App\Http\Controllers;

use App\Jobs\ProvisionVm;
use App\Models\AuditEvent;
use App\Models\ManagedServer;
use App\Models\Setting;
use App\Models\User;
use App\Models\VmProvision;
use App\Services\GuestBootstrap;
use App\Services\ExistingProxmoxVm;
use App\Services\OpenTofuConfiguration;
use App\Services\PlaybookSource;
use App\Services\ProvisionRecovery;
use App\Services\Proxmox;
use App\Services\VmLayout;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class ProvisionController extends Controller
{
    private const DATABASE_RESOURCES = [
        'minimum' => ['cores' => 2, 'memory' => 4096, 'diskGiB' => 30],
        'defaults' => ['cores' => 2, 'memory' => 4096, 'diskGiB' => 40],
    ];

    private function admin(Request $request): void
    {
        abort_unless($request->user()->role === 'admin', 403);
    }

    public function inventory(Request $request): JsonResponse
    {
        $this->admin($request);
        $config = Setting::current()['proxmox'] ?? [];
        if (empty($config['url']) || empty($config['tokenId']) || empty($config['tokenSecret'])) {
            return response()->json(['configured' => false, 'guests' => [], 'nodes' => [], 'counts' => null, 'observedAt' => null]);
        }
        $resources = collect((new Proxmox($config))->resources())->filter(fn ($row) => is_array($row));
        $registered = VmProvision::where('cluster_key', hash('sha256', $config['url']))->where('state', 'succeeded')->whereNotNull('server_id')->pluck('server_id', 'vmid');
        $existing = ManagedServer::where('external_cluster', hash('sha256', $config['url']))->whereNotNull('external_vmid')->pluck('id', 'external_vmid');
        $guests = $resources->filter(fn ($row) => in_array($row['type'] ?? '', ['qemu', 'lxc'], true) && empty($row['template']) && isset($row['vmid']))
            ->map(fn ($row) => ['vmid' => (int) $row['vmid'], 'name' => (string) ($row['name'] ?? ('VM '.$row['vmid'])),
                'serverId' => ($row['type'] ?? '') === 'qemu' ? ($registered[(int) $row['vmid']] ?? $existing[(int) $row['vmid']] ?? null) : null, 'type' => $row['type'], 'node' => (string) ($row['node'] ?? ''), 'status' => (string) ($row['status'] ?? 'unknown'),
                'cpu' => isset($row['cpu']) ? (float) $row['cpu'] : null, 'cpus' => isset($row['maxcpu']) ? (int) $row['maxcpu'] : null,
                'memory' => isset($row['mem']) ? (int) $row['mem'] : null, 'maxMemory' => isset($row['maxmem']) ? (int) $row['maxmem'] : null])
            ->sort(fn ($a, $b) => strnatcasecmp($a['node'], $b['node']) ?: $a['vmid'] <=> $b['vmid'])->values();

        return response()->json(['configured' => true, 'observedAt' => now()->toIso8601String(), 'guests' => $guests,
            'nodes' => $resources->where('type', 'node')->map(fn ($row) => ['name' => (string) ($row['node'] ?? ''), 'status' => (string) ($row['status'] ?? 'unknown')])->values(),
            'counts' => ['vms' => $guests->where('type', 'qemu')->count(), 'containers' => $guests->where('type', 'lxc')->count(),
                'running' => $guests->where('status', 'running')->count(), 'stopped' => $guests->where('status', 'stopped')->count(),
                'templates' => $resources->filter(fn ($row) => in_array($row['type'] ?? '', ['qemu', 'lxc'], true) && ! empty($row['template']))->count()]]);
    }

    public function registerExisting(Request $request, string $id, ExistingProxmoxVm $existing): JsonResponse
    {
        $this->admin($request);
        $data = $request->validate([
            'name' => 'required|string|max:100', 'node' => 'required|string|max:63', 'guestName' => 'required|string|max:255',
            'host' => 'required|ipv4', 'port' => 'required|integer|min:1|max:65535',
            'sshUser' => ['required', 'regex:/^[a-z_][a-z0-9_-]{0,30}$/D', 'not_in:root'],
            'inventory' => 'required|boolean', 'confirm' => 'required|accepted',
        ]);
        $vmid = (int) $id;
        $settings = Setting::current()['proxmox'] ?? [];
        $cluster = hash('sha256', $settings['url'] ?? '');
        [$vm, $identity] = $existing->read(new Proxmox($settings), $vmid);
        abort_unless($vm['node'] === $data['node'] && ($vm['name'] ?? '') === $data['guestName'], 409, 'De Proxmox-VM is gewijzigd. Open haar opnieuw.');

        try {
            $server = DB::transaction(function () use ($data, $cluster, $vmid, $identity, $request): ManagedServer {
                abort_if(VmProvision::where('cluster_key', $cluster)->where('vmid', $vmid)
                    ->whereNotIn('state', ['retired', 'cancelled'])->exists(), 409, 'Voor dit VMID bestaat al een Olympra-uitrol.');
                abort_if(ManagedServer::where('host', $data['host'])->exists(), 409, 'Dit IP-adres is al geregistreerd in Olympra.');
                $server = ManagedServer::create([
                    'name' => $data['name'], 'host' => $data['host'], 'port' => $data['port'], 'ssh_user' => $data['sshUser'],
                    'groups' => [], 'subjects' => [], 'ansible_ready' => false,
                    'external_cluster' => $cluster, 'external_vmid' => $vmid, 'external_identity' => $identity,
                    'external_inventory' => $data['inventory'],
                ]);
                AuditEvent::record($request->user()->subject, 'server.existing_registered', $server->id);

                return $server;
            });
        } catch (UniqueConstraintViolationException) {
            abort(409, 'Deze VM is al geregistreerd.');
        }

        return response()->json(['id' => $server->id], 201);
    }

    public function recover(Request $request, string $id): JsonResponse
    {
        $this->admin($request);
        $request->validate(['confirm' => 'required|accepted']);
        $settings = Setting::current()['proxmox'] ?? [];
        $row = VmProvision::findOrFail($id);
        abort_unless($row->cluster_key === hash('sha256', $settings['url'] ?? ''), 409, 'Proxmox-koppeling gewijzigd.');
        abort_unless(in_array($row->state, ['failed', 'interrupted'], true) && ! $row->server_id && ($row->plan['kind'] ?? 'vm') === 'vm', 409, 'Alleen een mislukte, ongekoppelde VM-uitrol kan worden hersteld.');
        abort_unless(in_array($row->stage, ['starting', 'waiting_agent', 'bootstrapping', 'database_setup', 'registering', 'ansible', 'recovering'], true), 409, 'Deze uitrol is te vroeg gestopt voor beheersherstel.');
        abort_if(! empty($row->plan['sshUsers']), 422, 'Deze oude uitrol bevat handmatige SSH-accounts. Herstel die eerst afzonderlijk; automatische herhaling kan bestaande accounts overschrijven.');
        [, , $identity] = app(ProvisionRecovery::class)->inspect(new Proxmox($settings), $row);
        $plan = $row->plan;
        $plan['recoveryIdentity'] = $identity;
        $plan['sourceAccess'] = app(PlaybookSource::class)->snapshot('access');
        if (! empty($plan['applySoftware'])) {
            $plan['sourceSoftware'] = app(PlaybookSource::class)->snapshot('software');
        }
        $plan['sshAccounts'] = [];
        $plan['sshPolicy'] = true;
        DB::transaction(function () use ($row, $plan, $request): void {
            $locked = VmProvision::whereKey($row->id)->lockForUpdate()->firstOrFail();
            abort_unless(in_array($locked->state, ['failed', 'interrupted'], true) && ! $locked->server_id, 409, 'Herstel is al ingepland.');
            $locked->update(['plan' => $plan, 'user_id' => $request->user()->id, 'state' => 'queued', 'stage' => 'recovering', 'result' => ['message' => 'Beheersherstel ingepland; bestaande VM blijft behouden.']]);
            ProvisionVm::dispatch($locked->id)->onQueue('provisioning')->afterCommit();
            AuditEvent::record($request->user()->subject, 'vm.recovery.queued', $locked->id);
        });

        return response()->json(['id' => $row->id, 'vmid' => $row->vmid], 202);
    }

    public function nodeOptions(Request $request): JsonResponse
    {
        $this->admin($request);
        $data = $request->validate(['node' => ['required', 'regex:/^[a-zA-Z0-9][a-zA-Z0-9_-]{0,62}$/D']]);
        $api = new Proxmox(Setting::current()['proxmox'] ?? []);
        abort_unless(collect($api->resources())->contains(fn ($row) => ($row['type'] ?? '') === 'node' && ($row['node'] ?? '') === $data['node']), 422, 'Onbekende Proxmox-node.');

        return response()->json($api->nodeOptions($data['node']));
    }

    public function pools(Request $request): JsonResponse
    {
        $this->admin($request);
        $api = new Proxmox(Setting::current()['proxmox'] ?? []);
        $pools = $api->request('GET', '/pools');
        abort_unless(is_array($pools), 502, 'Proxmox gaf geen geldige poollijst terug.');

        return response()->json(collect($pools)->pluck('poolid')->filter(fn ($id) => is_string($id)
            && preg_match('/^[a-zA-Z0-9][a-zA-Z0-9_-]{0,62}$/D', $id))->unique()->sort()->values());
    }

    public function catalog(Request $request): JsonResponse
    {
        $this->admin($request);
        $settings = Setting::current();
        $api = new Proxmox($settings['proxmox'] ?? []);
        $resources = $api->resources();
        $templates = array_values(array_filter($resources, fn ($row) => ($row['type'] ?? '') === 'qemu' && ! empty($row['template'])));
        $saved = $settings['defaultTemplate'] ?? null;
        $default = $saved && ($saved['clusterKey'] ?? '') === hash('sha256', $settings['proxmox']['url'] ?? '')
            ? collect($templates)->first(fn ($row) => (int) $row['vmid'] === (int) $saved['vmid'] && $row['node'] === $saved['node']) : null;

        $nextId = (int) $api->request('GET', '/cluster/nextid');
        $reserved = VmProvision::where('cluster_key', hash('sha256', $settings['proxmox']['url']))->pluck('vmid')->all();
        $occupied = array_map('intval', array_merge($reserved, array_column($resources, 'vmid')));
        while (in_array($nextId, $occupied, true)) {
            $nextId++;
        }

        return response()->json(['nextId' => $nextId, 'templates' => $templates, 'databaseResources' => self::DATABASE_RESOURCES,
            'vmNetworkDefaults' => $settings['vmNetworkDefaults'] ?? [],
            'defaultTemplate' => $default ? ['vmid' => (int) $default['vmid'], 'node' => $default['node']] : null,
            'defaultTemplateWarning' => $saved && ! $default ? 'Het standaardtemplate is niet meer zichtbaar op de opgeslagen node. Kies en bewaar opnieuw een template.' : null,
            'nodes' => array_values(array_filter($resources, fn ($row) => ($row['type'] ?? '') === 'node')),
            'storages' => array_values(array_filter($resources, fn ($row) => ($row['type'] ?? '') === 'storage'))]);
    }

    public function saveDefaultTemplate(Request $request): JsonResponse
    {
        $this->admin($request);
        $data = $request->validate(['vmid' => 'present|nullable|integer|min:100|max:999999999']);
        $data['vmid'] = $data['vmid'] === null ? null : (int) $data['vmid'];
        $settings = Setting::current();
        $clusterKey = hash('sha256', $settings['proxmox']['url'] ?? '');
        $default = null;
        if ($data['vmid'] !== null) {
            $api = new Proxmox($settings['proxmox'] ?? []);
            $template = collect($api->resources())->first(fn ($row) => ($row['type'] ?? '') === 'qemu'
                && (int) ($row['vmid'] ?? 0) === $data['vmid'] && ! empty($row['template']));
            abort_unless($template, 422, 'Kies een bestaand QEMU-template uit de gekoppelde Proxmox-omgeving.');
            $config = $api->request('GET', '/nodes/'.rawurlencode($template['node']).'/qemu/'.$data['vmid'].'/config');
            abort_unless(collect($config)->contains(fn ($value, $key) => preg_match('/^(ide|scsi|sata)\d+$/D', $key)
                && is_string($value) && str_contains($value, 'cloudinit')), 422, 'Dit template heeft geen cloud-init-drive. Richt die eerst in op Proxmox.');
            $default = ['vmid' => $data['vmid'], 'node' => $template['node'], 'clusterKey' => $clusterKey];
        }
        DB::transaction(function () use ($default, $clusterKey): void {
            $current = Setting::query()->lockForUpdate()->find(1)?->value ?? Setting::current();
            abort_unless(hash('sha256', $current['proxmox']['url'] ?? '') === $clusterKey, 409, 'De Proxmox-koppeling is gewijzigd. Laad de templates opnieuw.');
            Setting::saveCurrent([...$current, 'defaultTemplate' => $default]);
        });
        AuditEvent::record($request->user()->subject, 'proxmox.default-template.updated', (string) ($data['vmid'] ?? 'none'));

        return response()->json(['defaultTemplate' => $default ? ['vmid' => $default['vmid'], 'node' => $default['node']] : null]);
    }

    public function index(Request $request): JsonResponse
    {
        $this->admin($request);

        return response()->json(VmProvision::latest()->limit(30)->get()->map(fn ($row) => ['id' => $row->id, 'vmid' => $row->vmid,
            'name' => $row->plan['name'], 'displayName' => $row->plan['displayName'] ?? $row->plan['name'],
            'environment' => $row->environment(),
            'databaseEngine' => $row->databaseEngine(),
            'kind' => $row->plan['kind'] ?? 'vm', 'state' => $row->state, 'stage' => $row->stage, 'serverId' => $row->server_id,
            'result' => $row->result, 'created' => $row->created_at->toIso8601String()]));
    }

    public function store(Request $request, GuestBootstrap $bootstrap): JsonResponse
    {
        $this->admin($request);
        $data = $request->validate(['name' => ['required', 'string', 'regex:/^[a-z](?:[a-z0-9-]{0,61}[a-z0-9])?$/D'],
            'displayName' => ['nullable', 'string', 'max:80', 'not_regex:/[\p{C}\p{Zl}\p{Zp}]/u'],
            'profile' => 'sometimes|required|in:general,database,database-test',
            'environment' => 'nullable|required_if:profile,database|in:test,acceptatie,productie,all',
            'databaseEngine' => 'exclude_unless:profile,database|sometimes|required|in:postgresql,mariadb',
            'vmid' => 'required|integer|min:100|max:999999999', 'template' => 'required|integer|min:100',
            'node' => ['required', 'regex:/^[a-zA-Z0-9][a-zA-Z0-9_-]{0,62}$/D'],
            'storage' => ['required', 'regex:/^[a-zA-Z0-9][a-zA-Z0-9_.-]{0,62}$/D'],
            'pool' => ['nullable', 'regex:/^[a-zA-Z0-9][a-zA-Z0-9_.-]{0,62}$/D'],
            'bridge' => ['required', 'regex:/^[a-zA-Z][a-zA-Z0-9_.-]{0,30}$/D'], 'vlan' => 'nullable|integer|min:1|max:4094',
            'cores' => 'required|integer|min:1|max:32', 'memory' => 'required|integer|min:1024|max:20480|multiple_of:1024', 'diskGiB' => 'nullable|integer|min:8|max:2048',
            'ipv4' => 'nullable|string|max:32', 'gateway' => 'nullable|ipv4',
            'groups' => 'present|array|max:100', 'groups.*' => 'string|max:200', 'subjects' => 'present|array|max:100', 'subjects.*' => 'string|max:200',
            'applySoftware' => 'sometimes|boolean', 'sshAccounts' => 'sometimes|array|max:10', 'sshAccounts.*.userId' => 'required|integer|distinct|exists:users,id', 'sshAccounts.*.sudo' => 'required|boolean',
            'sshUsers' => 'present|array|max:10', 'sshUsers.*.name' => ['required', 'distinct', 'regex:/^[a-z_][a-z0-9_-]{0,30}$/D', 'not_in:root,olympra,olympra-apps,olympra-bootstrap,daemon,nobody,www-data'],
            'sshUsers.*.sudo' => 'required|boolean', 'sshUsers.*.publicKeys' => 'required|array|min:1|max:5',
            'sshUsers.*.publicKeys.*' => ['required', 'string', 'max:2048', 'regex:/^(ssh-ed25519|ssh-rsa|ecdsa-sha2-nistp(256|384|521)) [A-Za-z0-9+\/=]+(?: [^\r\n]*)?$/D']]);
        if (! empty($data['ipv4'])) {
            $parts = explode('/', $data['ipv4']);
            abort_unless(count($parts) === 2 && filter_var($parts[0], FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | FILTER_FLAG_NO_RES_RANGE)
                && ctype_digit($parts[1]) && (int) $parts[1] >= 1 && (int) $parts[1] <= 32 && ! empty($data['gateway']), 422, 'Gebruik IPv4/prefix plus gateway, of laat beide leeg voor DHCP.');
        } else {
            abort_if(! empty($data['gateway']), 422, 'Een gateway vereist een vast IPv4-adres.');
        }
        abort_if(collect($data['sshUsers'])->contains(fn ($account) => str_starts_with($account['name'], 'opuser')), 422, 'Het voorvoegsel opuser is gereserveerd voor Olympra-accounts.');
        abort_if(! empty($data['sshUsers']) || ! empty($data['sshAccounts']), 422, 'SSH en sudo volgen automatisch de hubrol en servertoewijzing.');
        $assigned = $request->validate(['assignedUsers' => 'sometimes|array|max:500', 'assignedUsers.*' => 'required|integer|distinct|exists:users,id']);
        if (($data['profile'] ?? '') === 'database-test') {
            abort_if(isset($data['environment']) && $data['environment'] !== 'test', 422, 'Kies het profiel Databasehost voor een andere omgeving.');
            $data['profile'] = 'database';
            $data['environment'] = 'test';
        }
        if (($data['profile'] ?? '') === 'database') {
            $data['databaseEngine'] ??= 'postgresql';
            $minimum = self::DATABASE_RESOURCES['minimum'];
            $errors = [];
            if ($data['cores'] < $minimum['cores']) {
                $errors['cores'] = 'Een databasehost heeft minimaal '.$minimum['cores'].' vCPU nodig.';
            }
            if ($data['memory'] < $minimum['memory']) {
                $errors['memory'] = 'Een databasehost heeft minimaal '.($minimum['memory'] / 1024).' GB RAM nodig.';
            }
            if (($data['diskGiB'] ?? 0) < $minimum['diskGiB']) {
                $errors['diskGiB'] = 'Een databasehost heeft minimaal '.$minimum['diskGiB'].' GiB schijfruimte nodig.';
            }
            if ($errors) {
                throw ValidationException::withMessages($errors);
            }
        }
        abort_if(($data['profile'] ?? '') === 'database' && ($data['groups'] || $data['subjects'] || ! empty($assigned['assignedUsers'])),
            422, 'Databasehosts worden door superusers beheerd. Databasetoegang wordt afzonderlijk ingesteld.');
        $data['subjects'] = array_values(array_unique([...$data['subjects'], ...User::whereIn('id', $assigned['assignedUsers'] ?? [])->pluck('subject')->all()]));
        $data['sshPolicy'] = true;
        $managed = [];
        abort_if(count($managed) + count($data['sshUsers']) > 10 || count(array_unique(array_column([...$managed, ...$data['sshUsers']], 'name'))) !== count($managed) + count($data['sshUsers']), 422, 'Dubbele SSH-gebruikersnaam of te veel accounts.');
        $data['vmRoot'] = app(VmLayout::class)->settings()['root'];
        $bootstrap->script([...$data['sshUsers'], ...$managed], $data['vmRoot']); // Fail before enqueueing if the public key or payload is invalid.
        $settings = Setting::current()['proxmox'] ?? [];
        $resources = (new Proxmox($settings))->resources();
        $template = collect($resources)->first(fn ($row) => ($row['type'] ?? '') === 'qemu' && (int) ($row['vmid'] ?? 0) === $data['template'] && ! empty($row['template']));
        abort_unless($template, 422, 'Kies een bestaand QEMU-template.');
        abort_unless(collect($resources)->contains(fn ($row) => ($row['type'] ?? '') === 'node' && ($row['node'] ?? '') === $data['node']), 422);
        abort_if(collect($resources)->contains(fn ($row) => (int) ($row['vmid'] ?? 0) === $data['vmid']), 409, 'VMID is al in gebruik.');
        (new Proxmox($settings))->assertNodeOptions($data['node'], $data['storage'], $data['bridge']);
        $data['sourceNode'] = $template['node'];
        $templateConfig = (new Proxmox($settings))->request('GET', '/nodes/'.rawurlencode($template['node']).'/qemu/'.$data['template'].'/config');
        abort_unless(collect($templateConfig)->contains(fn ($value, $key) => preg_match('/^(ide|scsi|sata)\d+$/D', $key) && is_string($value) && str_contains($value, 'cloudinit')), 422, 'Template heeft geen cloud-init-drive.');
        $provisionId = (string) Str::uuid();
        $data['engine'] = 'opentofu';
        $data['infrastructure'] = app(OpenTofuConfiguration::class)->initial($data, $templateConfig, $provisionId, $bootstrap->publicKey());
        $data['sourceAccess'] = app(PlaybookSource::class)->snapshot('access');
        $data['applySoftware'] = $data['applySoftware'] ?? true;
        if ($data['applySoftware']) {
            $data['sourceSoftware'] = app(PlaybookSource::class)->snapshot('software');
            $data['softwareProfile'] = app(PlaybookSource::class)->settings()['defaults'];
            $data['softwareProfile']['zabbix']['hostname'] = $data['name'];
            abort_if($data['softwareProfile']['zabbix']['enabled'] && (empty($data['softwareProfile']['zabbix']['server']) || empty($data['softwareProfile']['zabbix']['activeServer'])), 422, 'Stel eerst de centrale Zabbix-server/proxy in.');
        }
        try {
            $row = DB::transaction(function () use ($data, $request, $settings, $provisionId): VmProvision {
                $row = VmProvision::create(['id' => $provisionId, 'user_id' => $request->user()->id, 'cluster_key' => hash('sha256', $settings['url']),
                    'vmid' => $data['vmid'], 'plan' => $data, 'state' => 'queued', 'stage' => 'queued']);
                ProvisionVm::dispatch($row->id)->onQueue('provisioning')->afterCommit();
                AuditEvent::record($request->user()->subject, 'vm.queued', $row->id);

                return $row;
            });
        } catch (UniqueConstraintViolationException) {
            abort(409, 'Voor dit VMID is al een uitrol aangevraagd. Bekijk de bestaande taak.');
        }

        return response()->json(['id' => $row->id, 'vmid' => $row->vmid], 202);
    }
}
