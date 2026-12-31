<?php

namespace App\Http\Controllers;

use App\Jobs\RunDeployment;
use App\Models\Application;
use App\Models\AuditEvent;
use App\Models\Deployment;
use App\Models\GitlabAccount;
use App\Models\ManagedServer;
use App\Models\ManagementRun;
use App\Models\Setting;
use App\Models\User;
use App\Models\VmProvision;
use App\Services\AccessPolicy;
use App\Services\AutomaticSshAccess;
use App\Services\Branding;
use App\Services\ExistingProxmoxVm;
use App\Services\GitLab;
use App\Services\InventoryCollection;
use App\Services\Proxmox;
use App\Services\StackReservations;
use App\Services\VmLayout;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

class PortalController extends Controller
{
    private function admin(Request $request): void
    {
        abort_unless($request->user()->role === 'admin', 403);
    }

    private function server(Request $request, string $id): ManagedServer
    {
        $server = ManagedServer::findOrFail($id);
        abort_unless($server->visibleTo($request->user()), 404);

        return $server;
    }

    private function shape(ManagedServer $server): array
    {
        return ['id' => $server->id, 'name' => $server->displayName(), 'isHub' => $server->isHub(), 'host' => $server->host, 'port' => $server->port,
            'databaseHost' => (bool) $server->database_host,
            'kumaRegistration' => $server->kuma_registration_state, 'sshUser' => $server->ssh_user, 'groups' => $server->groups, 'subjects' => $server->subjects, 'mode' => 'ssh'];
    }

    private function audit(Request $request, string $action, string $object = ''): void
    {
        AuditEvent::record($request->user()->subject, $action, $object);
    }

    private function https(string $url): string
    {
        $parts = parse_url($url);
        abort_unless($parts && ($parts['scheme'] ?? '') === 'https' && isset($parts['host']) && ! isset($parts['user']) && ! isset($parts['pass']) && ! isset($parts['query']) && ! isset($parts['fragment']), 422, 'Alleen HTTPS-URL zonder credentials of query.');

        return rtrim($url, '/');
    }

    public function me(Request $request): JsonResponse
    {
        $user = $request->user();
        $settings = Setting::current();

        return response()->json(['restrictedManagement' => config('olympra.network_profile') === 'restricted', 'kumaUrl' => $user->role === 'admin' ? (config('olympra.network_profile') === 'restricted' ? 'http://127.0.0.1:3301/' : 'https://'.$request->getHost().':8445/') : null, 'name' => $settings['name'], 'authMode' => $settings['authMode'], 'branding' => Branding::publicSettings(), 'csrf' => csrf_token(),
            'mandatoryMfa' => AccessPolicy::active(), 'actor' => ['id' => $user->id, 'sub' => $user->subject, 'name' => $user->name, 'email' => $user->email, 'role' => $user->role, 'localLogin' => ($user->local_login_enabled || $user->subject === 'local:breakglass'), 'mfaEnabled' => (bool) $user->getAppAuthenticationSecret(), 'authentikLinked' => (bool) $user->authentik_subject, 'managedLocally' => $user->managed_locally, 'groups' => $user->groups ?? []]]);
    }

    public function settings(Request $request): JsonResponse
    {
        $this->admin($request);
        $settings = Setting::current();
        $settings['canSetPublicUrl'] = $request->user()->isSuperUser();
        unset($settings['welcomeMail'], $settings['databaseHostSetup']);
        $settings['activePublicUrl'] = ($settings['publicUrl'] ?? '') ?: config('app.url');
        $settings['oidc']['hasSecret'] = (bool) $settings['oidc']['clientSecret'];
        $settings['oidc']['clientSecret'] = '';
        $settings['proxmox'] = [...($settings['proxmox'] ?? []), 'hasSecret' => ! empty($settings['proxmox']['tokenSecret']), 'tokenSecret' => ''];
        $settings['proxmox']['hasCa'] = ! empty($settings['proxmox']['caFile']);
        unset($settings['oidcVerified'], $settings['proxmox']['caFile'], $settings['ansible'], $settings['kuma'], $settings['zabbix'], $settings['zabbixRegistration'], $settings['coolify'], $settings['centralDatabase'], $settings['routing']);

        return response()->json($settings);
    }

