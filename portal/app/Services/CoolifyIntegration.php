<?php

namespace App\Services;

use App\Models\Application;
use App\Models\Deployment;
use App\Models\ManagedServer;
use App\Models\StackMove;
use App\Models\StackRoute;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Symfony\Component\Process\Process;

class CoolifyIntegration
{
    public function __construct(private CoolifyClient $client) {}

    private function saveApplication(Application $app, array $data, ?string $uuid = null): void
    {
        DB::transaction(function () use ($app, $data, $uuid): void {
            $current = Application::query()->lockForUpdate()->findOrFail($app->id);
            $data['access'] = $current->provider_data['access'] ?? [];
            $data['groupAccess'] = $current->provider_data['groupAccess'] ?? [];
            $current->update(['provider_data' => $data, 'provider_uuid' => $uuid ?? $current->provider_uuid]);
            $app->refresh();
        });
    }

    private function keyPair(): array
    {
        $directory = sys_get_temp_dir().'/olympra-coolify-'.bin2hex(random_bytes(16));
        abort_unless(mkdir($directory, 0700), 503, 'Tijdelijke sleutelmap niet beschikbaar.');
        try {
            $process = new Process(['ssh-keygen', '-q', '-t', 'ed25519', '-N', '', '-C', 'olympra-coolify-repository', '-f', $directory.'/key']);
            $process->setTimeout(15)->run();
            abort_unless($process->isSuccessful(), 503, 'Repositorysleutel genereren mislukt.');

            return ['private' => file_get_contents($directory.'/key'), 'public' => trim(file_get_contents($directory.'/key.pub'))];
        } finally {
            File::deleteDirectory($directory);
        }
    }

