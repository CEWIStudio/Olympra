<?php

namespace App\Services;

use App\Models\Application;
use App\Models\Deployment;
use App\Models\ManagedServer;
use App\Models\StackMove;
use App\Models\StackRoute;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpException;

class StackMover
{
    public function __construct(private CoolifyClient $client, private CoolifyIntegration $integration, private StackVolumes $volumes) {}

    public function fingerprint(Application $app): string
    {
        $data = $app->provider_data;
        unset($data['migration'], $data['status'], $data['statusObservedAt']);

        return hash('sha256', json_encode([$app->server_id, $app->provider_uuid, $data], JSON_THROW_ON_ERROR));
    }

    private function environments(Application $app, array $safety): array
    {
        $variables = $this->client->request('GET', '/applications/'.$this->client->id($app->provider_uuid).'/envs');
        abort_unless(is_array($variables) && count($variables) <= 200, 422, 'Te veel omgevingsvariabelen voor deze verhuisworkflow.');
        $result = [];
        $managed = $this->integration->repositoryEnvironment($app, $safety);
        foreach ($variables as $variable) {
            if (! empty($variable['is_preview'])) {
                continue;
            }
            $key = $variable['key'] ?? '';
            abort_unless(is_string($key) && preg_match('/^[A-Za-z_][A-Za-z0-9_]{0,99}$/D', $key), 422, 'Onbekende omgevingsvariabele.');
            if (str_starts_with($key, 'COOLIFY_')) {
                continue;
            }
            $shadow = $managed[$key] ?? null;
            $value = ! empty($variable['is_shown_once']) ? $shadow : ($variable['value'] ?? $shadow);
            abort_unless(is_string($value) && strlen($value) <= 8192, 422, 'Een secret is niet beschikbaar voor overdracht. Sla die eerst opnieuw op via Olympra.');
            $result[] = ['key' => $key, 'value' => $value, 'is_literal' => (bool) ($variable['is_literal'] ?? true), 'is_preview' => false, 'is_shown_once' => true, 'is_runtime' => true,
                'is_buildtime' => str_starts_with($key, 'OLYMPRA_') || in_array($key, ['COMPOSE_PROFILES', 'AGENTOS_ORIGIN'], true)];
        }

        return $result;
    }

    public function plan(Application $app, ManagedServer $target, User $actor): StackMove
    {
        abort_if($app->isDirectStack() || ! empty($app->provider_data['deleting']), 422, 'Verhuizen is beschikbaar voor actieve repositorystacks.');
        abort_unless($actor->isSuperUser() && $app->engine === 'coolify' && $app->provider_uuid && $app->server_id !== $target->id, 403);
        abort_unless(($app->provider_data['resources'] ?? null) === ($app->provider_data['submittedResources'] ?? null), 409, 'Deploy gewijzigde resourcegrenzen eerst voordat je een verhuisplan maakt.');
        app(StackRouting::class)->assertMoveEdge($app, $target);
        $remote = $this->integration->remote($app);
        $this->integration->assertServer($target);
        abort_if(Deployment::where('application_id', $app->id)->whereIn('state', ['queued', 'running', 'submitted'])->exists(), 409, 'Wacht tot de stacktaken klaar zijn.');
        abort_if(StackMove::where('application_id', $app->id)->whereNotIn('state', ['planned', 'completed', 'cancelled'])->exists(), 409, 'Er bestaat een niet-afgeronde verhuizing. Controleer en herstel die eerst.');
        $this->assertDestinationAvailable($app, $target);
        $sha = Deployment::where('application_id', $app->id)->where('action', 'deploy')->where('state', 'succeeded')->latest()->value('sha');
        abort_unless(is_string($sha) && preg_match('/^[a-f0-9]{40}$/D', $sha), 422, 'Er is nog geen bevestigde succesvolle repositorydeployment om over te zetten.');
        abort_unless(($remote['git_commit_sha'] ?? '') === $sha, 409, 'De huidige providerconfiguratie wijkt af van de laatste succesvolle commit. Herstel eerst een bevestigde deployment.');
        $safety = app(StackSafety::class)->verify($app, $sha);
        $snapshot = $this->volumes->inspect(ManagedServer::findOrFail($app->server_id), $app->provider_uuid);
        $capabilities = $this->volumes->capabilities($target);
        abort_unless(($snapshot['free'] ?? 0) > 5368709120, 422, 'De bron heeft minimaal 5 GiB vrije archiefruimte nodig.');
        abort_unless(($capabilities['free'] ?? 0) > $snapshot['bytes'] * 2 + 1073741824 && ($capabilities['dockerFree'] ?? 0) > $snapshot['bytes'] + 1073741824, 422, 'Onvoldoende vrije schijfruimte op de doelserver voor archief, volumes en reserve.');
        $environment = $this->environments($app, $safety);
        $move = StackMove::create(['application_id' => $app->id, 'source_id' => $app->server_id, 'target_id' => $target->id, 'target_port' => $app->port, 'user_id' => $actor->id, 'state' => 'planned',
            'plan' => ['origin' => $this->client->origin(), 'fingerprint' => $this->fingerprint($app), 'sourceUuid' => $app->provider_uuid,
                'routeExposure' => app(StackRouting::class)->moveExposure($app, $target),
                'routeDomain' => StackRoute::find($app->id)?->domain,
                'sourceHost' => ManagedServer::findOrFail($app->server_id)->host, 'targetHost' => $target->host,
                'sha' => $sha, 'config' => $app->provider_data, 'environment' => $environment, 'volumes' => $snapshot,
                'automatic' => $app->auto_deploy, 'safety' => $safety, 'expiresAt' => now()->addMinutes(15)->toIso8601String()]]);

        return $move;
    }