    public function overview(Request $request): JsonResponse
    {
        $user = $request->user();
        $servers = ManagedServer::all()->filter(fn ($server) => $server->visibleTo($user))->values();
        $apps = Application::all()->filter(fn ($app) => $app->engine === 'coolify' ? $app->visibleTo($user) : $servers->contains('id', $app->server_id))->values();
        $jobs = Deployment::where(fn ($query) => $query->whereIn('application_id', $apps->pluck('id'))->orWhere(fn ($inventory) => $inventory->whereNull('application_id')->whereIn('server_id', $servers->pluck('id'))));

        $managementRuns = ManagementRun::whereIn('server_id', $servers->pluck('id'));
        $activeOnly = $request->boolean('active');
        $activeDeployments = (clone $jobs)->whereIn('state', ['queued', 'running', 'submitted']);
        $activeManagement = (clone $managementRuns)->whereIn('state', ['queued', 'running']);
        $activeProvisions = $user->role === 'admin' ? VmProvision::whereIn('state', ['queued', 'running']) : null;
        if ($request->boolean('summary') && ! $activeOnly) {
            $recentDeployments = (clone $jobs)->latest()->limit(5)->get(['server_id', 'action', 'state', 'created_at']);
            $recentManagement = (clone $managementRuns)->latest()->limit(5)->get(['server_id', 'action', 'state', 'created_at']);
            $recent = $recentDeployments->toBase()->concat($recentManagement->map(fn (ManagementRun $run) => [
                'server_id' => $run->server_id, 'action' => 'ansible:'.$run->action, 'state' => $run->state, 'created_at' => $run->created_at,
            ]))->sortByDesc('created_at')->take(5)->values();
            $names = $servers->keyBy('id');
            $build = base_path('BUILD_ID');

            return response()->json([
                'version' => Str::after(config('olympra.portal_image', ''), 'olympra-portal:') ?: null,
                'build' => is_file($build) ? trim(file_get_contents($build)) : null,
                'counts' => ['servers' => $servers->count(), 'stacks' => $apps->where('engine', 'coolify')->count(),
                    'activeJobs' => $activeDeployments->count() + $activeManagement->count() + ($activeProvisions?->count() ?? 0)],
                'servers' => $servers->sortBy('name', SORT_NATURAL | SORT_FLAG_CASE)->take(4)->values()
                    ->map(fn (ManagedServer $server) => ['id' => $server->id, 'name' => $server->displayName(), 'host' => $server->host]),
                'jobs' => $recent->map(fn ($job) => ['server' => $names->get($job['server_id'])?->displayName(), 'action' => $job['action'],
                    'state' => $job['state'], 'created' => $job['created_at']->toIso8601String()]),
            ]);
        }
        $management = $activeOnly ? $activeManagement->latest()->get() : (clone $managementRuns)->latest()->limit(50)->get();
        $provisions = $activeOnly ? $activeProvisions?->latest()->get() : null;
        $inventory = app(InventoryCollection::class);
        $interval = $inventory->settings()['intervalMinutes'];
        $serverRows = $servers->map(fn ($server) => [...$this->shape($server), 'observedAt' => $server->snapshot['observedAt'] ?? null,
            'containerCount' => $inventory->containerCount($server, $interval)]);
        $buildFile = base_path('BUILD_ID');

        return response()->json([
            'version' => Str::after(config('olympra.portal_image', ''), 'olympra-portal:') ?: null,
            'build' => is_file($buildFile) ? trim(file_get_contents($buildFile)) : null,
            'managementRuns' => $management->map(fn ($run) => ['id' => $run->id, 'serverId' => $run->server_id, 'action' => 'ansible:'.$run->action, 'state' => $run->state, 'commit' => $run->plan['source']['commit'] ?? '', 'error' => $run->result['error'] ?? null, 'created' => $run->created_at->toIso8601String()]),
            'provisions' => $provisions?->map(fn ($row) => ['name' => $row->plan['displayName'] ?? $row->plan['name'] ?? 'VM '.$row->vmid,
                'vmid' => $row->vmid, 'state' => $row->state, 'stage' => $row->stage, 'created' => $row->created_at->toIso8601String()]) ?? [],
            'counts' => ['servers' => $servers->count(), ...$this->dockerTotals($serverRows),
                'applications' => $apps->count(),
                'stacks' => $apps->where('engine', 'coolify')->count(),
                'jobs' => $jobs->count() + $managementRuns->count(),
                'activeJobs' => $activeDeployments->count() + $activeManagement->count() + ($activeProvisions?->count() ?? 0)],
            'servers' => $serverRows,
            'applications' => $apps->map(fn ($app) => ['id' => $app->id, 'engine' => $app->engine, 'serverId' => $app->server_id, 'slug' => $app->slug, 'stackName' => $app->stackName(),
                'project' => $app->project, 'repository' => $app->provider_data['repository'] ?? null,
                'repositoryProvider' => $app->provider_data['repositoryProvider'] ?? null,
                'port' => $app->port, 'autoDeploy' => $app->auto_deploy, 'autoBranch' => $app->auto_branch]),
            'jobs' => ($activeOnly ? $activeDeployments->latest()->get() : $jobs->latest()->limit(50)->get())->map(fn ($job) => ['id' => $job->id, 'serverId' => $job->server_id,
                'action' => $job->action, 'state' => $job->state, 'sha' => $job->sha, 'error' => $job->result['error'] ?? null,
                'created' => $job->created_at->toIso8601String()]),
        ]);
    }