    public function connect(ManagedServer $server): void
    {
        abort_if($server->refresh()->retiring_at, 409, 'Deze VM wordt verwijderd.');
        abort_if($server->isHub(), 403, 'De Olympra-hub is geen deploymentdoel.');
        if ($server->external_vmid !== null) {
            abort_unless($server->isPreparedImport() && ! $server->database_host, 403);
            app(VmManagementTarget::class)->inspect($server, true);
        }
        $this->client->assertOrigin($server->coolify);
        $data = $server->coolify;
        $data['state'] = 'running';
        $server->update(['coolify' => $data]);
        app(AnsibleRunner::class)->run($server, 'coolify', ['source' => 'bundled', 'commit' => 'bundled-0.12.0', 'playbook' => 'coolify-host.yml']);
        $ssh = config('olympra.ssh_directory');
        $hostKey = null;
        foreach (file($ssh.'/known_hosts', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
            $parts = preg_split('/\s+/', trim($line));
            if (count($parts) >= 3 && in_array($server->host, explode(',', $parts[0]), true) && $parts[1] === 'ssh-ed25519') {
                $hostKey = $parts[1].' '.$parts[2];
                break;
            }
        }
        abort_unless($hostKey, 422, 'De geverifieerde VM-hostkey ontbreekt. Geen trust-on-first-use.');
        if (empty($data['key'])) {
            $data['key'] = $this->deploymentHostKey($server, $data, $ssh.'/coolify_ed25519');
            $data['stage'] = 'key_created';
            $server->update(['coolify' => $data]);
        }
        if (empty($data['uuid'])) {
            $data['stage'] = 'creating_server';
            $server->update(['coolify' => $data]);
            $remote = $this->client->request('POST', '/servers', ['name' => $server->name, 'description' => 'Olympra managed '.$server->id,
                'ip' => $server->host, 'port' => 22, 'user' => 'olympra-coolify', 'private_key_uuid' => $data['key'], 'server_role' => 'both',
                'proxy_type' => 'none', 'ssh_host_key' => $hostKey, 'instant_validate' => false]);
            $data['uuid'] = $this->client->id($remote['uuid'] ?? null);
            $data['stage'] = 'server_created';
            $server->update(['coolify' => $data]);
        }
        $this->client->request('POST', '/servers/'.$this->client->id($data['uuid']).'/validate', ['install' => false]);
        $data['stage'] = 'validating';
        $server->update(['coolify' => $data]);
        $deadline = microtime(true) + 150;
        do {
            $remote = $this->client->request('GET', '/servers/'.$this->client->id($data['uuid']));
            if (($remote['settings']['is_reachable'] ?? false) === true && ($remote['settings']['is_usable'] ?? false) === true && empty($remote['settings']['force_disabled'])) {
                break;
            }
            abort_if(microtime(true) >= $deadline, 502, 'Coolify heeft de VM nog niet bruikbaar verklaard. Controleer de validatie.');
            usleep(2000000);
        } while (true);
        if (empty($data['project'])) {
            $data['stage'] = 'creating_project';
            $server->update(['coolify' => $data]);
            $project = $this->client->request('POST', '/projects', ['name' => $server->name, 'description' => 'Olympra managed '.$server->id]);
            $data['project'] = $this->client->id($project['uuid'] ?? null);
        }
        $data['state'] = 'ready';
        $data['stage'] = 'ready';
        $data['error'] = null;
        $data['host'] = $server->host;
        $server->update(['coolify' => $data]);
    }

    private function deploymentHostKey(ManagedServer $server, array $data, string $path): string
    {
        abort_unless(is_readable($path), 422, 'De Coolify-deploysleutel is niet leesbaar.');
        $private = trim((string) file_get_contents($path));
        abort_if($private === '', 422, 'De Coolify-deploysleutel ontbreekt.');

        return Cache::lock('coolify-deployment-host-key', 120)->block(15, function () use ($server, $data, $private): string {
            $keys = $this->client->request('GET', '/security/keys');
            abort_unless(is_array($keys) && array_is_list($keys), 502, 'Coolify heeft geen geldige sleutellijst teruggegeven.');
            foreach ($keys as $key) {
                if (is_string($key['private_key'] ?? null) && hash_equals($private, trim($key['private_key']))) {
                    return $this->client->id($key['uuid'] ?? null);
                }
            }
            abort_if(($data['stage'] ?? '') === 'creating_key', 409, 'De eerder aangevraagde Coolify-sleutel kon niet worden bevestigd.');
            // Record an attempted write before calling Coolify so a lost response does not cause another create.
            $server->update(['coolify' => [...$data, 'stage' => 'creating_key']]);
            $key = $this->client->request('POST', '/security/keys', ['name' => 'Olympra deployhosts', 'private_key' => $private."\n"]);

            return $this->client->id($key['uuid'] ?? null);
        });
    }

    public function assertServer(ManagedServer $server): void
    {
        abort_if($server->retiring_at, 409, 'Deze VM wordt verwijderd.');
        abort_if($server->isHub(), 403, 'De Olympra-hub is geen deploymentdoel.');
        $data = $server->coolify;
        $this->client->assertOrigin($data);
        abort_unless(($data['state'] ?? '') === 'ready' && ($data['host'] ?? '') === $server->host, 409, 'Koppel deze VM eerst succesvol aan Coolify.');
        $remote = $this->client->request('GET', '/servers/'.$this->client->id($data['uuid']));
        abort_unless(($remote['ip'] ?? '') === $server->host && ($remote['user'] ?? '') === 'olympra-coolify', 409, 'De Coolify-serveridentiteit is gewijzigd.');
        abort_unless(($remote['settings']['is_reachable'] ?? false) === true && ($remote['settings']['is_usable'] ?? false) === true && empty($remote['settings']['force_disabled']), 409, 'Coolify heeft deze VM niet als bereikbaar en bruikbaar bevestigd.');

    }

    public function unlink(ManagedServer $server, bool $removeGuestSshKey = true, bool $checkOnly = false): void
    {
        $data = $server->coolify;
        $this->client->assertOrigin($data);
        $id = $this->client->id($data['uuid'] ?? null);
        $project = $this->client->id($data['project'] ?? null);
        $description = 'Olympra managed '.$server->id;
        $serverPath = '/servers/'.$id;
        $projectPath = '/projects/'.$project;
        $remote = $this->client->request('GET', $serverPath, allowMissing: true);
        if ($remote !== null) {
            abort_unless(($remote['uuid'] ?? '') === $id && ($remote['description'] ?? '') === $description
                && ($remote['ip'] ?? '') === $server->host && ($remote['user'] ?? '') === 'olympra-coolify', 409, 'De Coolify-serveridentiteit is gewijzigd.');
            abort_unless($this->client->request('GET', $serverPath.'/resources') === [], 409, 'Ruim eerst de resterende resources in Coolify op.');
        }
        $remoteProject = $this->client->request('GET', $projectPath, allowMissing: true);
        abort_if($remoteProject !== null && (($remoteProject['uuid'] ?? '') !== $project || ($remoteProject['description'] ?? '') !== $description),
            409, 'Het Coolify-project komt niet overeen met de Olympra-koppeling.');
        if ($checkOnly) {
            return;
        }

        if ($remoteProject !== null) {
            $this->client->request('DELETE', $projectPath, allowMissing: true);
        }
        if ($remote !== null) {
            $this->client->request('DELETE', $serverPath.'?force=false&delete_from_provider=false&remove_ssh_key='
                .($removeGuestSshKey ? 'true' : 'false'), allowMissing: true);
        }
        foreach ([$serverPath, $projectPath] as $path) {
            abort_unless($this->client->request('GET', $path, allowMissing: true) === null, 409, 'Coolify heeft het ontkoppelen nog niet bevestigd.');
        }
        $server->update(['coolify' => null]);
    }

    public function provision(Application $app, string $sha): void
    {
        $server = ManagedServer::findOrFail($app->server_id);
        $this->assertServer($server);
        $config = $app->provider_data;
        $this->client->assertOrigin($config);
        if ($app->provider_uuid) {
            return;
        }
        abort_unless(($config['stage'] ?? '') === 'new', 409, 'De eerdere inrichting is niet bevestigd. Controleer Coolify en GitLab; geen automatische dubbele aanmaak.');
        $pair = $this->keyPair();
        $gitlab = GitLab::forApplication($app);
        $repository = $gitlab->project($app->project);
        $config['stage'] = 'creating_repository_key';
        $this->saveApplication($app, $config);
        $keyId = $gitlab->createDeployKey($app->project, 'Olympra '.$app->id, $pair['public']);
        $config['gitlabKeyId'] = $keyId;
        $config['stage'] = 'creating_private_key';
        $this->saveApplication($app, $config);
        $key = $this->client->request('POST', '/security/keys', ['name' => 'Olympra repository '.$app->id, 'private_key' => $pair['private']]);
        unset($pair);
        $config['key'] = $this->client->id($key['uuid'] ?? null);
        $config['stage'] = 'creating_application';
        $this->saveApplication($app, $config);
        $config['stage'] = 'creating_destination';
        $this->saveApplication($app, $config);
        $destination = $this->client->request('POST', '/servers/'.$this->client->id($server->coolify['uuid']).'/destinations',
            ['name' => $app->slug, 'network' => 'olympra-'.str_replace('-', '', $app->id), 'type' => 'standalone']);
        $config['destination'] = $this->client->id($destination['uuid'] ?? null);
        $config['stage'] = 'creating_application';
        $this->saveApplication($app, $config);
        $remote = $this->client->request('POST', '/applications/private-deploy-key', [
            'name' => $app->slug, 'description' => 'Olympra managed '.$app->id, 'server_uuid' => $server->coolify['uuid'],
            'project_uuid' => $server->coolify['project'], 'environment_name' => 'production', 'private_key_uuid' => $config['key'], 'destination_uuid' => $config['destination'],
            'git_repository' => $repository['ssh_url_to_repo'], 'git_branch' => $config['branch'], 'git_commit_sha' => $sha, 'build_pack' => $config['buildPack'],
            'dockerfile_location' => $config['path'], 'docker_compose_location' => $config['path'], 'ports_exposes' => (string) $app->container_port,
            'ports_mappings' => $app->port.':'.$app->container_port, 'is_auto_deploy_enabled' => false, 'instant_deploy' => false,
            'is_preview_deployments_enabled' => false, 'is_force_https_enabled' => false, 'is_git_submodules_enabled' => false,
            ...app(StackResources::class)->native($app),
        ]);
        $config['stage'] = 'ready';
        $config['verifiedSha'] = $sha;
        $this->saveApplication($app, $config, $this->client->id($remote['uuid'] ?? null));
    }

    public function remote(Application $app, bool $allowMissing = false): ?array
    {
        $server = ManagedServer::findOrFail($app->server_id);
        $this->assertServer($server);
        $this->client->assertOrigin($app->provider_data);
        abort_unless($app->provider_uuid, 409, 'De applicatie is nog niet bij Coolify aangemaakt. Start de eerste deployment.');
        if ($app->isDirectStack()) {
            $remote = $this->client->request('GET', '/services/'.$this->client->id($app->provider_uuid), [], $allowMissing);
            if ($remote === null) {
                return null;
            }
            abort_unless(($remote['destination']['server']['uuid'] ?? null) === $server->coolify['uuid']
                && ($remote['description'] ?? '') === 'Olympra managed '.$app->id, 409, 'De Coolify-service is buiten Olympra gewijzigd.');

            $statuses = collect([...($remote['applications'] ?? []), ...($remote['databases'] ?? [])])
                ->pluck('status')->filter(fn ($status) => is_string($status));
            $remote['status'] ??= $statuses->isEmpty() ? 'unknown'
                : ($statuses->every(fn ($status) => str_starts_with($status, 'running')) ? 'running'
                    : ($statuses->contains(fn ($status) => str_starts_with($status, 'running')) ? 'degraded' : 'exited'));

            return $remote;
        }
        $remote = $this->client->request('GET', '/applications/'.$this->client->id($app->provider_uuid), [], $allowMissing);
        if ($remote === null) {
            return null;
        }
        // The provider resource must still belong to the originally selected VM project and server.
        abort_unless(($remote['destination']['server']['uuid'] ?? '') === $server->coolify['uuid']
            && ($remote['description'] ?? '') === 'Olympra managed '.$app->id, 409, 'De applicatie is buiten Olympra verplaatst.');

        return $remote;
    }

    public function deployDirect(Application $app): array
    {
        $server = ManagedServer::findOrFail($app->server_id);
        $this->assertServer($server);
        $config = $app->provider_data;
        $this->client->assertOrigin($config);
        app(StackResources::class)->validate($config['resources']);
        if (! $app->provider_uuid) {
            abort_unless(in_array($config['stage'], ['new', 'destination_ready'], true), 409, 'De aanmaak is nog niet bevestigd. Controleer Coolify voordat je opnieuw probeert.');
            if (empty($config['destination'])) {
                $this->saveApplication($app, [...$config, 'stage' => 'creating_destination']);
                $destination = $this->client->request('POST', '/servers/'.$this->client->id($server->coolify['uuid']).'/destinations', [
                    'name' => $app->slug, 'network' => 'olympra-'.str_replace('-', '', $app->id), 'type' => 'standalone',
                ]);
                $config['destination'] = $this->client->id($destination['uuid'] ?? null);
                $this->saveApplication($app, [...$config, 'stage' => 'destination_ready']);
            }
            $this->saveApplication($app, [...$config, 'stage' => 'creating_service']);
            $remote = $this->client->request('POST', '/services', [
                'name' => $app->slug, 'description' => 'Olympra managed '.$app->id,
                'server_uuid' => $server->coolify['uuid'], 'project_uuid' => $server->coolify['project'],
                'environment_name' => 'production', 'destination_uuid' => $config['destination'],
                'docker_compose_raw' => base64_encode($config['compose']),
                'instant_deploy' => false, 'redact_all_env_values_in_logs' => true,
            ]);
            $this->saveApplication($app, [...$config, 'stage' => 'ready'], $this->client->id($remote['uuid'] ?? null));
        }

        if (! empty($config['composeSecrets'])) {
            $remote = $this->remote($app);
            abort_unless(trim((string) ($remote['docker_compose_raw'] ?? '')) === $config['compose'],
                409, 'De Compose-configuratie is buiten Olympra gewijzigd.');
            $variables = [];
            foreach ($config['composeSecrets'] as $key => $value) {
                $variables[] = ['key' => $key, 'value' => $value, 'is_preview' => false, 'is_literal' => true,
                    'is_shown_once' => true, 'is_runtime' => true, 'is_buildtime' => false];
            }
            $this->client->request('PATCH', '/services/'.$this->client->id($app->provider_uuid).'/envs/bulk', ['data' => $variables]);
        }

        return $this->action($app, 'start');
    }

    public function saveContainerPrefix(Application $app, ?string $prefix): void
    {
        DB::transaction(function () use ($app, $prefix): void {
            $current = Application::query()->lockForUpdate()->findOrFail($app->id);
            abort_if(Deployment::where('application_id', $current->id)->whereIn('state', ['queued', 'running', 'submitted'])->exists(),
                409, 'Wacht tot de huidige stacktaak klaar is.');
            $current->update(['provider_data' => [...$current->provider_data, 'containerPrefix' => $prefix]]);
        });
    }

    /**
     * @return array{custom_container_name_prefix?: null, custom_internal_name?: ?string, is_consistent_container_name_enabled?: bool}
     */
    private function containerNamingSettings(Application $app, string $sha): array
    {
        $config = $app->provider_data;
        if (($config['buildPack'] ?? null) !== 'dockerfile' || ! array_key_exists('containerPrefix', $config)) {
            return [];
        }

        $prefix = $config['containerPrefix'];
        $name = null;
        if ($prefix !== null) {
            $tag = GitLab::forApplication($app)->tagForCommit($app->project, $sha);
            $suffix = trim(preg_replace('/[^a-z0-9]+/', '-', strtolower($tag ?? '')), '-');
            $name = $prefix.'-'.($suffix !== '' && strlen($suffix) <= 100 ? $suffix : substr($sha, 0, 12));
        }

        return [
            'custom_container_name_prefix' => null,
            'custom_internal_name' => $name,
            'is_consistent_container_name_enabled' => $name !== null,
        ];
    }

    public function deploy(Application $app, string $sha): array
    {
        $inventory = app(StackSafety::class)->verify($app, $sha);
        $naming = $this->containerNamingSettings($app, $sha);
        $dashboard = (bool) ($app->provider_data['agentosDashboard'] ?? false);
        $url = app(StackRouting::class)->shape($app)['url'] ?? '';
        if ($dashboard) {
            abort_unless(str_starts_with($url, 'https://'), 422, 'Het AgentOS-dashboard vereist een HTTPS-route.');
        }
        app(CentralDatabase::class)->provision($app);
        $this->provision($app, $sha);
        $this->remote($app);
        if ($dashboard) {
            $this->ensureAgentosVolume($app);
        }
        $variables = [];
        $environment = $this->repositoryEnvironment($app, $inventory);
        foreach ($environment as $key => $value) {
            $variables[] = ['key' => $key, 'value' => $value, 'is_preview' => false, 'is_literal' => true, 'is_shown_once' => true,
                'is_runtime' => true, 'is_buildtime' => str_starts_with($key, 'OLYMPRA_') || in_array($key, ['COMPOSE_PROFILES', 'AGENTOS_ORIGIN'], true)];
        }
        if ($variables) {
            $this->client->request('PATCH', '/applications/'.$this->client->id($app->provider_uuid).'/envs/bulk', ['data' => $variables]);
        }
        $settings = ['git_commit_sha' => $sha, ...app(StackResources::class)->native($app), ...$naming];
        $this->client->request('PATCH', '/applications/'.$this->client->id($app->provider_uuid), $settings);
        $this->saveApplication($app, [...$app->fresh()->provider_data, 'verifiedSha' => $sha, 'submittedResources' => $app->provider_data['resources'] ?? null]);
        $result = $this->client->request('POST', '/deploy', ['uuid' => $app->provider_uuid]);
        $id = $this->client->id($result['deployments'][0]['deployment_uuid'] ?? null);

        return ['provider' => 'coolify', 'deployment' => $id, 'origin' => $this->client->origin(), 'submittedAt' => now()->toIso8601String(),
            'declaredImages' => $inventory['images'] ?? []];
    }

    public function repositoryEnvironment(Application $app, array $inventory): array
    {
        $environment = [...($app->provider_data['environment'] ?? []), ...app(StackResources::class)->environment($app)];
        $url = app(StackRouting::class)->shape($app)['url'] ?? '';
        $environment['OLYMPRA_APP_URL'] = $url;
        if ($profiles = $app->provider_data['composeProfiles'] ?? []) {
            $environment['COMPOSE_PROFILES'] = implode(',', $profiles);
        }
        if ((! empty($app->provider_data['agentosDashboard']) || ($inventory['agentosOrigin'] ?? false)) && $url !== '') {
            $environment['AGENTOS_ORIGIN'] = $url;
        }

        return $environment;
    }

    public function ensureAgentosVolume(Application $app, ?string $targetUuid = null): void
    {
        $providerUuid = $this->client->id($targetUuid ?? $app->provider_uuid);
        $path = '/applications/'.$providerUuid.'/storages';
        $name = 'olympra-'.str_replace('-', '', $app->id).'-agentos';
        $storages = $this->client->request('GET', $path);
        $mounted = collect($storages['persistent_storages'] ?? [])->firstWhere('mount_path', '/data');
        if ($mounted) {
            abort_unless(($mounted['name'] ?? '') === $providerUuid.'-'.$name && empty($mounted['host_path']), 409, 'Het AgentOS-datavolume is buiten Olympra gewijzigd.');

            return;
        }
        abort_if(collect($storages['file_storages'] ?? [])->contains('mount_path', '/data'), 409, 'Het AgentOS-datapad is al in gebruik.');
        $this->client->request('POST', $path, ['type' => 'persistent', 'name' => $name, 'mount_path' => '/data']);
    }

    public function action(Application $app, string $action): array
    {
        abort_unless(in_array($action, ['start', 'stop', 'restart'], true), 422);
        $remote = $this->remote($app);
        if ($app->isDirectStack()) {
            abort_if($action !== 'stop' && trim((string) ($remote['docker_compose_raw'] ?? '')) !== $app->provider_data['compose'],
                409, 'De Compose-configuratie is buiten Olympra gewijzigd.');
            $suffix = $action === 'stop' ? '?docker_cleanup=false' : '';
            $this->client->request('POST', '/services/'.$this->client->id($app->provider_uuid).'/'.$action.$suffix);

            return ['message' => 'Coolify heeft de serviceopdracht ontvangen.'];
        }
        if ($action !== 'stop') {
            abort_unless(($app->provider_data['resources'] ?? null) === ($app->provider_data['submittedResources'] ?? null), 409, 'Resourcegrenzen zijn gewijzigd. Voer eerst een volledige deployment uit.');
            abort_unless(preg_match('/^[a-f0-9]{40}$/D', $app->provider_data['verifiedSha'] ?? '') && ($remote['git_commit_sha'] ?? '') === $app->provider_data['verifiedSha'], 409, 'De buildconfiguratie is niet als gecontroleerde commit vastgelegd. Voer eerst een gecontroleerde deployment uit.');
        }
        $this->client->request('POST', '/applications/'.$this->client->id($app->provider_uuid).'/'.$action, $action === 'stop' ? ['docker_cleanup' => false] : []);

        return ['message' => 'Coolify heeft de opdracht ontvangen. Vernieuw de applicatiestatus om het resultaat te zien.'];
    }

    public function poll(): int
    {
        $count = 0;
        if (! $this->client->settings()['enabled']) {
            return 0;
        }
        foreach (Deployment::where('state', 'submitted')->oldest('updated_at')->limit(10)->get() as $job) {
            try {
                $app = Application::findOrFail($job->application_id);
                // Read-only system monitoring of work already accepted by the provider.
                abort_unless($app->engine === 'coolify' && $app->server_id === $job->server_id, 409);
                if (in_array($job->action, ['promote-image', 'git-test-image', 'registry-image'], true)) {
                    $count += (int) app(ComposeImageRelease::class)->confirm($app, $job);

                    continue;
                }
                $this->client->assertOrigin($job->result);
                $remote = $this->client->request('GET', '/deployments/'.$this->client->id($job->result['deployment']), allowMissing: true);
                if ($remote === null) {
                    $submitted = CarbonImmutable::parse($job->result['submittedAt'] ?? $job->created_at);
                    if ($submitted->lte(now()->subMinutes(2))) {
                        $job->update(['state' => 'unconfirmed', 'result' => [...$job->result, 'status' => 'missing', 'observedAt' => now()->toIso8601String(),
                            'error' => 'Coolify heeft deze deployment niet meer in de historie. Controleer de stackstatus voordat je opnieuw deployt.']]);
                        $count++;
                    }

                    continue;
                }
                abort_unless(($remote['application_id'] ?? null) !== null && ($remote['deployment_uuid'] ?? '') === $job->result['deployment'], 502);
                $state = match ($remote['status'] ?? '') {
                    'finished' => 'succeeded', 'failed', 'cancelled-by-user', 'cancelled' => 'failed', default => 'submitted'
                };
                if ($state === 'succeeded') {
                    $actualCommit = $remote['commit'] ?? null;
                    $providerApplication = $this->remote($app);
                    $sameApplication = isset($providerApplication['id'])
                        ? (string) $providerApplication['id'] === (string) $remote['application_id']
                        : $this->deploymentInApplicationHistory($app, $remote);
                    if (! is_string($actualCommit) || $actualCommit !== $job->sha || ! $sameApplication) {
                        $job->update(['state' => 'unconfirmed', 'result' => [...$job->result,
                            'observedAt' => now()->toIso8601String(),
                            'error' => 'Coolify bevestigt de aangevraagde commit of applicatie niet.']]);
                        $count++;

                        continue;
                    }
                }
                if ($state === 'succeeded' && ! StackMove::where('application_id', $app->id)->whereNotIn('state', ['planned', 'completed', 'cancelled'])->exists()) {
                    try {
                        app(StackRouting::class)->apply($app);
                    } catch (\Throwable) {
                        $job->update(['result' => [...$job->result, 'routingError' => 'Deployment geslaagd; domeinroute niet bevestigd. Controleer centrale routering en deploy opnieuw.']]);
                    }
                }
                $observedImages = $state === 'succeeded' && $app->provider_uuid
                    ? app(StackVolumes::class)->observedImages(ManagedServer::findOrFail($app->server_id), $app->provider_uuid) : null;
                $job->update(['state' => $state, 'result' => [...$job->result, 'status' => $remote['status'] ?? 'unknown', 'observedAt' => now()->toIso8601String(),
                    'observedImages' => $observedImages, ...($state === 'succeeded' ? ['confirmedCommit' => $actualCommit] : [])]]);
                $count++;
            } catch (\Throwable) {
                $job->update(['result' => [...($job->result ?? []), 'pollError' => 'Actuele deploymentstatus niet bereikbaar.', 'checkedAt' => now()->toIso8601String()]]);
            }
        }

        return $count;
    }

    private function deploymentInApplicationHistory(Application $app, array $deployment): bool
    {
        $history = $this->client->request('GET', '/deployments/applications/'.$this->client->id($app->provider_uuid));

        return collect($history['deployments'] ?? [])->contains(fn ($record) => is_array($record)
            && ($record['deployment_uuid'] ?? null) === $deployment['deployment_uuid']
            && ($record['commit'] ?? null) === ($deployment['commit'] ?? null)
            && ($record['status'] ?? null) === 'finished');
    }

    /**
     * @param  list<string>  $secrets
     * @return list<array{message: string, level: string, timestamp: ?string}>
     */
    public function readableDeploymentLogs(mixed $logs, array $secrets): array
    {
        if (is_string($logs)) {
            $decoded = json_decode($logs, true);
            if (is_array($decoded)) {
                $logs = $decoded;
            } elseif (preg_match('/^\s*[\[{]/', $logs) && ! preg_match('/^\s*\[[A-Z][A-Z0-9 _-]{0,31}\]/i', $logs)) {
                return [];
            } else {
                $logs = [['output' => $logs]];
            }
        }
        if (! is_array($logs) || ! array_is_list($logs)) {
            return [];
        }

        $entries = [];
        $remaining = 65536;
        foreach (array_reverse($logs) as $row) {
            if (! is_array($row) || ! empty($row['hidden']) || ! is_string($row['output'] ?? null)) {
                continue;
            }
            $message = $this->cleanLog($row['output'], $secrets);
            if (trim($message) === '') {
                continue;
            }
            $level = ($row['type'] ?? '') === 'stderr' || preg_match('/\b(?:error|fatal|failed)\b/i', $message) ? 'error'
                : (preg_match('/\b(?:warning|warn)\b/i', $message) ? 'warning' : 'info');
            $timestamp = $row['timestamp'] ?? null;
            $timestamp = is_string($timestamp) && preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d{1,6})?(?:Z|[+-]\d{2}:\d{2})$/D', $timestamp) ? $timestamp : null;
            $message = mb_substr($message, -min($remaining, 16384));
            $entries[] = ['message' => $message, 'level' => $level, 'timestamp' => $timestamp];
            $remaining -= mb_strlen($message);
            if ($remaining <= 0 || count($entries) >= 500) {
                break;
            }
        }

        return array_reverse($entries);
    }