    public function run(StackMove $move): void
    {
        $app = Application::findOrFail($move->application_id);
        $source = ManagedServer::findOrFail($move->source_id);
        $target = ManagedServer::findOrFail($move->target_id);
        $plan = $move->plan;
        $this->client->assertOrigin($plan);
        abort_unless($source->host === $plan['sourceHost'] && $target->host === $plan['targetHost'] && $this->fingerprint($app) === $plan['fingerprint'], 409, 'Het verhuisplan is verouderd.');
        app(StackRouting::class)->assertMoveEdge($app, $target);
        $remote = $this->integration->remote($app);
        abort_unless(($remote['git_commit_sha'] ?? '') === $plan['sha'], 409, 'De broncommit is na het verhuisplan gewijzigd.');
        $this->integration->assertServer($target);
        $this->assertDestinationAvailable($app, $target);
        $config = $plan['config'];
        $move->update(['state' => 'preparing_target']);
        $destination = $this->client->request('POST', '/servers/'.$this->client->id($target->coolify['uuid']).'/destinations', [
            'name' => $app->slug, 'network' => 'olympra-move-'.str_replace('-', '', $move->id), 'type' => 'standalone']);
        $plan['targetDestination'] = $this->client->id($destination['uuid'] ?? null);
        $move->update(['plan' => $plan, 'state' => 'creating_target']);
        $remote = $this->client->request('POST', '/applications/private-deploy-key', [
            'name' => $app->slug, 'description' => 'Olympra managed '.$app->id, 'server_uuid' => $target->coolify['uuid'],
            'project_uuid' => $target->coolify['project'], 'environment_name' => 'production', 'destination_uuid' => $plan['targetDestination'], 'private_key_uuid' => $config['key'],
            'git_repository' => GitLab::forApplication($app)->project($app->project)['ssh_url_to_repo'],
            'git_branch' => $config['branch'], 'git_commit_sha' => $plan['sha'], 'build_pack' => $config['buildPack'],
            'dockerfile_location' => $config['path'], 'docker_compose_location' => $config['path'], 'ports_exposes' => (string) $app->container_port,
            'ports_mappings' => $app->port.':'.$app->container_port, 'is_auto_deploy_enabled' => false, 'instant_deploy' => false,
            'is_preview_deployments_enabled' => false, 'is_force_https_enabled' => false, 'is_git_submodules_enabled' => false,
            ...app(StackResources::class)->native($app),
        ]);
        $plan['targetUuid'] = $this->client->id($remote['uuid'] ?? null);
        $move->update(['plan' => $plan, 'state' => 'configuring_target']);
        if (! empty($config['agentosDashboard'])) {
            $this->integration->ensureAgentosVolume($app, $plan['targetUuid']);
        }
        if ($plan['environment']) {
            $this->client->request('PATCH', '/applications/'.$plan['targetUuid'].'/envs/bulk', ['data' => $plan['environment']]);
        }
        $move->update(['state' => 'stopping_source']);
        $app->update(['auto_deploy' => false]);
        $this->integration->action($app, 'stop');
        $move->update(['state' => 'copying_volumes']);
        for ($attempt = 0; $attempt < 5; $attempt++) {
            $current = $this->volumes->inspect($source, $plan['sourceUuid']);
            if (empty($current['running'])) {
                break;
            }
            if ($attempt < 4) {
                sleep(2);
            }
        }
        abort_unless(empty($current['running']) && array_column($current['volumes'], 'name') === array_column($plan['volumes']['volumes'], 'name'), 409, 'Bron is nog actief of de volumes zijn gewijzigd. Controleer de bron; niets wordt overschreven.');
        $transfer = $this->volumes->transfer($source, $target, $plan['sourceUuid'], $plan['targetUuid'], $move->id);
        $move->update(['state' => 'starting_target', 'result' => ['transfer' => $transfer]]);
        $deployment = $this->client->request('POST', '/deploy', ['uuid' => $plan['targetUuid']]);
        $plan['deployment'] = $this->client->id($deployment['deployments'][0]['deployment_uuid'] ?? null);
        $move->update(['state' => 'awaiting_verification', 'plan' => $plan]);
    }