    public function dockerCounts(Request $request, InventoryCollection $inventory): JsonResponse
    {
        $interval = $inventory->settings()['intervalMinutes'];
        $servers = ManagedServer::all()->filter(fn (ManagedServer $server) => $server->visibleTo($request->user()))
            ->map(fn (ManagedServer $server) => ['id' => $server->id, 'containerCount' => $inventory->containerCount($server, $interval)])->values();

        return response()->json(['counts' => $this->dockerTotals($servers), 'servers' => $servers])->header('Cache-Control', 'no-store');
    }

    /**
     * @param  Collection<int, array{containerCount: int|null, ...}>  $servers
     * @return array{containers: int|null, containerSourcesUnavailable: int}
     */
    private function dockerTotals(Collection $servers): array
    {
        $counts = $servers->pluck('containerCount')->filter(fn ($count) => $count !== null);

        return ['containers' => $counts->isEmpty() ? null : $counts->sum(), 'containerSourcesUnavailable' => $servers->count() - $counts->count()];
    }

    public function saveSettings(Request $request): JsonResponse
    {
        $this->admin($request);
        abort_if($request->exists('publicUrl') && ! $request->user()->isSuperUser(), 403);
        $data = $request->validate(['name' => 'required|string|max:80', 'gitlabUrl' => 'nullable|string|max:300',
            'publicUrl' => ['sometimes', 'nullable', 'string', 'max:255', 'url:https', 'regex:~\Ahttps://[a-zA-Z0-9](?:[a-zA-Z0-9.-]*[a-zA-Z0-9])?(?::(?:443|8444))?/?\z~'],
            'authMode' => 'required|in:local,authentik', 'oidc.issuer' => 'required|string|max:500', 'oidc.clientId' => 'nullable|string|max:200',
            'oidc.clientSecret' => 'nullable|string|max:2048', 'oidc.adminGroup' => 'required|string|max:100',
            'oidc.operatorGroup' => 'required|string|max:100', 'oidc.viewerGroup' => 'required|string|max:100',
            'proxmox.url' => 'nullable|string|max:300', 'proxmox.tokenId' => ['nullable', 'regex:/^[a-zA-Z0-9_.@-]+![a-zA-Z0-9_.-]+$/D'],
            'proxmox.tokenSecret' => ['nullable', 'string', 'max:256', 'regex:/^[a-zA-Z0-9_.-]+$/D'],
            'vmNetworkDefaults' => 'sometimes|array:test,acceptatie,productie',
            'vmNetworkDefaults.*' => 'array:bridge,vlan',
            'vmNetworkDefaults.*.bridge' => ['nullable', 'required_with:vmNetworkDefaults.*.vlan', 'regex:/^[a-zA-Z][a-zA-Z0-9_.-]{0,30}$/D'],
            'vmNetworkDefaults.*.vlan' => 'nullable|integer|min:1|max:4094']);
        $settings = Setting::current();
        $oidc = $data['oidc'];
        $oidc['issuer'] = $this->https($oidc['issuer']).'/';
        $oidc['clientId'] = $oidc['clientId'] ?? '';
        $oidc['clientSecret'] = $oidc['clientSecret'] ?: $settings['oidc']['clientSecret'];
        abort_unless(count(array_unique([$oidc['adminGroup'], $oidc['operatorGroup'], $oidc['viewerGroup']])) === 3, 422, 'Gebruik drie verschillende groepen.');
        $fingerprint = hash('sha256', serialize($oidc));
        if ($data['authMode'] === 'authentik') {
            abort_unless(($settings['oidcVerified'] ?? null) === $fingerprint, 422, 'Test eerst de Authentik-login met de beheergroep.');
        }
        $proxmox = ['url' => empty($data['proxmox']['url']) ? '' : $this->https($data['proxmox']['url']),
            'tokenId' => $data['proxmox']['tokenId'] ?? '', 'tokenSecret' => ($data['proxmox']['tokenSecret'] ?? '') ?: ($settings['proxmox']['tokenSecret'] ?? '')];
        $gitlabUrl = empty($data['gitlabUrl']) ? '' : $this->https($data['gitlabUrl']);
        abort_if(strtolower((string) parse_url($gitlabUrl, PHP_URL_HOST)) === 'github.com' && $gitlabUrl !== (Setting::current()['gitlabUrl'] ?? ''),
            422, 'Gebruik voor GitHub het formulier Nieuwe stack uit repository.');
        DB::transaction(function () use ($data, $gitlabUrl, $oidc, $proxmox): void {
            $current = Setting::query()->lockForUpdate()->find(1)?->value ?? Setting::current();
            $default = ($current['proxmox']['url'] ?? '') === $proxmox['url'] ? ($current['defaultTemplate'] ?? null) : null;
            if (($current['proxmox']['url'] ?? '') === $proxmox['url'] && ! empty($current['proxmox']['caFile'])) {
                $proxmox['caFile'] = $current['proxmox']['caFile'];
            }
            if (array_key_exists('publicUrl', $data)) {
                $current['publicUrl'] = rtrim($data['publicUrl'] ?? '', '/');
            }
            if (array_key_exists('vmNetworkDefaults', $data)) {
                $current['vmNetworkDefaults'] = array_filter($data['vmNetworkDefaults'], fn (array $network) => ! empty($network['bridge']));
            } elseif (($current['proxmox']['url'] ?? '') !== $proxmox['url']) {
                unset($current['vmNetworkDefaults']);
            }
            Setting::saveCurrent([...$current, 'name' => $data['name'], 'gitlabUrl' => $gitlabUrl,
                'authMode' => $data['authMode'], 'oidc' => $oidc, 'proxmox' => $proxmox, 'defaultTemplate' => $default]);
        });
        $this->audit($request, 'settings.updated');

        return response()->json(['ok' => true]);
    }

