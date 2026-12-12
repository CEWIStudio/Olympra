<?php

namespace App\Services;

use App\Models\Application;
use App\Models\Deployment;
use App\Models\ManagedServer;
use App\Models\StackMove;
use App\Models\User;
use Symfony\Component\Yaml\Yaml;

class ComposeImageRelease
{
    public function source(Application $app, User $actor, string $service): array
    {
        $server = $this->environment($app, $actor, 'test');
        $revision = $app->provider_data['serviceRevisions'][$service] ?? $app->provider_data['repositoryRevision'] ?? '';
        abort_unless(preg_match('/^[a-f0-9]{40}$/D', $revision)
            && collect($app->provider_data['images'] ?? [])->contains('service', $service),
            422, 'Deze Test-stack heeft geen vastgelegde commit voor de gekozen service.');
        $remote = app(CoolifyIntegration::class)->remote($app);
        abort_unless(str_starts_with($remote['status'] ?? '', 'running') && ! str_contains($remote['status'], 'unhealthy'),
            409, 'Controleer eerst of de Test-stack draait.');

        return app(StackVolumes::class)->releaseImage($server, $app->provider_uuid, $service, $revision);
    }

    public function target(Application $source, Application $target, User $actor, string $service): ManagedServer
    {
        $server = $this->environment($target, $actor, 'productie');
        abort_unless($source->slug === $target->slug && $source->user_id === $target->user_id, 409, 'Selecteer de bijbehorende Productie-stack.');
        abort_unless(collect($target->provider_data['images'] ?? [])->contains('service', $service), 422, 'De service ontbreekt op Productie.');

        return $server;
    }

    public function gitPreview(Application $app, User $actor, array $input): array
    {
        $this->environment($app, $actor, 'test');
        abort_unless(collect($app->provider_data['images'] ?? [])->contains('service', $input['service']), 422, 'Kies een service in de Test-stack.');
        abort_if(in_array('..', explode('/', $input['context']), true), 422, 'Kies een buildmap binnen de repository.');
        $saved = $app->provider_data['imageRepositories'][$input['service']] ?? [];
        if (preg_match('~^https://github\.com/([a-z0-9][a-z0-9-]*/[a-z0-9_][a-z0-9_.-]*?)(?:\.git)?/?$~iD', $input['repositoryUrl'], $match)) {
            $name = $match[1];
            $token = $input['repositoryToken'] ?? (($saved['name'] ?? null) === $name ? ($saved['token'] ?? null) : null);
            abort_unless(is_string($token) && preg_match('/^[A-Za-z0-9_]{1,512}$/D', $token), 422, 'Gebruik een GitHub-token met leestoegang tot de repository.');
            $repository = new GitHubRepository($name, $token);
            $project = $repository->project()['id'];
            $settings = ['provider' => 'github', 'name' => $name, 'token' => $token, 'project' => $project];
        } else {
            abort_if(! empty($input['repositoryToken']), 422, 'Gebruik voor GitLab de gekoppelde GitLab-accountgegevens.');
            $repository = GitLab::forUser($actor);
            $project = $repository->projectIdFromUrl($input['repositoryUrl']);
            $settings = ['provider' => 'gitlab', 'project' => $project, 'actor' => $actor->id];
        }
        $revision = $repository->commit($project, $input['branch']);
        $dockerfile = $this->verifyDockerfile($repository, $project, $input['context'], $revision);

        return ['repository' => [...$settings, 'url' => $input['repositoryUrl'], 'branch' => $input['branch'], 'context' => $input['context']],
            'preview' => ['revision' => $revision, 'dockerfile' => $dockerfile]];
    }

    public function updateTest(Application $app, User $actor, array $plan, string $jobId): array
    {
        $server = $this->environment($app, $actor, 'test');
        $config = $app->provider_data;
        $settings = $config['imageRepositories'][$plan['service']] ?? null;
        abort_unless(is_array($settings), 409, 'De Git-koppeling voor deze service ontbreekt.');
        $repository = $settings['provider'] === 'github' ? new GitHubRepository($settings['name'], $settings['token'])
            : GitLab::forUser(User::findOrFail($settings['actor']));
        $revision = $plan['revision'];
        abort_unless($repository->commit($settings['project'], $revision) === $revision, 409, 'Git bevestigt de geselecteerde commit niet.');
        $this->verifyDockerfile($repository, $settings['project'], $settings['context'], $revision);
        $this->verifyCompose($app, $plan);
        $build = app(Target::class)->run($server, [
            'action' => 'build-image', 'app' => 'release-'.substr(str_replace('-', '', $app->id), 0, 26),
            'sha' => $revision, 'context' => $settings['context'], 'releaseId' => $jobId,
            'archive' => base64_encode($repository->archive($settings['project'], $revision)),
        ]);
        $image = app(StackVolumes::class)->installBuiltImage($server, $app->provider_uuid, $revision, $build, $jobId);

        return $this->switchImage($app, [...$plan, 'imageId' => $image['imageId']], $image['image']);
    }