    private function assertDestinationAvailable(Application $app, ManagedServer $target): void
    {
        abort_if(Application::where('server_id', $target->id)->where(fn ($query) => $query
            ->where('port', $app->port)->orWhere('slug', $app->slug))->exists(), 409, 'De stacknaam of hostpoort is op de doelserver al gereserveerd.');
    }

    public function finish(StackMove $move, User $actor): void
    {
        abort_unless($actor->isSuperUser() && in_array($move->state, ['awaiting_verification', 'finalizing_route'], true), 403);
        $plan = $move->plan;
        $this->client->assertOrigin($plan);
        $target = ManagedServer::findOrFail($move->target_id);
        abort_unless(ManagedServer::findOrFail($move->source_id)->host === ($plan['sourceHost'] ?? '') && $target->host === ($plan['targetHost'] ?? ''), 409, 'Een verhuisadres is gewijzigd; bevestig eerst de oorspronkelijke hostidentiteiten.');
        $app = Application::findOrFail($move->application_id);
        abort_unless($app->server_id === $move->source_id && $app->provider_uuid === $plan['sourceUuid'], 409, 'De oorspronkelijke stackkoppeling is gewijzigd.');
        $this->assertDestinationAvailable($app, $target);
        $deployment = $this->client->request('GET', '/deployments/'.$this->client->id($plan['deployment']));
        abort_unless(($deployment['status'] ?? '') === 'finished' && ($deployment['deployment_uuid'] ?? '') === $plan['deployment'], 409, 'De deployment op de doelserver is nog niet succesvol afgerond.');
        abort_if(isset($deployment['commit']) && $deployment['commit'] !== $plan['sha'], 409, 'De doeldeployment bevestigt een andere commit dan het verhuisplan.');
        $remote = $this->client->request('GET', '/applications/'.$this->client->id($plan['targetUuid']));
        abort_unless(($remote['description'] ?? '') === 'Olympra managed '.$move->application_id
            && ($remote['destination']['server']['uuid'] ?? '') === $target->coolify['uuid']
            && str_starts_with($remote['status'] ?? '', 'running') && ! str_contains($remote['status'], 'unhealthy'), 409, 'Controleer eerst de doelstack; status of identiteit is niet bevestigd.');
        $routing = app(StackRouting::class);
        $exposure = $routing->moveExposure($app, $target);
        if (array_key_exists('routeExposure', $plan)) {
            abort_unless($plan['routeExposure'] === $exposure && ($plan['routeDomain'] ?? null) === StackRoute::find($app->id)?->domain, 409, 'Het domein of de bereikbaarheid wijkt af van het verhuisplan.');
        } else {
            abort_if($exposure === 'external' && $routing->internalTest(ManagedServer::findOrFail($move->source_id)), 409, 'Dit oude plan bevat geen goedgekeurde externe publicatie.');
        }
        $images = $this->volumes->observedImages($target, $plan['targetUuid']);
        $routing->apply($app, $target, $move);
        DB::transaction(function () use ($move, $plan, $actor, $remote, $images): void {
            $app = Application::query()->lockForUpdate()->findOrFail($move->application_id);
            abort_unless($app->server_id === $move->source_id && $app->provider_uuid === $plan['sourceUuid'], 409, 'De oorspronkelijke stackkoppeling is gewijzigd.');
            if ($payload = $move->plan['routeCutover']['payload'] ?? null) {
                $route = StackRoute::query()->lockForUpdate()->find($app->id);
                abort_unless($route?->state === 'configured'
                    && $route->sequence === $payload['sequence'] && $route->domain === $payload['domain']
                    && $route->applied_host === $payload['host'] && $route->exposure === $payload['exposure']
                    && $route->applied_exposure === $payload['exposure'], 409, 'De bevestigde route is gewijzigd voordat de stackkoppeling kon worden omgezet.');
            }
            $data = $app->provider_data;
            $data['destination'] = $plan['targetDestination'];
            $data['verifiedSha'] = $plan['sha'];
            $data['migration'] = null;
            $data['status'] = substr($remote['status'], 0, 80);
            $data['statusObservedAt'] = now()->toIso8601String();
            $app->update(['server_id' => $move->target_id, 'provider_uuid' => $plan['targetUuid'], 'provider_data' => $data, 'auto_deploy' => $plan['automatic']]);
            Deployment::create(['application_id' => $app->id, 'server_id' => $move->target_id, 'user_id' => $actor->id,
                'action' => 'deploy', 'sha' => $plan['sha'], 'state' => 'succeeded',
                'result' => ['provider' => 'coolify', 'deployment' => $plan['deployment'], 'moveId' => $move->id,
                    'declaredImages' => $plan['safety']['images'] ?? [], 'observedImages' => $images, 'observedAt' => $data['statusObservedAt']]]);
            $move->update(['state' => 'completed', 'result' => [...($move->result ?? []), 'completedAt' => now()->toIso8601String(), 'oldStackRetained' => true]]);
        });
    }