    public function password(Request $request): JsonResponse
    {
        abort_unless($request->user()->local_login_enabled || $request->user()->subject === 'local:breakglass', 403);
        $data = $request->validate(['current' => 'required|string|max:256', 'password' => 'required|string|min:16|max:256']);
        abort_unless(Hash::check($data['current'], $request->user()->password), 403);
        $request->user()->update(['password' => $data['password']]);
        DB::table('sessions')->where('user_id', $request->user()->id)->delete();
        $this->audit($request, 'breakglass.password.changed');
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return response()->json(['ok' => true]);
    }

    public function logout(Request $request): JsonResponse
    {
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return response()->json(['ok' => true]);
    }

    public function servers(Request $request): JsonResponse
    {
        return response()->json(ManagedServer::all()->filter(fn ($server) => $server->visibleTo($request->user()))->map(fn ($server) => $this->shape($server))->values());
    }

    public function saveServer(Request $request, ?string $id = null): JsonResponse
    {
        $this->admin($request);
        $data = $request->validate(['name' => 'required|string|max:100', 'host' => ['required', 'string', 'regex:/^[a-zA-Z0-9][a-zA-Z0-9.:-]{0,252}$/D'],
            'port' => 'required|integer|min:1|max:65535', 'sshUser' => ['required', 'string', 'regex:/^[a-z_][a-z0-9_-]{0,30}$/D'],
            'groups' => 'present|array|max:100', 'groups.*' => 'string|max:200', 'subjects' => 'present|array|max:100', 'subjects.*' => 'string|max:200']);
        $server = $id ? $this->server($request, $id) : new ManagedServer;
        abort_if($server->retiring_at, 409, 'Deze VM wordt verwijderd.');
        abort_if($server->external_vmid !== null && ($data['host'] !== $server->host
            || (int) $data['port'] !== $server->port || $data['sshUser'] !== $server->ssh_user),
            422, 'Wijzig de SSH-verbinding via de inventarisinstellingen van deze bestaande VM.');
        abort_if($id && $server->isHub() && $data['host'] !== $server->host, 422, 'Wijzig het hostadres van de Olympra-hub niet.');
        $data['ssh_user'] = $data['sshUser'];
        unset($data['sshUser']);
        $server->fill($data)->save();
        AutomaticSshAccess::changed();
        $this->audit($request, 'server.saved', $server->id);

        return response()->json(['id' => $server->id]);
    }

