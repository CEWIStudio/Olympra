<?php

namespace App\Http\Controllers;

use App\Jobs\ConnectCoolifyServer;
use App\Jobs\RunDeployment;
use App\Models\Application;
use App\Models\AuditEvent;
use App\Models\Deployment;
use App\Models\LocalGroup;
use App\Models\ManagedServer;
use App\Models\Setting;
use App\Models\StackMove;
use App\Models\StackRoute;
use App\Models\User;
use App\Models\VmProvision;
use App\Services\CentralDatabase;
use App\Services\ComposeImageRelease;
use App\Services\CoolifyClient;
use App\Services\CoolifyIntegration;
use App\Services\DirectStack;
use App\Services\GitHubRepository;
use App\Services\GitLab;
use App\Services\Identity;
use App\Services\LocalProfileHost;
use App\Services\StackCatalog;
use App\Services\StackImageUpdates;
use App\Services\StackKumaMonitoring;
use App\Services\StackReservations;
use App\Services\StackResources;
use App\Services\StackRouting;
use App\Services\StackSafety;
use App\Services\StackVolumes;
use Carbon\CarbonImmutable;
use Illuminate\Cache\RateLimiter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\Process\Process;
use Symfony\Component\Yaml\Yaml;

class CoolifyController extends Controller
{
    private function admin(Request $request): void
    {
        abort_unless($request->user()->isSuperUser(), 403);
    }

    public function settings(Request $request, CoolifyClient $client): JsonResponse
    {
        $this->admin($request);
        $data = $client->settings();

        return response()->json(['enabled' => $data['enabled'], 'configured' => (bool) $data['token'], 'version' => '4.7.5', 'profiles' => $data['profiles'] ?? []]);
    }

    public function saveSettings(Request $request): JsonResponse
    {
        $this->admin($request);
        $data = $request->validate(['enabled' => 'required|boolean', 'profiles' => 'sometimes|array|max:20',
            'profiles.*' => 'array:id,name,project,branch,buildPack,path', 'profiles.*.id' => ['required', 'distinct', 'regex:/^[a-z][a-z0-9-]{0,39}$/D'],
            'profiles.*.name' => 'required|string|max:80', 'profiles.*.project' => 'required|integer|min:1',
            'profiles.*.branch' => ['required', 'regex:/^[A-Za-z0-9][A-Za-z0-9_.\/-]{0,119}$/D'],
            'profiles.*.buildPack' => 'required|in:dockerfile,dockercompose', 'profiles.*.path' => ['required', 'regex:/^\/[A-Za-z0-9_.\/-]{1,199}$/D']]);
        foreach ($data['profiles'] ?? [] as $profile) {
            abort_if(in_array('..', explode('/', $profile['path']), true), 422, 'Relatieve bovenliggende paden zijn niet toegestaan.');
        }
        DB::transaction(function () use ($data): void {
            $current = Setting::query()->lockForUpdate()->find(1)?->value ?? Setting::current();
            $coolify = $current['coolify'] ?? [];
            abort_if($data['enabled'] && empty($coolify['token']), 422, 'Installeer eerst de lokale Coolify-service.');
            Setting::saveCurrent([...$current, 'coolify' => [...$coolify, ...$data]]);
        });
        AuditEvent::record($request->user()->subject, 'coolify.settings.updated');

        return response()->json(['ok' => true]);
    }

    public function test(Request $request, CoolifyClient $client): JsonResponse
    {
        $this->admin($request);
        $version = $client->request('GET', '/version');

        return response()->json(['ok' => true, 'version' => is_string($version) ? substr($version, 0, 80) : 'bereikbaar']);
    }

    public function server(Request $request, string $id): JsonResponse
    {
        $server = ManagedServer::findOrFail($id);
        abort_unless($server->visibleTo($request->user()), 404);
        $data = $server->coolify ?? [];

        return response()->json(['state' => $data['state'] ?? 'unlinked', 'environment' => $data['environment'] ?? 'test',
            'selfService' => (bool) ($data['selfService'] ?? false),
            'canSetSelfService' => $request->user()->isSuperUser() && ! $server->isHub() && ! $server->retiring_at && ($data['state'] ?? '') === 'ready',
            'error' => $data['error'] ?? null, 'canLink' => ! $server->isHub() && ! $server->database_host && $request->user()->isSuperUser(),
            'canUnlink' => ! $server->isHub() && $request->user()->isSuperUser() && in_array($data['state'] ?? '', ['ready', 'unlinking'], true)]);
    }

    public function selfService(Request $request, string $id): JsonResponse
    {
        $this->admin($request);
        $data = $request->validate(['enabled' => 'required|boolean']);
        DB::transaction(function () use ($id, $data): void {
            $server = ManagedServer::query()->lockForUpdate()->findOrFail($id);
            abort_unless(! $server->isHub() && ! $server->retiring_at && ($server->coolify['state'] ?? '') === 'ready', 409);
            $server->update(['coolify' => [...$server->coolify, 'selfService' => (bool) $data['enabled']]]);
        });
        AuditEvent::record($request->user()->subject, 'coolify.self_service.updated', $id);

        return response()->json(['ok' => true]);
    }

    public function connect(Request $request, string $id, CoolifyClient $client): JsonResponse
    {
        $this->admin($request);
        $data = $request->validate(['confirm' => 'required|accepted', 'environment' => 'required|in:test,acceptatie,productie']);
        $server = ManagedServer::findOrFail($id);
        abort_if($server->database_host, 422, 'Een databasehost wordt niet aan Coolify gekoppeld.');
        abort_unless($this->supportsCoolifyConnection($server)
            && $server->supportsVmManagement(), 422, 'Alleen een succesvol beheerde Olympra-VM met Ansible kan worden gekoppeld.');
        abort_unless($client->settings()['enabled'], 422, 'Schakel Coolify eerst in.');

        return Cache::lock('coolify-connect:'.$id, 10)->block(2, function () use ($server, $data, $client, $request): JsonResponse {
            $server->refresh();
            abort_if($server->retiring_at, 409, 'Deze VM wordt verwijderd.');
            $existing = $server->coolify ?? [];
            if (! empty($existing['origin'])) {
                $client->assertOrigin($existing);
            }
            abort_if(in_array($existing['state'] ?? '', ['queued', 'running', 'ready', 'unlinking'], true), 409, 'Deze VM is al gekoppeld of een wijziging loopt nog.');
            $stage = $existing['stage'] ?? '';
            abort_if(str_starts_with($stage, 'creating_') && $stage !== 'creating_key', 409, 'Een eerdere externe aanmaak is niet bevestigd. Controleer de resources eerst; geen automatische herhaling.');
            $server->update(['coolify' => [...$existing, 'origin' => $client->origin(), 'environment' => $data['environment'], 'state' => 'queued']]);
            ConnectCoolifyServer::dispatch($server->id, $request->user()->id)->onQueue('provisioning');
            AuditEvent::record($request->user()->subject, 'coolify.server.connect.queued', $server->id);

            return response()->json(['state' => 'queued'], 202);
        });
    }

    public function disconnect(Request $request, string $id, CoolifyIntegration $integration): JsonResponse
    {
        $this->admin($request);
        $request->validate(['confirm' => 'required|accepted']);

        Cache::lock('server:'.$id, 360)->block(2, function () use ($id, $request, $integration): void {
            $server = Cache::lock('stack-reservation', 10)->block(2, function () use ($id): ManagedServer {
                $server = ManagedServer::findOrFail($id);
                $data = $server->coolify ?? [];
                abort_unless(! $server->isHub() && ! $server->retiring_at && in_array($data['state'] ?? '', ['ready', 'unlinking'], true), 409, 'Deze server heeft geen ontkoppelbare Coolify-koppeling.');
                abort_if(Application::where('server_id', $id)->exists() || StackMove::where(fn ($query) => $query->where('source_id', $id)->orWhere('target_id', $id))
                    ->whereNotIn('state', ['planned', 'completed', 'cancelled'])->exists(), 409, 'Ruim gekoppelde stacks en openstaande verhuizingen eerst op.');
                $server->update(['coolify' => [...$data, 'state' => 'unlinking']]);

                return $server;
            });
            $integration->unlink($server);
            AuditEvent::record($request->user()->subject, 'coolify.server.disconnected', $id);
        });

        return response()->json(['state' => 'unlinked']);
    }

    public function index(Request $request): JsonResponse
    {
        $stacks = Application::where('engine', 'coolify')->get()->filter(fn ($app) => $app->visibleTo($request->user()));
        $releases = Deployment::query()->whereIn('application_id', $stacks->modelKeys())
            ->where('action', 'deploy')->where('state', 'succeeded')
            ->whereExists(fn ($query) => $query->selectRaw('1')->from('applications')
                ->whereColumn('applications.id', 'deployments.application_id')
                ->whereColumn('applications.server_id', 'deployments.server_id'))
            ->whereNotExists(fn ($query) => $query->selectRaw('1')->from('deployments as newer')
                ->whereColumn('newer.application_id', 'deployments.application_id')
                ->whereColumn('newer.server_id', 'deployments.server_id')
                ->where('newer.action', 'deploy')->where('newer.state', 'succeeded')
                ->where(fn ($dates) => $dates->whereColumn('newer.created_at', '>', 'deployments.created_at')
                    ->orWhere(fn ($ties) => $ties->whereColumn('newer.created_at', 'deployments.created_at')
                        ->whereColumn('newer.id', '>', 'deployments.id'))))
            ->get()->keyBy('application_id');

        return response()->json($stacks->map(fn ($app) => [...$this->shape($app, $request->user()),
            'canCheckRepositoryUpdate' => ! $app->isDirectStack() && $app->provider_uuid !== null
                && $releases->get($app->id)?->sha !== null,
            'declaredImages' => $releases->get($app->id)?->result['declaredImages'] ?? [],
            'observedImages' => $releases->get($app->id)?->result['observedImages'] ?? null])->values());
    }