    /**
     * @return list<array{message: string, level: string, timestamp: ?string}>
     */
    public function deploymentLogEntries(Application $app, Deployment $job): array
    {
        $secrets = $this->logSecrets($app);

        if (! empty($job->result['deployment'])) {
            $this->client->assertOrigin($job->result);
            $deployment = $this->client->request('GET', '/deployments/'.$this->client->id($job->result['deployment']), allowMissing: true);
            $entries = $this->readableDeploymentLogs($deployment['logs'] ?? null, $secrets);
            if ($entries !== []) {
                return $entries;
            }
        }

        $error = $job->result['error'] ?? null;

        return $this->readableDeploymentLogs([
            ['output' => $error ?? 'Nog geen providerlog beschikbaar.', 'type' => $error === null ? 'stdout' : 'stderr'],
        ], $secrets);
    }

    public function containerLog(Application $app, string $text): string
    {
        return mb_substr($this->cleanLog($text, $this->logSecrets($app)), -65536);
    }

    private function cleanLog(string $text, array $secrets): string
    {
        $text = preg_replace('/\x1b\[[0-?]*[ -\/]*[@-~]|[\x00-\x08\x0B-\x1F\x7F]/', '', $text) ?? '';

        return str_replace($secrets, '[afgeschermd]', $text);
    }