    public function resources(Request $request, string $id): JsonResponse
    {
        $server = $this->server($request, $id);
        $settings = Setting::current()['proxmox'] ?? [];
        $row = VmProvision::where('server_id', $server->id)->where('state', 'succeeded')->first();
        if ($server->external_vmid !== null) {
            abort_unless($server->external_cluster === hash('sha256', $settings['url'] ?? ''), 409, 'Proxmox-koppeling gewijzigd.');
            $vmid = (int) $server->external_vmid;
            [$vm, $identity] = app(ExistingProxmoxVm::class)->read(new Proxmox($settings), $vmid);
            abort_unless(hash_equals($server->external_identity, $identity), 409, 'Dit VMID verwijst naar een andere Proxmox-VM.');
        } elseif ($row) {
            $vmid = $row->vmid;
            abort_unless($row->cluster_key === hash('sha256', $settings['url'] ?? ''), 409, 'Proxmox-koppeling gewijzigd.');
            $vm = collect((new Proxmox($settings))->resources())->first(fn ($item) => ($item['type'] ?? '') === 'qemu' && (int) ($item['vmid'] ?? 0) === $vmid && empty($item['template']) && ($item['node'] ?? '') === $row->plan['node'] && ($item['name'] ?? '') === $row->plan['name']);
            abort_unless($vm, 409, 'De oorspronkelijke VM is niet zichtbaar of gewijzigd.');
        } else {
            return response()->json(['supported' => false]);
        }

        return response()->json(['supported' => true, 'vmid' => $vmid, 'node' => $vm['node'], 'status' => $vm['status'] ?? 'unknown',
            'cpu' => isset($vm['cpu']) ? (float) $vm['cpu'] : null, 'cpus' => isset($vm['maxcpu']) ? (int) $vm['maxcpu'] : null,
            'memory' => isset($vm['mem']) ? (int) $vm['mem'] : null, 'maxMemory' => isset($vm['maxmem']) ? (int) $vm['maxmem'] : null,
            'observedAt' => now()->toIso8601String()]);
    }