    private function verifyDockerfile(GitHubRepository|GitLab $repository, int $project, string $context, string $revision): string
    {
        abort_if(in_array('..', explode('/', $context), true), 422, 'Kies een buildmap binnen de repository.');
        $path = ($context === '.' ? '' : preg_replace('~^\./~', '', $context).'/').'Dockerfile';
        $content = $repository->file($project, $path, $revision);
        abort_unless(strlen($content) <= 131072 && ! str_contains($content, "\0"), 422, 'Ongeldig Dockerfile.');
        app(StackSafety::class)->assertDockerfileFrontend($content);

        return $path;
    }

    public function apply(Application $target, User $actor, array $plan, string $jobId): array
    {
        $source = Application::findOrFail($plan['source']);
        $targetServer = $this->target($source, $target, $actor, $plan['service']);
        $approved = $this->source($source, $actor, $plan['service']);
        abort_unless($approved['revision'] === $plan['revision'] && $approved['imageId'] === $plan['imageId'],
            409, 'De Test-release is gewijzigd. Controleer de nieuwe release opnieuw.');
        $sourceServer = ManagedServer::findOrFail($source->server_id);
        $this->verifyCompose($target, $plan);
        $image = app(StackVolumes::class)->transferReleaseImage($sourceServer, $targetServer, $source->provider_uuid, $target->provider_uuid,
            $plan['service'], $approved['revision'], $approved['imageId'], $jobId);

        return $this->switchImage($target, $plan, $image['image']);
    }

    public function registryTarget(Application $app, User $actor, string $service, string $reference): string
    {
        $server = ManagedServer::findOrFail($app->server_id);
        $environment = $server->coolify['environment'] ?? '';
        abort_unless(! $server->isHub() && in_array($environment, ['test', 'acceptatie', 'productie'], true), 409);
        $this->environment($app, $actor, $environment);
        abort_if(! empty($app->provider_data['migration']) || ! empty($app->provider_data['deleting']), 409, 'De stack is in onderhoud.');
        $raw = $app->provider_data['compose'] ?? '';
        $compose = Yaml::parse($raw, Yaml::PARSE_EXCEPTION_ON_ALIAS);
        abort_unless(($compose['services'][$service]['image'] ?? null) === $reference, 409, 'Het image in Compose is ondertussen gewijzigd.');

        return hash('sha256', $raw);
    }

    /**
     * @param  array{service: string, previousReference: string, reference: string, digests: list<string>, tag: string, targetComposeHash: string}  $plan
     */
    public function applyRegistry(Application $app, User $actor, array $plan): array
    {
        abort_unless($this->registryTarget($app, $actor, $plan['service'], $plan['previousReference']) === $plan['targetComposeHash'],
            409, 'De Compose-configuratie is ondertussen gewijzigd.');

        return $this->switchImage($app, $plan, $plan['reference'], true);
    }

    private function verifyCompose(Application $app, array $plan, bool $checkRemote = true): string
    {
        $app->refresh();
        $compose = $app->provider_data['compose'];
        abort_unless(hash_equals($plan['targetComposeHash'], hash('sha256', $compose)), 409, 'De Compose-configuratie is gewijzigd.');
        if ($checkRemote) {
            abort_unless(trim(app(CoolifyIntegration::class)->remote($app)['docker_compose_raw'] ?? '') === $compose, 409, 'De Compose in Coolify wijkt af.');
        }

        return $compose;
    }