    public function options(Request $request, CoolifyClient $client): JsonResponse
    {
        $routing = app(StackRouting::class);
        $showFirewall = $request->user()->isSuperUser();
        $routingByEnvironment = [];
        foreach (['test', 'acceptatie', 'productie'] as $environment) {
            $settings = $routing->settings($routing->edgeFor($environment));
            $routingByEnvironment[$environment] = array_intersect_key($settings, array_flip(['enabled', 'baseDomain', 'allowExternal', 'externalOnly']));
            if ($environment === 'test' && ! empty($settings['publishOnProductionMove'])) {
                $routingByEnvironment[$environment]['allowExternal'] = false;
                $routingByEnvironment[$environment]['internalTest'] = true;
            }
            if ($showFirewall && $settings['enabled']) {
                $routingByEnvironment[$environment]['traefikHost'] = $settings['host'];
            }
        }

        $settings = $client->settings();
        $servers = ManagedServer::all();
        $deploymentServers = $servers->filter(fn ($server) => $server->acceptsStacksFrom($request->user()))
            ->map(fn ($server) => ['id' => $server->id, 'name' => $server->name, 'environment' => $server->coolify['environment'], 'internalTest' => $routing->internalTest($server),
                ...($showFirewall ? ['host' => $server->host] : [])])->values();
        $setup = null;
        if ($request->user()->isSuperUser() && $deploymentServers->isEmpty()) {
            $provisionedIds = VmProvision::where('state', 'succeeded')->whereNotNull('server_id')->distinct()->pluck('server_id')->flip();
            $setup = [
                'coolifyEnabled' => (bool) $settings['enabled'],
                'servers' => $servers
                    ->filter(fn (ManagedServer $server) => ! $server->retiring_at && ($server->isPreparedImport() || $provisionedIds->has($server->id)) && $this->supportsCoolifyConnection($server))
                    ->map(fn (ManagedServer $server) => ['id' => $server->id, 'name' => $server->name, 'state' => $server->coolify['state'] ?? 'unlinked'])
                    ->values(),
            ];
        }

        return response()->json(['routing' => $routingByEnvironment['test'], 'routingByEnvironment' => $routingByEnvironment, 'groups' => $request->user()->isSuperUser() ? LocalGroup::orderBy('name')->pluck('name') : [], 'profiles' => $settings['profiles'] ?? [], 'servers' => $deploymentServers, 'deploymentSetup' => $setup,
            'owners' => $request->user()->isSuperUser() ? User::where('is_active', true)->get()->map(fn ($user) => ['id' => $user->id, 'name' => $user->name, 'superUser' => $user->isSuperUser()])->values() : [['id' => $request->user()->id, 'name' => $request->user()->name]]]);
    }