    public function detail(Request $request, string $id): JsonResponse
    {
        $server = $this->server($request, $id);
        $user = $request->user();
        $apps = Application::where('server_id', $id)->get()->filter(fn ($app) => $app->engine !== 'coolify' || $app->visibleTo($user))->values();
        $jobs = Deployment::where('server_id', $id)->where(fn ($query) => $query->whereNull('application_id')->orWhereIn('application_id', $apps->pluck('id')))->latest()->limit(30)->get()->map(fn ($job) => ['id' => $job->id, 'created' => $job->created_at->toIso8601String(), 'state' => $job->state,
            'value' => ['action' => $job->action, 'sha' => $job->sha, 'error' => $job->result['error'] ?? null]]);

        $inventory = app(InventoryCollection::class);
        $inventorySettings = $inventory->settings();
        $snapshot = $inventory->publicSnapshot($server, $inventorySettings['intervalMinutes']);
        $provision = VmProvision::where('server_id', $id)->where('state', 'succeeded')->latest()->first();

        return response()->json(['existingVm' => $server->external_vmid !== null, 'externalInventory' => $server->external_inventory,
            'canOpenSsh' => $server->sshManageableBy($user) || $server->canPrepareExistingSsh($user),
            'canInventory' => $server->inventoryableBy($user), 'canManageSoftware' => $server->softwareManageableBy($user),
            'vmPaths' => app(VmLayout::class)->forServer($server), 'server' => [...$this->shape($server), 'environment' => $provision?->environment(), 'databaseEngine' => $provision?->databaseEngine()], 'snapshot' => $snapshot,
            'containerCount' => $inventory->containerCount($server, $inventorySettings['intervalMinutes']), 'deploy' => $server->manageableBy($user), 'canDeployApps' => $server->deployableBy($user), 'retiring' => (bool) $server->retiring_at, 'jobs' => $jobs, 'inventory' => $inventorySettings,
            'apps' => $apps->map(fn ($app) => ['id' => $app->id, 'engine' => $app->engine, 'slug' => $app->slug, 'stackName' => $app->stackName(), 'project' => $app->project, 'port' => $app->port,
                'ownerDeleted' => ! User::whereKey($app->user_id)->exists(),
                'canConfigureHook' => User::whereKey($app->user_id)->exists() && $server->deployableBy($user) && ($user->isSuperUser() || $app->user_id === $user->id),
                'canDeploy' => User::whereKey($app->user_id)->exists() && $server->deployableBy($user) && ($user->isSuperUser() || $app->user_id === $user->id),
                'containerPort' => $app->container_port, 'autoDeploy' => $app->auto_deploy, 'autoBranch' => $app->auto_branch,
                ...($app->engine === 'coolify' ? ['status' => $app->provider_data['status'] ?? ($app->provider_uuid ? 'unknown' : 'not-deployed'),
                    'statusObservedAt' => $app->provider_data['statusObservedAt'] ?? null] : [])])]);
    }

    private function queue(Request $request, ManagedServer $server, string $action, ?Application $app = null, ?string $sha = null): Deployment
    {
        abort_unless($server->deployableBy($request->user()), 403);
        // The server lock in the worker serializes execution; this is an early UI conflict check.
        abort_if(Deployment::where('server_id', $server->id)->whereIn('state', ['queued', 'running'])->exists(), 409, 'Er loopt al een taak voor deze server.');
        $job = Deployment::create(['server_id' => $server->id, 'application_id' => $app?->id, 'user_id' => $request->user()->id, 'action' => $action, 'state' => 'queued', 'sha' => $sha]);
        RunDeployment::dispatch($job->id);
        $this->audit($request, $action.'.queued', $job->id);

        return $job;
    }

    public function refresh(Request $request, string $id): JsonResponse
    {
        $data = $request->validate(['automatic' => 'sometimes|boolean']);
        $server = $this->server($request, $id);
        abort_unless($server->inventoryableBy($request->user()), 403);
        $result = app(InventoryCollection::class)->request($server, $request->user(), (bool) ($data['automatic'] ?? false));

        return response()->json($result, in_array($result['state'], ['queued', 'running'], true) ? 202 : 200);
    }

    public function existingInventory(Request $request, string $id): JsonResponse
    {
        $this->admin($request);
        $server = $this->server($request, $id);
        abort_unless($server->external_vmid !== null && ! $server->retiring_at, 404);
        $data = $request->validate(['enabled' => 'required|boolean', 'port' => 'required|integer|min:1|max:65535',
            'sshUser' => ['required', 'regex:/^[a-z_][a-z0-9_-]{0,30}$/D', 'not_in:root']]);
        $server->update(['external_inventory' => $data['enabled'], 'port' => $data['port'], 'ssh_user' => $data['sshUser']]);
        $this->audit($request, 'server.existing_inventory.updated', $server->id);

        return response()->json(['ok' => true]);
    }