    public function recover(StackMove $move, User $actor): void
    {
        abort_unless($actor->isSuperUser() && in_array($move->state, ['failed', 'awaiting_verification', 'finalizing_route', 'recovering_source', 'verifying_source'], true), 403);
        $plan = $move->plan;
        $this->client->assertOrigin($plan);
        $source = ManagedServer::findOrFail($move->source_id);
        $target = ManagedServer::findOrFail($move->target_id);
        abort_unless($source->host === ($plan['sourceHost'] ?? '') && $target->host === ($plan['targetHost'] ?? ''), 409, 'Een verhuisadres is gewijzigd; bevestig eerst de oorspronkelijke hostidentiteiten.');
        $app = Application::findOrFail($move->application_id);
        abort_unless($app->server_id === $move->source_id && $app->provider_uuid === $plan['sourceUuid'], 409, 'De bronkoppeling is gewijzigd.');
        if ($move->state !== 'verifying_source') {
            $move->update(['state' => 'recovering_source']);
        }
        if (! empty($plan['targetUuid'])) {
            $targetUuid = $this->client->id($plan['targetUuid']);
            if ($move->state !== 'verifying_source') {
                try {
                    $this->client->request('POST', '/applications/'.$targetUuid.'/stop', ['docker_cleanup' => false]);
                } catch (HttpException $error) {
                    if ($error->getStatusCode() !== 502) {
                        throw $error;
                    }
                    // The stop may have succeeded even though Coolify returned no usable response.
                }
            }
            $snapshot = $this->volumes->inspect($target, $targetUuid);
            abort_unless(($snapshot['running'] ?? null) === 0, 409, 'De doelstack is nog niet bevestigd gestopt. Controleer het doel voordat je verdergaat.');
        }
        $sourceSnapshot = $this->volumes->inspect($source, $plan['sourceUuid']);
        $running = $sourceSnapshot['running'] ?? null;
        abort_unless(is_int($running) && $running >= 0, 502, 'De containerstatus van de bron kon niet worden vastgesteld.');
        if ($running === 0 && empty($move->result['sourceRestartRequested'])) {
            $this->integration->action($app, 'start');
            $move->update(['state' => 'verifying_source', 'result' => [...($move->result ?? []), 'sourceRestartRequested' => true]]);

            return;
        }
        if ($running === 0 || ($this->integration->remote($app)['status'] ?? null) !== 'running:healthy') {
            $move->update(['state' => 'verifying_source']);

            return;
        }
        $move->update(['state' => 'verifying_source']);
        app(StackRouting::class)->apply($app, $source, $move, restoreSource: true);
        DB::transaction(function () use ($move, $plan): void {
            $app = Application::query()->lockForUpdate()->findOrFail($move->application_id);
            $app->update(['provider_data' => [...$app->provider_data, 'migration' => null], 'auto_deploy' => $plan['automatic']]);
            $result = $move->result ?? [];
            unset($result['error']);
            $move->update(['state' => 'cancelled', 'result' => [...$result, 'sourceVerifiedAt' => now()->toIso8601String(), 'targetDataRetained' => true]]);
        });
    }
}