    private function switchImage(Application $target, array $plan, string $image, bool $registry = false): array
    {
        $previous = $this->verifyCompose($target, $plan, ! $registry);
        $coolify = app(CoolifyClient::class);
        $integration = app(CoolifyIntegration::class);
        $compose = Yaml::parse($previous, Yaml::PARSE_EXCEPTION_ON_ALIAS);
        abort_unless(is_string($compose['services'][$plan['service']]['image'] ?? null), 422, 'De service heeft geen image.');
        $compose['services'][$plan['service']]['image'] = $image;
        $compose['services'][$plan['service']]['pull_policy'] = $registry ? 'missing' : 'never';
        $raw = trim(Yaml::dump($compose, 15, 2));
        $path = '/services/'.$coolify->id($target->provider_uuid);
        $remote = $registry ? trim($integration->remote($target)['docker_compose_raw'] ?? '') : $previous;
        abort_unless($remote === $previous || $remote === $raw, 409, 'De Compose in Coolify wijkt af.');
        if ($remote !== $raw) {
            try {
                $coolify->request('PATCH', $path, ['docker_compose_raw' => base64_encode($raw), 'instant_deploy' => false]);
            } catch (\Throwable $error) {
                if (! $registry || trim($integration->remote($target)['docker_compose_raw'] ?? '') !== $raw) {
                    throw $error;
                }
            }
            abort_unless(trim($integration->remote($target)['docker_compose_raw'] ?? '') === $raw, 502, 'Coolify heeft de nieuwe Compose niet bevestigd.');
        }
        $current = $target->fresh()->provider_data;
        abort_unless($current['compose'] === $previous, 409, 'De stack is tijdens de uitrol gewijzigd.');
        $current['compose'] = $raw;
        foreach ($current['images'] as &$row) {
            if ($row['service'] === $plan['service']) {
                $row['reference'] = $image;
            }
        }
        unset($row);
        if ($registry) {
            unset($current['serviceRevisions'][$plan['service']], $current['repositoryRevision']);
        }
        $target->update(['provider_data' => $current]);
        $integration->action($target, 'restart');

        return [...$plan, 'reference' => $image, 'submittedAt' => now()->toIso8601String(),
            'message' => 'Coolify heeft de uitrol ontvangen. Olympra controleert het draaiende image.'];
    }

    private function environment(Application $app, User $actor, string $environment): ManagedServer
    {
        $server = ManagedServer::findOrFail($app->server_id);
        abort_unless($actor->isSuperUser() && $app->manageableBy($actor) && $app->engine === 'coolify'
            && $app->isDirectStack() && $app->provider_uuid && ! $server->retiring_at
            && ($server->coolify['state'] ?? '') === 'ready' && ($server->coolify['environment'] ?? '') === $environment, 409,
            'Kies een beschikbare Compose-stack op de juiste omgeving.');
        abort_if(StackMove::where('application_id', $app->id)->whereNotIn('state', ['planned', 'completed', 'cancelled'])->exists(),
            409, 'Wacht tot de stackverhuizing klaar is.');

        return $server;
    }

    public function confirm(Application $app, Deployment $job): bool
    {
        $data = $job->result;
        try {
            $server = ManagedServer::findOrFail($app->server_id);
            $remote = app(CoolifyIntegration::class)->remote($app);
            abort_unless(str_starts_with($remote['status'] ?? '', 'running') && ! str_contains($remote['status'], 'unhealthy'), 409);
            if ($job->action === 'registry-image') {
                $images = app(StackVolumes::class)->observedImages($server, $app->provider_uuid) ?? [];
                $replicas = array_filter($images, fn (array $image): bool => $image['service'] === $data['service']);
                abort_if($replicas === [], 409);
                foreach ($replicas as $replica) {
                    abort_unless($replica['reference'] === $data['reference'] && array_filter($replica['repoDigests'] ?? [],
                        fn (string $reference): bool => in_array(explode('@', $reference, 2)[1] ?? '', $data['digests'], true)), 409);
                }
                $job->update(['state' => 'succeeded', 'result' => [...$data, 'message' => 'De gekozen registry-digest draait.',
                    'observedAt' => now()->toIso8601String()]]);

                return true;
            }
            $result = app(StackVolumes::class)->releaseImage($server, $app->provider_uuid, $data['service'], $data['revision']);
            abort_unless($result['imageId'] === $data['imageId'] && ($result['references'] ?? []) === [$data['reference']], 409);
        } catch (\Throwable) {
            if ($job->updated_at->gt(now()->subMinutes(5))) {
                return false;
            }
            $job->update(['state' => 'unconfirmed', 'result' => [...$data, 'error' => 'Het draaiende image is niet bevestigd.']]);

            return true;
        }
        $config = $app->fresh()->provider_data;
        $config['serviceRevisions'][$data['service']] = $data['revision'];
        $app->update(['provider_data' => $config]);
        $job->update(['state' => 'succeeded', 'result' => [...$data, 'confirmedCommit' => $data['revision'],
            'message' => $job->action === 'promote-image' ? 'Productie draait exact het geteste image.' : 'Het gebouwde Git-image draait op Test.',
            'observedAt' => now()->toIso8601String()]]);

        return true;
    }
}