    private function supportsCoolifyConnection(ManagedServer $server): bool
    {
        return ! $server->isHub() && ! $server->database_host
            && $server->ansible_ready && filter_var($server->host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false && $server->port === 22;
    }

    public function projects(Request $request): JsonResponse
    {
        $data = $request->validate(['ownerId' => 'required|integer|min:1']);
        abort_unless((int) $data['ownerId'] === $request->user()->id || $request->user()->isSuperUser(), 403);
        $owner = User::findOrFail($data['ownerId']);
        abort_unless($owner->is_active, 403);

        return response()->json(GitLab::forUser($owner)->projects((string) $request->query('search', '')));
    }

    private function stack(Request $request, string $id, bool $write = false, bool $deleting = false): Application
    {
        $app = Application::where('engine', 'coolify')->findOrFail($id);
        abort_unless($write ? $app->manageableBy($request->user()) : $app->visibleTo($request->user()), 404);
        abort_if($write && ! $deleting && ! empty($app->provider_data['deleting']), 409, 'Rond de verwijdering van deze stack af.');
        abort_if($write && StackMove::where('application_id', $id)->whereNotIn('state', ['planned', 'completed', 'cancelled'])->exists(), 409, 'Er loopt een niet-afgeronde stackverhuizing.');

        return $app;
    }

    private function shape(Application $app, User $user): array
    {
        $server = ManagedServer::findOrFail($app->server_id);
        $config = $app->provider_data ?? [];
        $move = $user->isSuperUser() ? StackMove::where('application_id', $app->id)->latest()->first() : null;
        $routing = app(StackRouting::class);
        $route = $routing->shape($app);
        if ($route && $user->isSuperUser()) {
            $route['firewall'] = ['source' => $routing->settings($routing->edgeFor($routing->environmentFor($app)))['host'],
                'destination' => $server->host, 'port' => $app->port];
        }

        return ['id' => $app->id, 'name' => $app->stackName(), 'slug' => $app->slug, 'serverId' => $server->id, 'serverName' => $server->name, 'canOpenServer' => $server->visibleTo($user), 'internalTest' => $routing->internalTest($server), 'environment' => $server->coolify['environment'] ?? 'test',
            'source' => $config['source'] ?? 'gitlab', 'ports' => $config['ports'] ?? [], 'images' => $config['images'] ?? [],
            'repositoryProvider' => $config['repositoryProvider'] ?? 'gitlab', 'repository' => $config['repository'] ?? null,
            'project' => $app->project, 'branch' => $config['branch'] ?? 'main', 'buildPack' => $config['buildPack'] ?? 'dockerfile',
            'path' => $config['path'] ?? '/Dockerfile', 'profile' => $config['profile'] ?? null, 'owner' => User::find($app->user_id)?->name ?? 'Verwijderde eigenaar',
            'stage' => $config['stage'] ?? 'new', 'canManage' => ! $server->isHub() && $app->manageableBy($user), 'canAssign' => $user->isSuperUser(),
            'maintenance' => ! empty($config['migration']), 'move' => $move ? ['id' => $move->id, 'state' => $move->state] : null,
            'status' => $config['status'] ?? ($app->provider_uuid ? 'unknown' : 'not-deployed'), 'statusObservedAt' => $config['statusObservedAt'] ?? null,
            'catalog' => $config['catalog'] ?? null, 'databaseMode' => $config['databaseMode'] ?? 'none', 'resources' => $config['resources'] ?? null,
            'database' => app(StackCatalog::class)->connection($app),
            'routing' => $route, 'autoDeploy' => $app->auto_deploy, 'autoBranch' => $app->auto_branch,
            'canRouteDirect' => $app->isDirectStack() && app(StackRouting::class)->supportsDirectStack($app),
            'canPromoteImage' => $user->isSuperUser() && $app->isDirectStack()
                && ($server->coolify['environment'] ?? '') === 'test' && (! empty($config['repositoryRevision']) || ! empty($config['serviceRevisions'])),
            'canBuildImage' => $user->isSuperUser() && $app->isDirectStack() && $app->provider_uuid
                && ($server->coolify['environment'] ?? '') === 'test',
            'imageRepositories' => $user->isSuperUser() ? array_map(fn (array $repository) => array_intersect_key($repository,
                array_flip(['url', 'branch', 'context'])), $config['imageRepositories'] ?? []) : [],
            'productionRelease' => ! $app->isDirectStack() && ($server->coolify['environment'] ?? '') === 'test'
                && ($config['databaseMode'] ?? '') === 'central' && ! empty($config['catalog']),
            'promotedProduction' => isset($config['promotionSource']),
            'deleting' => ! empty($config['deleting']),
            'url' => app(StackRouting::class)->shape($app)['url'] ?? (($config['buildPack'] ?? '') === 'dockerfile' ? 'http://'.$server->host.':'.$app->port : null)];
    }

    public function show(Request $request, string $id, CoolifyIntegration $integration): JsonResponse
    {
        $app = $this->stack($request, $id);
        $state = 'not-deployed';
        $error = null;
        if ($app->provider_uuid) {
            try {
                $state = $integration->remote($app)['status'] ?? 'unknown';
            } catch (\Throwable) {
                $state = 'unknown';
                $error = 'Status niet bereikbaar of provideridentiteit gewijzigd.';
            }
        }
        $jobs = Deployment::where('application_id', $app->id)->latest()->limit(15)->get()->map(fn ($job) => ['id' => $job->id, 'state' => $job->state,
            'sha' => $job->sha, 'action' => $job->action, 'created' => $job->created_at->toIso8601String(), 'error' => $job->result['error'] ?? null, 'message' => $job->result['message'] ?? null, 'routingError' => $job->result['routingError'] ?? null,
            'observedAt' => $job->result['observedAt'] ?? null]);

        $release = $this->latestRelease($app);

        if ($release && ! empty($app->provider_data['localProfile'])) {
            try {
                $release->sha = app(LocalProfileHost::class)->inspect($app, $release->sha)['commit'];
                $release->result = [];
            } catch (\Throwable) {
                $release->sha = null;
                $release->result = [];
                $error = 'Lokale versie niet bevestigd.';
            }
        }

        return response()->json([...$this->shape($app, $request->user()), 'status' => $state, 'error' => $error, 'jobs' => $jobs,
            'containerPrefix' => $app->provider_data['containerPrefix'] ?? null,
            'monitoring' => app(StackKumaMonitoring::class)->status($app),
            'monitorPath' => $app->monitor_path ?? '/',
            'release' => $release ? ['commit' => $release->sha, 'declaredImages' => $release->result['declaredImages'] ?? [],
                'observedImages' => $release->result['observedImages'] ?? null, 'observedAt' => $release->result['observedAt'] ?? null] : null,
            'ownerId' => $request->user()->isSuperUser() ? $app->user_id : null,
            'access' => $request->user()->isSuperUser() ? ($app->provider_data['access'] ?? []) : null,
            'groupAccess' => $request->user()->isSuperUser() ? ($app->provider_data['groupAccess'] ?? []) : null]);
    }

    private function latestRelease(Application $app): ?Deployment
    {
        return Deployment::where('application_id', $app->id)->where('server_id', $app->server_id)
            ->where('action', 'deploy')->where('state', 'succeeded')->latest()->orderByDesc('id')->first();
    }

    public function releaseToProduction(Request $request, string $id, CoolifyClient $client): JsonResponse
    {
        $this->admin($request);
        $input = $request->validate(['targetId' => 'required|uuid', 'confirm' => 'required|accepted',
            'commit' => ['required', 'regex:/^[a-f0-9]{40}$/D'],
            'domain' => 'nullable|string|max:253', 'exposure' => 'sometimes|in:internal,external', 'publish' => 'sometimes|boolean']);
        $exposure = $input['exposure'] ?? 'internal';
        abort_if($exposure === 'external' && (empty($input['domain']) || empty($input['publish'])), 422,
            'Geef een productiedomein op en bevestig de externe publicatie.');
        $routing = app(StackRouting::class);
        $source = $this->stack($request, $id, true);
        $this->assertActiveStack($source);
        $origin = ManagedServer::findOrFail($source->server_id);
        $target = ManagedServer::findOrFail($input['targetId']);
        foreach ([$origin, $target] as $server) {
            abort_unless(! $server->retiring_at && $server->acceptsStacksFrom($request->user()) && ($server->coolify['state'] ?? '') === 'ready',
                422, 'Gebruik beschikbare deploymenthosts die aan Coolify zijn gekoppeld.');
            $client->assertOrigin($server->coolify);
        }
        abort_unless(($origin->coolify['environment'] ?? '') === 'test' && ($target->coolify['environment'] ?? '') === 'productie', 422,
            'Kies een Test-stack en een Productie-VM.');
        if (! empty($input['domain'])) {
            $input['domain'] = $routing->domain($input['domain'], $exposure, 'productie');
        }
        $config = $source->provider_data;
        $catalog = app(StackCatalog::class);
        $profile = $catalog->profile($config['catalog'] ?? null);
        abort_unless(! $source->isDirectStack() && ($config['databaseMode'] ?? '') === 'central' && ($profile['database'] ?? '') === 'pgsql',
            422, 'Productie-uitrol vereist een PostgreSQL-catalogusstack met een centrale database.');
        abort_unless(User::find($source->user_id)?->is_active, 422, 'De stackeigenaar is inactief.');
        $client->assertOrigin($config);
        $database = app(CentralDatabase::class);
        $settings = $database->active();
        abort_unless($settings['engine'] === 'pgsql' && ($config['centralDatabase']['state'] ?? '') === 'ready'
            && ($config['centralDatabase']['fingerprint'] ?? '') === $database->fingerprint($settings),
            422, 'Test moet een eigen database op de huidige centrale PostgreSQL-server hebben.');
        [$production, $job] = Cache::lock('stack-reservation', 10)->block(2, fn () => DB::transaction(function () use ($source, $target, $client, $config, $input, $request, $catalog, $routing, $exposure): array {
            $source = Application::query()->lockForUpdate()->findOrFail($source->id);
            $target = ManagedServer::query()->lockForUpdate()->findOrFail($target->id);
            abort_unless($source->provider_data === $config, 409, 'De Test-stack is tijdens de controle gewijzigd.');
            abort_unless(! $target->retiring_at && ($target->coolify['state'] ?? '') === 'ready'
                && ($target->coolify['environment'] ?? '') === 'productie', 409, 'De productiehost is gewijzigd.');
            $client->assertOrigin($target->coolify);
            abort_if(Deployment::where('application_id', $source->id)->whereIn('state', ['queued', 'running', 'submitted'])->exists(),
                409, 'Wacht tot de Test-uitrol is afgerond en controleer de applicatie opnieuw.');
            $release = $this->latestRelease($source);
            abort_unless($release?->sha === $input['commit'] && ($source->provider_data['verifiedSha'] ?? '') === $release->sha
                && empty($source->provider_data['migration']), 409, 'De bevestigde Test-commit is gewijzigd.');

            $production = Application::where('server_id', $target->id)->where('slug', $source->slug)->lockForUpdate()->first();
            if ($production) {
                $productionConfig = $production->provider_data;
                abort_unless(($productionConfig['promotionSource'] ?? '') === $source->id
                    && empty($productionConfig['migration']) && $production->user_id === $source->user_id
                    && $production->project === $source->project
                    && ($productionConfig['centralDatabase']['fingerprint'] ?? '') === ($config['centralDatabase']['fingerprint'] ?? ''),
                    409, 'Deze productiestack hoort niet bij de huidige Test-stack en PostgreSQL-koppeling.');
                $client->assertOrigin($productionConfig);
                abort_if($this->latestRelease($production)?->sha === $release->sha, 409, 'Deze commit draait al op Productie.');
            } else {
                $resourceBudget = app(StackResources::class)->validate($config['resources']);
                $production = Application::create(['server_id' => $target->id, 'user_id' => $source->user_id,
                    'slug' => $source->slug, 'project' => $source->project, 'engine' => 'coolify',
                    'port' => app(StackReservations::class)->nextPort($target), 'container_port' => $source->container_port,
                    'provider_data' => [
                        ...array_intersect_key($config, array_flip(['repositoryProvider', 'repository', 'repositoryToken', 'branch', 'buildPack', 'path', 'catalog'])),
                        'origin' => $client->origin(), 'stage' => 'new', 'access' => [], 'promotionSource' => $source->id,
                        'databaseMode' => 'central', 'resources' => $resourceBudget,
                        ...$catalog->credentials($config['catalog'], 'central', $source->slug),
                    ]]);
            }
            abort_if(Deployment::where('application_id', $production->id)->whereIn('state', ['queued', 'running', 'submitted'])->exists(),
                409, 'Er loopt al een productiedeployment.');
            if (! empty($input['domain'])) {
                $routing->reserve($production, $input['domain'], $exposure);
            }
            $job = Deployment::create(['server_id' => $target->id, 'application_id' => $production->id, 'user_id' => $request->user()->id,
                'action' => 'deploy', 'sha' => $release->sha, 'state' => 'queued']);

            return [$production, $job];
        }));
        RunDeployment::dispatch($job->id);
        AuditEvent::record($request->user()->subject, 'stack.production.queued', $production->id);

        return response()->json(['id' => $production->id, 'state' => 'queued'], 202);
    }

    public function imageRelease(Request $request, string $id, ComposeImageRelease $releases): JsonResponse
    {
        abort_unless($request->user()->isSuperUser(), 403);
        $input = $request->validate(['service' => ['required', 'regex:/^[a-zA-Z0-9_-]{1,63}$/D']]);
        $source = $this->stack($request, $id, true);
        $release = $releases->source($source, $request->user(), $input['service']);
        $targets = [];
        foreach (Application::where('engine', 'coolify')->where('slug', $source->slug)->where('id', '!=', $source->id)->get() as $target) {
            try {
                $server = $releases->target($source, $target, $request->user(), $input['service']);
                $targets[] = ['id' => $target->id, 'name' => $server->name];
            } catch (HttpExceptionInterface) {
                continue;
            }
        }

        return response()->json([...$release, 'targets' => $targets]);
    }

    public function promoteImage(Request $request, string $id, ComposeImageRelease $releases): JsonResponse
    {
        abort_unless($request->user()->isSuperUser(), 403);
        $input = $request->validate(['target' => 'required|uuid', 'confirm' => 'required|accepted',
            'service' => ['required', 'regex:/^[a-zA-Z0-9_-]{1,63}$/D'],
            'revision' => ['required', 'regex:/^[a-f0-9]{40}$/D'], 'imageId' => ['required', 'regex:/^sha256:[a-f0-9]{64}$/D']]);
        $source = $this->stack($request, $id, true);
        $target = $this->stack($request, $input['target'], true);
        $server = $releases->target($source, $target, $request->user(), $input['service']);
        $release = $releases->source($source, $request->user(), $input['service']);
        abort_unless($release['revision'] === $input['revision'] && $release['imageId'] === $input['imageId'], 409, 'Het draaiende Test-image is gewijzigd.');
        $job = Cache::lock('stack-reservation', 10)->block(2, function () use ($source, $target, $server, $request, $input): Deployment {
            abort_if(Deployment::whereIn('application_id', [$source->id, $target->id])->whereIn('state', ['queued', 'running', 'submitted'])->exists(),
                409, 'Wacht tot de lopende stacktaken klaar zijn.');

            return Deployment::create(['server_id' => $server->id, 'application_id' => $target->id, 'user_id' => $request->user()->id,
                'action' => 'promote-image', 'sha' => $input['revision'], 'state' => 'queued',
                'result' => [...array_intersect_key($input, array_flip(['service', 'revision', 'imageId'])), 'source' => $source->id,
                    'targetComposeHash' => hash('sha256', $target->fresh()->provider_data['compose'])]]);
        });
        RunDeployment::dispatch($job->id);
        AuditEvent::record($request->user()->subject, 'stack.image.promotion.queued', $target->id);

        return response()->json(['id' => $target->id, 'state' => 'queued'], 202);
    }

    public function gitImageRelease(Request $request, string $id, ComposeImageRelease $releases): JsonResponse
    {
        abort_unless($request->user()->isSuperUser(), 403);
        $input = $request->validate([
            'repositoryUrl' => 'required|url:https|max:500', 'repositoryToken' => ['nullable', 'max:512', 'regex:/^[A-Za-z0-9_]+$/D'],
            'branch' => ['required', 'regex:/^[A-Za-z0-9][A-Za-z0-9_.\/-]{0,119}$/D'],
            'service' => ['required', 'regex:/^[a-zA-Z0-9_-]{1,63}$/D'],
            'context' => ['required', 'max:150', 'regex:~^(?:\./)?[A-Za-z0-9_.-]+(?:/[A-Za-z0-9_.-]+)*$~D'],
            'expectedCommit' => ['nullable', 'regex:/^[a-f0-9]{40}$/D'],
        ]);
        $app = $this->stack($request, $id, true);
        $prepared = $releases->gitPreview($app, $request->user(), $input);
        if (empty($input['expectedCommit'])) {
            return response()->json($prepared['preview']);
        }
        abort_unless($input['expectedCommit'] === $prepared['preview']['revision'], 409, 'De branch is gewijzigd. Controleer de nieuwe commit.');
        $job = Cache::lock('stack-reservation', 10)->block(2, function () use ($app, $request, $input, $prepared): Deployment {
            abort_if(Deployment::where('application_id', $app->id)->whereIn('state', ['queued', 'running', 'submitted'])->exists(),
                409, 'Wacht tot de lopende stacktaken klaar zijn.');
            $current = $app->fresh()->provider_data;
            $current['imageRepositories'][$input['service']] = $prepared['repository'];
            $app->update(['provider_data' => $current]);

            return Deployment::create(['server_id' => $app->server_id, 'application_id' => $app->id, 'user_id' => $request->user()->id,
                'action' => 'git-test-image', 'sha' => $input['expectedCommit'], 'state' => 'queued',
                'result' => ['service' => $input['service'], 'revision' => $input['expectedCommit'], 'targetComposeHash' => hash('sha256', $current['compose'])]]);
        });
        RunDeployment::dispatch($job->id);
        AuditEvent::record($request->user()->subject, 'stack.image.test.queued', $app->id);

        return response()->json(['id' => $app->id, 'state' => 'queued'], 202);
    }

    private function repositoryStackStatus(Application $app): string
    {
        abort_if($app->isDirectStack(), 422, 'Deze bewerking is beschikbaar voor repositorystacks.');
        $remote = app(CoolifyIntegration::class)->remote($app);
        $status = $remote['status'] ?? null;

        $status = is_string($status) ? explode(':', $status, 2)[0] : 'unknown';

        return in_array($status, ['running', 'exited', 'stopped', 'starting', 'restarting'], true) ? $status : 'unknown';
    }

    private function assertActiveStack(Application $app): void
    {
        abort_unless(str_starts_with($this->repositoryStackStatus($app), 'running'), 409, 'Coolify bevestigt geen actieve stack.');
    }

    public function imageUpdates(Request $request, string $id, StackImageUpdates $updates, StackVolumes $volumes): JsonResponse
    {
        $app = $this->stack($request, $id, true);
        $server = ManagedServer::findOrFail($app->server_id);
        abort_if($server->isHub(), 404);
        $release = $app->isDirectStack() ? null : $this->latestRelease($app);
        $declared = $app->isDirectStack() ? ($app->provider_data['images'] ?? []) : ($release?->result['declaredImages'] ?? []);
        if ($release?->sha && ($app->provider_data['buildPack'] ?? '') === 'dockercompose'
            && collect($declared)->contains(fn (array $image): bool => is_string($image['reference'] ?? null) && ! array_key_exists('built', $image))) {
            try {
                $built = Cache::remember('stack-built-services:'.$release->id, now()->addHour(), function () use ($app, $release): array {
                    $path = ltrim($app->provider_data['path'], '/');
                    $compose = Yaml::parse(GitLab::forApplication($app)->file($app->project, $path, $release->sha));

                    return array_keys(array_filter($compose['services'] ?? [], fn ($service): bool => isset($service['build'])));
                });
                foreach ($declared as &$image) {
                    $image['built'] ??= in_array($image['service'], $built, true);
                }
                unset($image);
            } catch (\Exception) {
                // Older deployments can still be checked using their recorded image references.
            }
        }
        $images = array_values(array_filter($declared, fn (array $image): bool => is_string($image['reference'] ?? null)
            && is_string($image['service'] ?? null)));
        $running = $app->provider_uuid && $images ? ($volumes->observedImages($server, $app->provider_uuid) ?? []) : [];

        return response()->json(['images' => $updates->check($images, $running)]);
    }

    public function deployImageUpdate(Request $request, string $id, StackImageUpdates $updates, ComposeImageRelease $releases, StackVolumes $volumes): JsonResponse
    {
        $actor = $request->user();
        abort_unless($actor->isSuperUser(), 403);
        $input = $request->validate([
            'service' => ['required', 'regex:/^[a-zA-Z0-9_-]{1,63}$/D'],
            'reference' => 'required|string|max:255',
            'candidate' => ['required', 'regex:/^[a-zA-Z0-9_][a-zA-Z0-9_.-]{0,127}$/D'],
            'confirm' => 'required|accepted',
        ]);
        $app = $this->stack($request, $id, true);
        $composeHash = $releases->registryTarget($app, $actor, $input['service'], $input['reference']);
        $running = $volumes->observedImages(ManagedServer::findOrFail($app->server_id), $app->provider_uuid) ?? [];
        $candidate = $updates->prepareUpdate($input['reference'], $input['candidate'], $input['service'], $running);
        $job = Cache::lock('stack-reservation', 10)->block(2, function () use ($app, $actor, $input, $composeHash, $candidate, $releases): Deployment {
            abort_unless($composeHash === $releases->registryTarget($app->fresh(), $actor, $input['service'], $input['reference']),
                409, 'De Compose-configuratie is ondertussen gewijzigd.');
            abort_if(Deployment::where('application_id', $app->id)->whereIn('state', ['queued', 'running', 'submitted'])->exists(),
                409, 'Wacht tot de lopende stacktaak klaar is.');

            return Deployment::create(['server_id' => $app->server_id, 'application_id' => $app->id, 'user_id' => $actor->id,
                'action' => 'registry-image', 'state' => 'queued',
                'result' => [...$candidate, 'service' => $input['service'], 'previousReference' => $input['reference'],
                    'tag' => $input['candidate'], 'targetComposeHash' => $composeHash]]);
        });
        RunDeployment::dispatch($job->id);
        AuditEvent::record($actor->subject, 'stack.image.registry.queued', $job->id);

        return response()->json(['id' => $job->id, 'state' => 'queued'], 202);
    }

    public function updateCandidate(Request $request, string $id): JsonResponse
    {
        $app = $this->stack($request, $id, true);
        $containerStatus = $this->repositoryStackStatus($app);
        abort_if(isset($app->provider_data['promotionSource']), 422, 'Controleer updates via de gekoppelde Test-stack.');
        $release = $this->latestRelease($app);
        abort_unless($release && $release->sha, 409, 'Er is geen bevestigde deployment om te vergelijken.');
        $owner = User::findOrFail($app->user_id);
        abort_unless($owner->is_active, 422, 'De stackeigenaar is inactief.');
        $config = $app->provider_data;
        $repository = GitLab::forApplication($app);
        $candidate = $repository->commit($app->project, $config['branch']);
        if (! empty($config['localProfile'])) {
            $local = app(LocalProfileHost::class)->inspect($app, $candidate);
            $available = $candidate !== $local['commit'];

            return response()->json(['deployed' => $local['commit'], 'candidate' => $candidate,
                'available' => $available, 'localProfile' => true, 'compose' => null,
                'validationError' => $available && ! $local['ready'] ? 'Bouw eerst de lokale images voor deze commit en controleer opnieuw.' : null,
                'containerStatus' => $containerStatus]);
        }
        $available = $candidate !== $release->sha;
        $changes = null;
        $validationError = null;
        if ($available) {
            $safety = app(StackSafety::class);
            try {
                $path = ltrim($config['path'], '/');
                $after = $repository->file($app->project, $path, $candidate);
                $safety->verify($app, $candidate, $repository, $after);
            } catch (HttpExceptionInterface $error) {
                if ($error->getStatusCode() !== 422) {
                    throw $error;
                }
                $validationError = $config['path'].' · '.$error->getMessage();
            }
            if ($config['buildPack'] === 'dockercompose' && isset($after)) {
                $before = $repository->file($app->project, $path, $release->sha);
                $changes = ['path' => $config['path'], 'changed' => $before !== $after];
            }
        }

        return response()->json(['deployed' => $release->sha, 'candidate' => $candidate, 'available' => $available,
            'compose' => $changes, 'validationError' => $validationError, 'containerStatus' => $containerStatus]);
    }

    public function create(Request $request, CoolifyClient $client): JsonResponse
    {
        if (in_array($request->input('source'), ['image', 'compose'], true)) {
            return $this->createDirect($request, $client);
        }

        return $this->createRepository($request, $client);
    }

    public function previewRepository(Request $request, CoolifyClient $client): JsonResponse
    {
        return $this->createRepository($request, $client, preview: true);
    }

    private function repositoryCandidate(array $data, int $port): Application
    {
        return new Application([
            'project' => $data['project'], 'port' => $port, 'container_port' => $data['containerPort'],
            'provider_data' => [
                'path' => $data['path'], 'buildPack' => $data['buildPack'], 'resources' => $data['resources'],
                'catalog' => $data['catalog'] ?? null, 'databaseMode' => $data['databaseMode'],
                'composeProfiles' => $data['composeProfiles'] ?? [],
            ],
        ]);
    }

    public function discoverRepository(Request $request, CoolifyClient $client): JsonResponse
    {
        return $this->createRepository($request, $client, preview: true, discover: true);
    }

    private function createRepository(Request $request, CoolifyClient $client, bool $preview = false, bool $discover = false): JsonResponse
    {
        if (is_string($request->input('name'))) {
            $request->merge(['name' => strtolower(trim($request->input('name')))]);
        }
        $data = $request->validate(['serverId' => 'required|uuid', 'project' => 'required_without_all:repositoryUrl,profile|nullable|integer|min:1',
            'repositoryUrl' => 'nullable|string|max:500', 'repositoryToken' => 'nullable|string|max:512',
            'previewCommit' => ['sometimes', 'required', 'regex:/^[a-f0-9]{40}$/D'],
            'composeProfiles' => 'sometimes|list|max:12',
            'agentosDashboard' => 'sometimes|boolean',
            'composeProfiles.*' => ['required', 'string', 'distinct', 'regex:/^[A-Za-z0-9][A-Za-z0-9_.-]{1,63}$/D'],
            'name' => [$preview ? 'nullable' : 'required', 'regex:/^[a-z][a-z0-9-]{0,39}$/D'], 'branch' => ['required', 'regex:/^[A-Za-z0-9][A-Za-z0-9_.\/-]{0,119}$/D'],
            'buildPack' => 'required|in:dockerfile,dockercompose', 'path' => ['required', 'regex:/^\/[A-Za-z0-9_.\/-]{1,199}$/D'],
            'port' => 'sometimes|integer|min:20000|max:40000', 'containerPort' => 'required|integer|min:1|max:65535',
            'profile' => 'nullable|string|max:40', 'ownerId' => 'nullable|integer|min:1',
            'exposure' => 'sometimes|in:internal,external', 'domain' => 'nullable|string|max:253', 'publish' => 'sometimes|boolean', 'catalog' => 'nullable|string|max:40', 'databaseMode' => 'sometimes|in:none,stack,central', 'resources' => 'sometimes|array:memoryMiB,cpus,pids']);
        $data['exposure'] = $data['exposure'] ?? 'internal';
        abort_if($data['exposure'] === 'external' && empty($data['domain']), 422, 'Externe publicatie vereist een domein.');
        if (! empty($data['domain'])) {
            abort_unless($data['exposure'] === 'internal' || ($data['publish'] ?? false), 422, 'Bevestig dat het domein via de tunnel wordt gepubliceerd.');
        }
        $server = ManagedServer::findOrFail($data['serverId']);
        abort_unless(($server->coolify['state'] ?? '') === 'ready', 422, 'Koppel de VM eerst aan Coolify.');
        abort_unless($server->acceptsStacksFrom($request->user()), 403);
        $client->assertOrigin($server->coolify);
        abort_if(! $preview && ! $discover && empty($data['domain']) && app(StackRouting::class)->internalTest($server), 422, 'Vul de interne HTTPS-naam voor Test in.');
        if (! empty($data['domain'])) {
            $data['domain'] = app(StackRouting::class)->domain($data['domain'], $data['exposure'], $server->coolify['environment'] ?? 'test');
        }
        $owner = ! empty($data['ownerId']) ? User::findOrFail($data['ownerId']) : $request->user();
        abort_unless($owner->is_active && ($owner->id === $request->user()->id || $request->user()->isSuperUser()), 403);
        if (! empty($data['profile'])) {
            $profile = collect($client->settings()['profiles'] ?? [])->firstWhere('id', $data['profile']);
            abort_unless($profile, 422, 'Dit standaardprofiel bestaat niet meer.');
            foreach (['project', 'branch', 'buildPack', 'path'] as $field) {
                $data[$field] = $profile[$field];
            }
        }
        $catalog = app(StackCatalog::class);
        $profile = $catalog->profile($data['catalog'] ?? null);
        $data['databaseMode'] = $data['databaseMode'] ?? ($profile && $profile['database'] ? 'stack' : 'none');
        abort_if(! $profile && $data['databaseMode'] !== 'none', 422, 'Kies een catalogusprofiel voor databasebeheer.');
        if ($profile) {
            abort_if(! empty($data['profile']), 422, 'Kies een catalogusprofiel of een eigen bronprofiel.');
            $catalog->compose($data['catalog'], $data['databaseMode']);
            $data['buildPack'] = 'dockercompose';
            abort_unless($data['path'] === '/docker-compose.yml', 422, 'Catalogusstacks gebruiken /docker-compose.yml in de repository-root.');
        }
        $data['resources'] = app(StackResources::class)->validate($data['resources'] ?? ['memoryMiB' => 1536, 'cpus' => 2, 'pids' => 384]);
        $catalog->allocations($data['catalog'] ?? null, $data['databaseMode'], $data['resources']);
        abort_if(in_array('..', explode('/', $data['path']), true), 422);
        $repositoryData = [];
        $url = $data['repositoryUrl'] ?? '';
        if (preg_match('~^https://github\.com/([a-z0-9][a-z0-9-]*/[a-z0-9_][a-z0-9_.-]*?)(?:\.git)?/?$~iD', $url, $match)) {
            abort_unless($owner->id === $request->user()->id && empty($data['profile']), 422,
                'Kies je eigen account en een eigen configuratie voor GitHub.');
            abort_unless(preg_match('/^[A-Za-z0-9_]+$/D', $data['repositoryToken'] ?? ''), 422, 'Vul een GitHub-token voor deze repository in.');
            $repositoryData = ['repositoryProvider' => 'github', 'repository' => $match[1], 'repositoryToken' => $data['repositoryToken']];
            $repository = new GitHubRepository($match[1], $data['repositoryToken']);
            $data['project'] = $repository->project()['id'];
        } else {
            abort_if(! empty($data['repositoryToken']), 422, 'Gebruik het GitHub-tokenveld alleen voor GitHub-repositories.');
            $repository = GitLab::forUser($owner);
            if ($url !== '') {
                abort_if(! empty($data['profile']), 422, 'Kies een repository-URL of een standaardprofiel.');
                $data['project'] = $repository->projectIdFromUrl($url);
            }
            $repository->project((int) $data['project']);
        }
        $sha = $repository->commit((int) $data['project'], $data['branch']);
        if ($discover) {
            $standardPaths = array_flip(['/compose.yaml', '/compose.yml', '/docker-compose.yaml', '/docker-compose.yml', '/Dockerfile']);
            $files = [];
            foreach ($repository->rootFiles((int) $data['project'], $sha) as $file) {
                if (is_string($file) && preg_match('/^(?:docker-)?compose(?:[._-][a-z0-9_-]+)*\.ya?ml$/iD', $file)) {
                    $files[] = ['path' => '/'.$file, 'buildPack' => 'dockercompose'];
                } elseif (is_string($file) && preg_match('/^Dockerfile(?:[._-][a-z0-9_.-]+)?$/iD', $file)) {
                    $files[] = ['path' => '/'.$file, 'buildPack' => 'dockerfile'];
                }
            }

            usort($files, fn ($left, $right) => ($standardPaths[$left['path']] ?? PHP_INT_MAX) <=> ($standardPaths[$right['path']] ?? PHP_INT_MAX)
                ?: strcmp($left['path'], $right['path']));
            $files = array_slice($files, 0, 12);
            $port = $data['port'] ?? app(StackReservations::class)->nextPort($server);
            $safety = app(StackSafety::class);
            foreach ($files as &$file) {
                $candidate = $this->repositoryCandidate([...$data, ...$file, 'composeProfiles' => []], $port);
                try {
                    $safety->verify($candidate, $sha, $repository);
                    $file['validationError'] = null;
                } catch (HttpExceptionInterface $error) {
                    if ($error->getStatusCode() !== 422) {
                        throw $error;
                    }
                    $file['validationError'] = $error->getMessage();
                }
            }
            unset($file);

            $standard = array_find($files, fn ($file) => isset($standardPaths[$file['path']]) && $file['validationError'] === null);

            return response()->json(['files' => $files, 'recommendedPath' => $standard['path'] ?? null]);
        }
        $dashboard = (bool) ($data['agentosDashboard'] ?? false);
        if ($preview || $dashboard) {
            $content = $repository->file((int) $data['project'], ltrim($data['path'], '/'), $sha);
            $safety = app(StackSafety::class);
            $summary = $safety->summarize($content, $data['buildPack'], $data['composeProfiles'] ?? []);
        }
        if ($dashboard) {
            $this->admin($request);
            abort_unless(($server->coolify['environment'] ?? '') === 'test' && ($summary['agentosDashboard'] ?? false)
                && empty($data['composeProfiles']) && empty($data['catalog']) && empty($data['profile']), 422,
                'De dashboarduitrol met eigen volumes is beschikbaar voor het oorspronkelijke AgentOS-bestand op Test, zonder optionele diensten.');
            abort_unless(! empty($data['domain']), 422, 'Vul de HTTPS-URL van het AgentOS-dashboard in.');
            $routeSettings = app(StackRouting::class)->active($data['exposure'] === 'external', 'test');
            abort_unless($data['exposure'] === 'external' || $routeSettings['internalScheme'] === 'https', 422, 'AgentOS vereist een HTTPS-route.');
            $data['buildPack'] = 'dockerfile';
            $data['path'] = '/App/Dockerfile';
            $data['containerPort'] = 8788;
            $candidate = $this->repositoryCandidate($data, $data['port'] ?? app(StackReservations::class)->nextPort($server));
            $safety->verify($candidate, $sha, $repository);
        }
        if ($preview) {
            $validationError = null;
            if ($data['buildPack'] === 'dockercompose') {
                try {
                    $candidate = $this->repositoryCandidate($data, $data['port'] ?? app(StackReservations::class)->nextPort($server));
                    $safety->verify($candidate, $sha, $repository, $content);
                } catch (HttpExceptionInterface $error) {
                    if ($error->getStatusCode() !== 422) {
                        throw $error;
                    }
                    $validationError = $error->getMessage();
                }
            }

            return response()->json(['commit' => $sha, 'path' => $data['path'], 'containerPort' => (int) $data['containerPort'],
                'resources' => $data['resources'], 'databaseMode' => $data['databaseMode'],
                'validationError' => $validationError, ...$summary]);
        }
        abort_if(isset($data['previewCommit']) && $data['previewCommit'] !== $sha, 409, 'De branch is gewijzigd. Lees het bestand opnieuw uit.');
        if (! empty($data['composeProfiles'])) {
            $content = $repository->file((int) $data['project'], ltrim($data['path'], '/'), $sha);
            app(StackSafety::class)->summarize($content, $data['buildPack'], $data['composeProfiles']);
        }
        $data['repositoryData'] = $repositoryData;
        $app = Cache::lock('stack-reservation', 10)->block(2, function () use ($server, $data, $owner, $client, $request): Application {
            abort_if($server->refresh()->retiring_at, 409, 'Deze VM wordt verwijderd.');
            abort_unless(($server->coolify['state'] ?? '') === 'ready', 409, 'De Coolify-koppeling is gewijzigd.');
            abort_unless($server->acceptsStacksFrom($request->user()), 403);
            $reservations = app(StackReservations::class);
            $data['port'] ??= $reservations->nextPort($server);
            $reservations->assertFree($server->id, (int) $data['port']);
            abort_if(Application::where('server_id', $server->id)->where(fn ($query) => $query->where('slug', $data['name'])->orWhere('port', $data['port']))->exists(), 409, 'Naam of hostpoort is al in gebruik.');

            return DB::transaction(function () use ($server, $data, $owner, $client): Application {
                $app = Application::create(['server_id' => $server->id, 'user_id' => $owner->id, 'slug' => $data['name'], 'project' => $data['project'],
                    'port' => $data['port'], 'container_port' => $data['containerPort'], 'engine' => 'coolify', 'provider_data' => [
                        ...$data['repositoryData'],
                        'origin' => $client->origin(), 'branch' => $data['branch'], 'buildPack' => $data['buildPack'], 'path' => $data['path'], 'profile' => $data['profile'] ?? null, 'stage' => 'new', 'access' => [],
                        'catalog' => $data['catalog'] ?? null, 'databaseMode' => $data['databaseMode'], 'resources' => $data['resources'],
                        'composeProfiles' => $data['composeProfiles'] ?? [], 'agentosDashboard' => (bool) ($data['agentosDashboard'] ?? false),
                        ...(! empty($data['catalog']) ? app(StackCatalog::class)->credentials($data['catalog'], $data['databaseMode'], $data['name']) : [])]]);
                if (! empty($data['domain'])) {
                    app(StackRouting::class)->reserve($app, $data['domain'], $data['exposure']);
                }

                return $app;
            });
        });
        AuditEvent::record($request->user()->subject, 'coolify.stack.created', $app->id);

        return response()->json(['id' => $app->id], 201);
    }

    private function directPlan(Request $request, CoolifyClient $client): array
    {
        abort_unless($request->user()->isSuperUser(), 403);
        if (is_string($request->input('name'))) {
            $request->merge(['name' => strtolower(trim($request->input('name')))]);
        }
        $data = $request->validate([
            'source' => 'required|in:image,compose', 'serverId' => 'required|uuid',
            'name' => ['required', 'regex:/^[a-z][a-z0-9-]{0,39}$/D'],
            'image' => 'required_if:source,image|string|max:255',
            'options' => 'nullable|string|max:16384', 'volumes' => 'nullable|string|max:4096',
            'compose' => 'required_if:source,compose|string|max:32768',
            'imageConfig' => 'sometimes|array:ports,mounts,variables',
            'imageConfig.ports' => 'sometimes|array|max:8',
            'imageConfig.ports.*' => 'required|array:host,container',
            'imageConfig.ports.*.host' => 'required|integer|min:1|max:65535|distinct',
            'imageConfig.ports.*.container' => 'required|integer|min:1|max:65535',
            'imageConfig.mounts' => 'sometimes|array|max:16',
            'imageConfig.mounts.*' => 'required|array:name,path,readOnly',
            'imageConfig.mounts.*.name' => ['required', 'regex:/^[A-Za-z0-9][A-Za-z0-9_.-]{0,62}$/D'],
            'imageConfig.mounts.*.path' => ['required', 'string', 'max:255', 'distinct', 'regex:~^/[A-Za-z0-9_./-]+$~D'],
            'imageConfig.mounts.*.readOnly' => 'required|boolean',
            'imageConfig.variables' => 'sometimes|array|max:40',
            'imageConfig.variables.*' => 'required|array:name,value',
            'imageConfig.variables.*.name' => ['required', 'distinct', 'regex:/^[A-Za-z_][A-Za-z0-9_]{0,99}$/D'],
            'imageConfig.variables.*.value' => 'present|nullable|string|max:2048',
            'composeSecrets' => 'sometimes|list|max:40',
            'composeSecrets.*' => 'required|array:key,value',
            'composeSecrets.*.key' => ['required', 'distinct', 'regex:/^[A-Za-z_][A-Za-z0-9_]{0,99}$/D'],
            'composeSecrets.*.value' => ['required', 'string', 'max:8192', 'regex:/^[^\x00-\x1F\x7F]+$/D'],
            'dockerDiscovery' => 'sometimes|boolean',
            'automaticPort' => 'sometimes|array:container,service|required_array_keys:container',
            'automaticPort.container' => 'required_with:automaticPort|integer|min:1|max:65535',
            'automaticPort.service' => ['nullable', 'regex:/^[A-Za-z0-9][A-Za-z0-9_.-]{0,62}$/D'],
            'domain' => 'nullable|string|max:253',
            'exposure' => 'required_with:domain|in:internal,external',
            'publish' => 'sometimes|boolean',
            'resources' => 'sometimes|array:memoryMiB,cpus,pids',
        ]);
        $server = ManagedServer::findOrFail($data['serverId']);
        abort_unless($server->acceptsStacksFrom($request->user()) && ! $server->retiring_at, 403);
        abort_unless(($server->coolify['state'] ?? '') === 'ready', 422, 'Koppel de VM eerst aan Coolify.');
        $client->assertOrigin($server->coolify);
        abort_if(Application::where('server_id', $server->id)->where('slug', $data['name'])->exists(), 409, 'De stacknaam is al in gebruik.');
        $reservations = app(StackReservations::class);
        if (isset($data['automaticPort'])) {
            $data['automaticPort']['host'] = $reservations->nextPort($server);
        }
        abort_if(empty($data['domain']) && app(StackRouting::class)->internalTest($server), 422, 'Vul de interne HTTPS-naam voor Test in.');
        $config = app(DirectStack::class)->prepare($data, $server->host);
        foreach (array_keys($config['ports']) as $port) {
            $reservations->assertFree($server->id, $port);
        }
        if (! empty($data['domain'])) {
            abort_unless(count(array_diff_key($config['ports'], [53 => true])) === 1 && array_key_first($config['ports']) >= 20000
                && array_key_first($config['ports']) <= 40000, 422, 'Kies voor domeinroutering één HTTP-hostpoort tussen 20000 en 40000.');
            abort_if($data['exposure'] === 'external' && empty($data['publish']), 422, 'Bevestig externe publicatie.');
            $data['domain'] = app(StackRouting::class)->domain($data['domain'], $data['exposure'], $server->coolify['environment']);
        }

        return [$data, $config, $server];
    }

    public function previewDirect(Request $request, CoolifyClient $client): JsonResponse
    {
        [$data, $config, $server] = $this->directPlan($request, $client);

        return response()->json(['name' => $data['name'], 'server' => $server->name,
            'domain' => $data['domain'] ?? null, 'exposure' => $data['exposure'] ?? null,
            'ports' => $config['ports'], 'images' => $config['images'], 'volumes' => $config['volumes'], 'resources' => $config['resources']]);
    }

    private function createDirect(Request $request, CoolifyClient $client): JsonResponse
    {
        [$app, $job] = Cache::lock('stack-reservation', 10)->block(2, function () use ($request, $client): array {
            [$data, $config, $server] = $this->directPlan($request, $client);
            $port = array_key_first($config['ports']);

            return DB::transaction(function () use ($data, $config, $server, $request, $client, $port): array {
                $app = Application::create([
                    'server_id' => $server->id, 'user_id' => $request->user()->id, 'slug' => $data['name'],
                    'port' => $port, 'container_port' => $port === null ? null : $config['ports'][$port], 'engine' => 'coolify',
                    'provider_data' => [...$config, 'source' => $data['source'], 'origin' => $client->origin(), 'stage' => 'new', 'access' => []],
                ]);
                if (! empty($data['domain'])) {
                    app(StackRouting::class)->reserve($app, $data['domain'], $data['exposure']);
                }
                $job = Deployment::create(['server_id' => $server->id, 'application_id' => $app->id,
                    'user_id' => $request->user()->id, 'action' => 'deploy', 'state' => 'queued']);

                return [$app, $job];
            });
        });
        RunDeployment::dispatch($job->id);
        AuditEvent::record($request->user()->subject, 'coolify.stack.created', $app->id);

        return response()->json(['id' => $app->id], 201);
    }

    public function destroy(Request $request, string $id, CoolifyClient $client, CoolifyIntegration $integration, StackRouting $routing, StackVolumes $volumes): JsonResponse
    {
        $this->admin($request);
        $request->validate(['confirm' => 'required|accepted']);
        $removed = Cache::lock('stack-reservation', 180)->block(2, function () use ($request, $id, $client, $integration, $routing, $volumes): bool {
            $app = $this->stack($request, $id, true, true);
            abort_if(Deployment::where('application_id', $id)->whereIn('state', ['queued', 'running', 'submitted'])->exists(), 409, 'Wacht tot de actieve deployment klaar is.');
            $config = $app->provider_data;
            $remote = $app->provider_uuid ? $integration->remote($app, ! empty($config['deleting'])) : null;
            abort_if(! $app->provider_uuid && ($config['stage'] ?? 'new') !== 'new', 409, 'Controleer eerst de onvoltooide inrichting in Coolify.');
            $app->update(['provider_data' => [...$config, 'deleting' => true], 'auto_deploy' => false]);
            $routing->withdraw($app);
            if ($remote !== null) {
                if (! empty($config['deleteRequestedAt']) && now()->diffInSeconds(CarbonImmutable::parse($config['deleteRequestedAt']), true) < 300) {
                    return false;
                }
                $resource = $app->isDirectStack() ? '/services/' : '/applications/';
                $client->request('DELETE', $resource.$client->id($app->provider_uuid)
                    .'?delete_volumes=false&delete_backups=false&delete_connected_networks=false&docker_cleanup=false', allowMissing: true);
                $app->update(['provider_data' => [...$app->provider_data, 'deleteRequestedAt' => now()->toIso8601String()]]);
                if ($integration->remote($app, true) !== null) {
                    return false;
                }
            }
            if ($app->provider_uuid) {
                $running = $volumes->observedImages(ManagedServer::findOrFail($app->server_id), $app->provider_uuid);
                abort_if($running === null, 409, 'Olympra kan de containers op de deploymenthost niet controleren. Probeer Verwijdering afronden zodra de host bereikbaar is.');
                if ($running !== []) {
                    return false;
                }
            }
            DB::transaction(function () use ($app, $request, $id): void {
                StackRoute::whereKey($id)->delete();
                $app->update(['slug' => 'retired-'.$id, 'port' => null, 'provider_uuid' => null, 'webhook_secret_hash' => null,
                    'provider_data' => ['retiredName' => $app->slug]]);
                $app->delete();
                AuditEvent::record($request->user()->subject, 'coolify.stack.deleted', $id);
            });

            return true;
        });

        return $removed
            ? response()->json(['state' => 'deleted'])
            : response()->json(['state' => 'pending'], 202);
    }

    public function action(Request $request, string $id): JsonResponse
    {
        $app = $this->stack($request, $id, true);
        abort_if(ManagedServer::findOrFail($app->server_id)->isHub(), 403, 'De Olympra-hub is geen deploymentdoel.');
        $data = $request->validate(['action' => 'required|in:deploy,start,stop,restart',
            'expectedCommit' => ['sometimes', 'required', 'regex:/^[a-f0-9]{40}$/D'], 'environment' => 'required_with:expectedCommit|in:test,acceptatie,productie']);
        abort_if($data['action'] === 'deploy' && isset($app->provider_data['promotionSource']), 422, 'Rol een bevestigde commit uit via de gekoppelde Test-stack.');
        abort_if($data['action'] === 'deploy' && ! User::find($app->user_id)?->is_active, 422, 'De eigenaar is verwijderd of inactief; er wordt geen nieuwe code gedeployd.');
        abort_if($app->isDirectStack() && isset($data['expectedCommit']), 403);
        $sha = $data['action'] === 'deploy' && ! $app->isDirectStack() ? GitLab::forApplication($app)->commit($app->project, $app->provider_data['branch']) : null;
        $local = null;
        if ($sha && ! empty($app->provider_data['localProfile'])) {
            abort_unless(isset($data['expectedCommit']), 409, 'Controleer eerst de lokale update.');
            $local = app(LocalProfileHost::class)->inspect($app, $sha);
            abort_unless($local['ready'], 409, 'Bouw eerst de lokale images.');
        }
        if ($sha && ! isset($data['expectedCommit'])) {
            $deployed = $this->latestRelease($app)?->sha;
            abort_if($deployed && $deployed !== $sha, 409, 'Er is een nieuwe repositorycommit. Controleer die onder Repository-update en kies Update uitvoeren.');
        }
        if (isset($data['expectedCommit'])) {
            $this->repositoryStackStatus($app);
            $server = ManagedServer::findOrFail($app->server_id);
            abort_unless(($server->coolify['environment'] ?? 'test') === $data['environment'] && $sha === $data['expectedCommit'], 409, 'De omgeving of repositorycommit is gewijzigd. Controleer opnieuw.');
            $release = $this->latestRelease($app);
            abort_unless($release?->sha && ($local['commit'] ?? $release->sha) !== $sha, 409, 'Geen eerdere deployment gevonden of deze commit is al gedeployd.');
        }
        $job = Cache::lock('stack-reservation', 20)->block(2, function () use ($request, $id, $app, $data, $sha, $local): Deployment {
            $current = $this->stack($request, $id, true);
            abort_unless($current->server_id === $app->server_id && $current->provider_uuid === $app->provider_uuid, 409, 'De stackkoppeling is gewijzigd.');
            abort_if(Deployment::where('application_id', $id)->whereIn('state', ['queued', 'running', 'submitted'])->exists(), 409, 'Er loopt al een stacktaak.');

            return Deployment::create(['server_id' => $current->server_id, 'application_id' => $id, 'user_id' => $request->user()->id,
                'action' => $data['action'] === 'deploy' ? 'deploy' : 'coolify:'.$data['action'], 'sha' => $sha, 'state' => 'queued',
                'result' => $local ? ['previous' => $local['commit'], 'providerId' => $app->provider_uuid] : []]);
        });
        RunDeployment::dispatch($job->id);
        AuditEvent::record($request->user()->subject, 'coolify.stack.'.$data['action'].'.queued', $app->id);

        return response()->json(['state' => 'queued'], 202);
    }

    public function access(Request $request, string $id): JsonResponse
    {
        $this->admin($request);
        $app = $this->stack($request, $id, true);
        $data = $request->validate(['access' => 'present|array|max:100', 'access.*' => 'array:userId,role',
            'access.*.userId' => 'required|integer|distinct|exists:users,id', 'access.*.role' => 'required|in:view,manage',
            'groups' => 'sometimes|array|max:100', 'groups.*' => 'array:name,role', 'groups.*.name' => 'required|string|distinct|exists:local_groups,name', 'groups.*.role' => 'required|in:view,manage']);
        $access = [];
        foreach ($data['access'] as $grant) {
            abort_unless(User::find($grant['userId'])?->is_active, 422, 'Kies een actieve gebruiker.');
            $access[(string) $grant['userId']] = $grant['role'];
        }
        $groups = array_column($data['groups'] ?? [], 'role', 'name');
        DB::transaction(function () use ($app, $access, $groups): void {
            $present = LocalGroup::whereIn('name', array_keys($groups))->orderBy('id')->lockForUpdate()->pluck('name')->all();
            abort_if(array_diff(array_keys($groups), $present), 409, 'De gekozen groepen zijn gewijzigd.');
            $current = Application::query()->lockForUpdate()->findOrFail($app->id);
            $current->update(['provider_data' => [...$current->provider_data, 'access' => $access, 'groupAccess' => $groups]]);
        });
        AuditEvent::record($request->user()->subject, 'coolify.stack.access.updated', $app->id);

        return response()->json(['ok' => true]);
    }

    public function managementCheck(Request $request, string $id): JsonResponse
    {
        $app = Application::where('engine', 'coolify')->findOrFail($id);
        abort_unless($app->manageableBy($request->user()), 404);

        return response()->json(['allowed' => true])->header('Cache-Control', 'private, no-store');
    }

    private function terminalPath(Request $request, Application $app, string $session): string
    {
        $key = implode('|', [$request->session()->getId(), $request->user()->id, $app->id,
            $app->server_id, $app->provider_uuid, $session]);

        return '/run/olympra-keys/tty-'.hash('sha256', $key);
    }

    private function containerTarget(Request $request, string $id, CoolifyIntegration $integration): array
    {
        $app = $this->stack($request, $id, true);
        $server = ManagedServer::findOrFail($app->server_id);
        abort_unless(! $server->isHub() && $server->ansible_ready && $server->port === 22
            && filter_var($server->host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)
            && empty($app->provider_data['migration']), 409, 'Geen geschikte deploymenthost.');
        $service = $request->validate(['service' => ['required', 'string', 'regex:/^[A-Za-z0-9][A-Za-z0-9_.-]{0,99}$/D']])['service'];
        $remote = $integration->remote($app);
        if ($app->isDirectStack()) {
            $names = collect([...($remote['applications'] ?? []), ...($remote['databases'] ?? [])])->pluck('name');
            abort_unless($names->containsStrict($service), 422, 'Kies een service van deze stack.');
        }

        return [$app, $server, $service];
    }

    public function wahaQr(Request $request, string $id, CoolifyIntegration $integration): JsonResponse
    {
        $this->admin($request);
        abort_unless(in_array($request->input('service'), ['waha-zakelijk', 'waha-prive'], true), 404);
        [$app, $server, $service] = $this->containerTarget($request, $id, $integration);
        abort_unless($app->isDirectStack() && preg_match('/^[a-zA-Z0-9][a-zA-Z0-9_.-]{0,99}$/D', $app->provider_uuid), 404);
        $dir = config('olympra.ssh_directory');
        $process = new Process(['ssh', '-T', '-F', '/dev/null', '-e', 'none', '-o', 'BatchMode=yes',
            '-o', 'StrictHostKeyChecking=yes', '-o', 'ConnectTimeout=5', '-o', 'IdentitiesOnly=yes',
            '-o', 'ClearAllForwardings=yes', '-o', 'UserKnownHostsFile='.$dir.'/known_hosts',
            '-i', $dir.'/ansible_ed25519', 'olympra-automation@'.$server->host,
            'sudo', '-n', 'python3', '-I', '-S', '-', $app->provider_uuid, $service, 'qr']);
        $process->setInput(file_get_contents(resource_path('provisioning/stack-shell-target.py'))."\n".
            file_get_contents(resource_path('provisioning/stack-waha-qr.py')));
        $process->setTimeout(15)->run();
        $result = json_decode($process->getOutput(), true);
        abort_unless($process->isSuccessful() && isset($result['status']), 409, 'WAHA is niet bereikbaar.');
        $current = $this->stack($request, $id, true);
        abort_unless($current->provider_uuid === $app->provider_uuid && $current->server_id === $app->server_id, 409);

        return response()->json($result, 200, ['Cache-Control' => 'no-store, private']);
    }

    public function code(Request $request, string $id, CoolifyIntegration $integration): JsonResponse
    {
        $path = $request->input('path') ?? '';
        abort_unless(is_string($path) && strlen($path) <= 1024, 422);
        foreach ($path === '' ? [] : explode('/', $path) as $part) {
            abort_unless(preg_match('/^[A-Za-z0-9_@+\[\]()-][A-Za-z0-9_@+.\[\]()-]{0,149}$/D', $part), 422);
        }
        [$app, $server, $service] = $this->containerTarget($request, $id, $integration);
        abort_unless(preg_match('/^[a-zA-Z0-9][a-zA-Z0-9_.-]{0,99}$/D', $app->provider_uuid), 409);
        $dir = config('olympra.ssh_directory');
        $process = new Process(['ssh', '-T', '-F', '/dev/null', '-e', 'none', '-o', 'BatchMode=yes',
            '-o', 'StrictHostKeyChecking=yes', '-o', 'ConnectTimeout=5', '-o', 'IdentitiesOnly=yes',
            '-o', 'ClearAllForwardings=yes', '-o', 'UserKnownHostsFile='.$dir.'/known_hosts',
            '-i', $dir.'/ansible_ed25519', 'olympra-automation@'.$server->host,
            'sudo', '-n', 'python3', '-I', '-S', '-', $app->provider_uuid, $service, 'x'.bin2hex($path)]);
        $process->setInput(file_get_contents(resource_path('provisioning/stack-shell-target.py'))."\n".
            file_get_contents(resource_path('provisioning/stack-code.py')));
        $process->setTimeout(20)->run();
        $result = json_decode($process->getOutput(), true);
        abort_unless($process->isSuccessful() && is_array($result), 409, 'Geen toegang tot deze container, map of dit bestand.');
        abort_if(isset($result['overflow']), 422, 'Deze map bevat te veel bestanden om weer te geven.');
        abort_if(isset($result['unavailable']), 409, 'Geen leesbare applicatiemap in deze container.');
        $current = $this->stack($request, $id, true);
        abort_unless($current->provider_uuid === $app->provider_uuid && $current->server_id === $app->server_id
            && empty($current->provider_data['migration']), 409);

        return response()->json($result)->header('Cache-Control', 'private, no-store');
    }

    public function terminal(Request $request, string $id, CoolifyIntegration $integration): JsonResponse
    {
        [$app, $server, $service] = $this->containerTarget($request, $id, $integration);
        $session = bin2hex(random_bytes(24));
        $process = new Process(['python3', resource_path('provisioning/stack-shell.py'), $server->host,
            $app->provider_uuid, $service, config('olympra.ssh_directory'), $this->terminalPath($request, $app, $session),
            (string) $request->user()->id]);
        $process->setTimeout(20)->run();
        abort_if($process->getExitCode() === 2, 409, 'Sluit eerst je andere shell of wacht 15 seconden.');
        abort_unless($process->isSuccessful(), 409, 'Geen unieke, veilige draaiende container voor deze service.');
        AuditEvent::record($request->user()->subject, 'coolify.shell.open', $id.'/'.$service);

        return response()->json(['session' => $session])->header('Cache-Control', 'no-store');
    }

    public function terminalIo(Request $request, string $id, string $session, Identity $identity): JsonResponse
    {
        // The socket lives on this node. Keep frequent counter writes off SQLite.
        $cache = Cache::store('file');
        $limiter = new RateLimiter($cache);
        $key = 'stack-terminal:'.$request->user()->getAuthIdentifier();
        $allowed = $cache->lock($key.':lock', 3)->get(function () use ($limiter, $key) {
            if ($limiter->tooManyAttempts($key, 600)) {
                return false;
            }
            $limiter->hit($key, 60);

            return true;
        });
        abort_unless($allowed, 429);

        // Check the current ACL on every exchange, including output-only polling.
        $identity->refresh($request->user());
        try {
            $app = $this->stack($request, $id, true);
            abort_if(! empty($app->provider_data['migration']), 409);
        } catch (HttpExceptionInterface $denied) {
            $app = Application::where('engine', 'coolify')->findOrFail($id);
            // Only signal EOF to the socket bound to this user, session and stack.
            $socket = @stream_socket_client('unix://'.$this->terminalPath($request, $app, $session), $errno, $error, 1);
            if ($socket) {
                @fwrite($socket, '-');
                fclose($socket);
            }
            throw $denied;
        }
        $input = $request->input('input', '');
        abort_unless(is_string($input) && strlen($input) <= 11000, 422);
        $bytes = base64_decode($input, true);
        abort_if($bytes === false || strlen($bytes) > 8192, 422);
        $socket = @stream_socket_client('unix://'.$this->terminalPath($request, $app, $session), $errno, $error, 1);
        abort_unless($socket, 410, 'De shell is gesloten of verlopen.');
        try {
            stream_set_timeout($socket, 3);
            $packet = $request->boolean('close') ? '-' : '+'.$bytes;
            abort_unless(fwrite($socket, $packet) === strlen($packet), 410);
            stream_socket_shutdown($socket, STREAM_SHUT_WR);
            $output = stream_get_contents($socket, 32769);
        } finally {
            fclose($socket);
        }
        $closed = ! $output || $output[0] !== '+';

        return response()->json(['closed' => $closed, 'output' => $closed ? '' : base64_encode(substr($output, 1))])
            ->header('Cache-Control', 'no-store');
    }

    public function logs(Request $request, string $id, CoolifyIntegration $integration, CoolifyClient $client): JsonResponse
    {
        $app = $this->stack($request, $id, true);
        $remote = $integration->remote($app);
        $uuid = $client->id($app->provider_uuid);
        $query = ['lines' => 100];
        $service = $request->query('service');
        if ($app->isDirectStack()) {
            $names = collect([...($remote['applications'] ?? []), ...($remote['databases'] ?? [])])->pluck('name');
            abort_unless(is_string($service) && $service !== '' && $names->containsStrict($service), 422, 'Kies een container van deze stack.');
            $query['sub_service_name'] = $service;
            $path = '/services/'.$uuid.'/logs';
        } else {
            abort_if($service !== null, 422);
            $path = '/applications/'.$uuid.'/logs';
        }
        $logs = $client->request('GET', $path, $query);
        $text = is_array($logs) ? ($logs['logs'] ?? $logs) : $logs;
        $text = is_string($text) ? $text : json_encode($text, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);

        return response()->json(['logs' => $integration->containerLog($app, $text)])->header('Cache-Control', 'private, no-store');
    }

    public function deploymentLogs(Request $request, string $id, string $jobId, CoolifyIntegration $integration): JsonResponse
    {
        $app = Application::where('engine', 'coolify')->findOrFail($id);
        abort_unless($app->manageableBy($request->user()), 404);
        $job = Deployment::where('application_id', $id)->findOrFail($jobId);
        $entries = $integration->deploymentLogEntries($app, $job);

        return response()->json([
            'state' => $job->state, 'commit' => $job->sha, 'created' => $job->created_at->toIso8601String(),
            'entries' => $entries, 'logs' => implode("\n", array_column($entries, 'message')),
        ])->header('Cache-Control', 'no-store');
    }

    public function monitorPath(Request $request, string $id): JsonResponse
    {
        $app = $this->stack($request, $id, true);
        $data = $request->validate([
            'path' => ['required', 'string', 'max:200', 'regex:'.StackKumaMonitoring::PATH_PATTERN],
        ]);
        $app->update(['monitor_path' => $data['path']]);
        AuditEvent::record($request->user()->subject, 'coolify.stack.monitor-path.updated', $id);

        return response()->json(['monitorPath' => $app->monitor_path]);
    }

    public function containerPrefix(Request $request, string $id, CoolifyIntegration $integration): JsonResponse
    {
        $prefix = Cache::lock('stack-reservation', 20)->block(2, function () use ($request, $id, $integration): ?string {
            $app = $this->stack($request, $id, true);
            abort_if(ManagedServer::findOrFail($app->server_id)->isHub(), 403, 'De Olympra-hub is geen deploymentdoel.');
            abort_unless(! $app->isDirectStack() && ($app->provider_data['buildPack'] ?? null) === 'dockerfile', 422,
                'Dit containerprefix is beschikbaar voor Dockerfile-applicaties.');
            $data = $request->validate([
                'containerPrefix' => ['present', 'nullable', 'string', 'max:30', 'regex:/^[a-z0-9]+(?:-[a-z0-9]+)*$/D'],
            ]);
            $integration->saveContainerPrefix($app, $data['containerPrefix']);

            return $data['containerPrefix'];
        });
        AuditEvent::record($request->user()->subject, 'coolify.stack.container-prefix.updated', $id);

        return response()->json(['containerPrefix' => $prefix]);
    }

    public function environment(Request $request, string $id, CoolifyIntegration $integration, CoolifyClient $client): JsonResponse
    {
        $app = $this->stack($request, $id, true);
        abort_if($app->isDirectStack(), 422);
        $data = $request->validate(['variables' => 'required|array|max:100', 'variables.*' => 'array:key,value',
            'variables.*.key' => ['required', 'distinct', 'regex:/^[A-Za-z_][A-Za-z0-9_]{0,99}$/D'], 'variables.*.value' => 'present|nullable|string|max:8192']);
        foreach ($data['variables'] as &$variable) {
            abort_if(str_starts_with($variable['key'], 'COOLIFY_') || str_starts_with($variable['key'], 'OLYMPRA_'), 422, 'Deze variabelenaam is gereserveerd voor het platform.');
            abort_if(in_array($variable['key'], $app->provider_data['managedEnvironmentKeys'] ?? [], true), 422, 'Deze verbindingsgegevens worden door Olympra beheerd.');
            $variable['value'] = $variable['value'] ?? '';
        }
        unset($variable);
        abort_if(Deployment::where('application_id', $app->id)->whereIn('state', ['queued', 'running', 'submitted'])->exists(), 409, 'Wacht tot de huidige deployment klaar is.');
        if ($app->provider_uuid) {
            $integration->remote($app);
            $client->request('PATCH', '/applications/'.$client->id($app->provider_uuid).'/envs/bulk', ['data' => array_map(fn ($variable) => [...$variable, 'is_preview' => false, 'is_literal' => true, 'is_shown_once' => true, 'is_runtime' => true, 'is_buildtime' => false], $data['variables'])]);
        }
        DB::transaction(function () use ($app, $data): void {
            $current = Application::query()->lockForUpdate()->findOrFail($app->id);
            $current->update(['provider_data' => [...$current->provider_data, 'environment' => [...($current->provider_data['environment'] ?? []), ...array_column($data['variables'], 'value', 'key')]]]);
        });
        AuditEvent::record($request->user()->subject, 'coolify.stack.environment.updated', $app->id);

        return response()->json(['ok' => true]);
    }
}