    public function gitlab(Request $request): JsonResponse
    {
        $account = GitlabAccount::where('user_id', $request->user()->id)->first();
        $base = Setting::current()['gitlabUrl'];

        return response()->json(['base' => $base, 'connected' => $account && $account->base === $base, 'username' => $account?->base === $base ? $account->username : '',
            'backgroundAccess' => $request->user()->subject === 'local:breakglass' || (bool) $request->user()->authentik_refresh_token]);
    }

    public function connectGitlab(Request $request): JsonResponse
    {
        $data = $request->validate(['token' => 'required|string|min:10|max:512']);
        $base = Setting::current()['gitlabUrl'];
        abort_unless($base, 409, 'Stel eerst de GitLab-URL in.');
        $account = (new GitLab($base, $data['token']))->me();
        abort_unless(($account['state'] ?? '') === 'active', 403);
        GitlabAccount::updateOrCreate(['user_id' => $request->user()->id], ['base' => $base, 'token' => $data['token'], 'username' => $account['username']]);
        $this->audit($request, 'gitlab.connected');

        return response()->json(['ok' => true]);
    }

    public function disconnectGitlab(Request $request): JsonResponse
    {
        GitlabAccount::where('user_id', $request->user()->id)->delete();
        $this->audit($request, 'gitlab.disconnected');

        return response()->json(['ok' => true]);
    }

    public function projects(Request $request): JsonResponse
    {
        return response()->json(GitLab::forUser($request->user())->projects((string) $request->query('search', '')));
    }

    public function createApp(Request $request): JsonResponse
    {
        $data = $request->validate(['serverId' => 'required|uuid', 'project' => 'required|integer|min:1', 'slug' => ['required', 'regex:/^[a-z][a-z0-9-]{0,39}$/D'],
            'port' => 'required|integer|min:20000|max:40000', 'containerPort' => 'required|integer|min:1|max:65535']);
        $server = $this->server($request, $data['serverId']);
        abort_unless($server->deployableBy($request->user()), 403);
        GitLab::forUser($request->user())->commit($data['project'], 'HEAD');
        $app = Cache::lock('stack-reservation', 10)->block(2, function () use ($server, $request, $data): Application {
            abort_if($server->refresh()->retiring_at, 409, 'Deze VM wordt verwijderd.');
            app(StackReservations::class)->assertFree($server->id, (int) $data['port']);
            abort_if(Application::where('server_id', $server->id)->where('slug', $data['slug'])->exists(), 409);

            return Application::create(['server_id' => $server->id, 'user_id' => $request->user()->id, 'slug' => $data['slug'], 'project' => $data['project'], 'port' => $data['port'], 'container_port' => $data['containerPort']]);
        });
        $this->audit($request, 'app.created', $app->id);

        return response()->json(['id' => $app->id], 201);
    }

    public function deploy(Request $request, string $id): JsonResponse
    {
        $app = Application::findOrFail($id);
        abort_unless($app->user_id === $request->user()->id || $request->user()->isSuperUser(), 404);
        $server = $this->server($request, $app->server_id);
        abort_unless($server->deployableBy($request->user()), 403);
        $data = $request->validate(['revision' => 'required|string|max:160']);
        $sha = GitLab::forUser(User::findOrFail($app->user_id))->commit($app->project, $data['revision']);

        return response()->json(['id' => $this->queue($request, $server, 'deploy', $app, $sha)->id, 'sha' => $sha], 202);
    }

    public function auditLog(Request $request): JsonResponse
    {
        $this->admin($request);

        return response()->json(AuditEvent::latest('id')->limit(100)->get());
    }

    public function testProxmox(Request $request): JsonResponse
    {
        $this->admin($request);
        $resources = (new Proxmox(Setting::current()['proxmox'] ?? []))->resources();
        $this->audit($request, 'proxmox.test.succeeded');

        return response()->json(['ok' => true, 'resources' => $resources]);
    }
}