    private function logSecrets(Application $app): array
    {
        $config = $app->provider_data;
        $secrets = array_values(array_filter([
            $config['repositoryToken'] ?? null,
            ...array_values(array_filter($config['environment'] ?? [], fn ($key) => preg_match('/PASSWORD|PASSWD|TOKEN|SECRET|KEY|DATABASE_URL/i', (string) $key), ARRAY_FILTER_USE_KEY)),
            ...array_values($config['composeSecrets'] ?? []),
            $this->client->settings()['token'],
        ], fn ($value) => is_string($value) && $value !== ''));
        usort($secrets, fn (string $left, string $right) => strlen($right) <=> strlen($left));

        return $secrets;
    }

    public function refreshStatuses(): int
    {
        if (! $this->client->settings()['enabled']) {
            return 0;
        }
        try {
            $remote = $this->client->request('GET', '/applications');
        } catch (\Throwable) {
            $remote = [];
        }
        $byId = collect(is_array($remote) ? $remote : [])->keyBy('uuid');
        $count = 0;
        foreach (Application::where('engine', 'coolify')->whereNotNull('provider_uuid')->get() as $app) {
            if ($app->isDirectStack()) {
                try {
                    $value = $this->remote($app);
                } catch (\Throwable) {
                    continue;
                }
            } else {
                $value = $byId->get($app->provider_uuid);
                if (! is_array($value) || ($value['description'] ?? '') !== 'Olympra managed '.$app->id
                    || ($value['destination']['server']['uuid'] ?? '') !== ManagedServer::find($app->server_id)?->coolify['uuid']
                    || ($app->provider_data['origin'] ?? '') !== $this->client->origin()) {
                    continue;
                }
            }
            DB::transaction(function () use ($app, $value): void {
                $current = Application::query()->lockForUpdate()->find($app->id);
                if (! $current || $current->provider_uuid !== $app->provider_uuid || $current->server_id !== $app->server_id
                    || ($current->provider_data['origin'] ?? null) !== ($app->provider_data['origin'] ?? null)) {
                    return;
                }
                $current->update(['provider_data' => [...$current->provider_data, 'status' => is_string($value['status'] ?? null) ? substr($value['status'], 0, 80) : 'unknown', 'statusObservedAt' => now()->toIso8601String()]]);
            });
            if ($app->isDirectStack() && str_starts_with($value['status'] ?? '', 'running')
                && ! str_contains($value['status'], 'unhealthy') && StackRoute::where('application_id', $app->id)->where('state', 'pending')->where('sequence', 0)->exists()) {
                try {
                    app(StackRouting::class)->apply($app, firstPublication: true);
                } catch (\Throwable) {
                    // Route failures must not prevent status updates for the other stacks.
                }
            }
            $count++;
        }

        return $count;
    }
}
