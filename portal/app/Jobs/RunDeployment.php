<?php

namespace App\Jobs;

use App\Models\Application;
use App\Models\AuditEvent;
use App\Models\Deployment;
use App\Models\ManagedServer;
use App\Models\StackMove;
use App\Models\User;
use App\Services\ComposeImageRelease;
use App\Services\CoolifyIntegration;
use App\Services\GitLab;
use App\Services\Identity;
use App\Services\InventoryCollection;
use App\Services\LocalProfileHost;
use App\Services\Target;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

class RunDeployment implements ShouldQueue
{
    use Queueable;

    public int $timeout = 850;

    public int $tries = 1;

    public function __construct(public string $deploymentId) {}

    public function handle(Target $target, Identity $identity): void
    {
        $job = Deployment::findOrFail($this->deploymentId);
        $lock = Cache::lock('server:'.$job->server_id, 900);
        $locked = $lock->get();
        if ($job->automatic && $job->state === 'queued' && (! $locked ||
            Deployment::where('application_id', $job->application_id)->where('state', 'submitted')->exists())) {
            if ($locked) {
                $lock->release();
            }
            if ($job->created_at->lt(now()->subMinutes(30))) {
                $job->update(['state' => 'failed', 'result' => ['error' => 'Deploymenthost bleef bezet.']]);
            } else {
                self::dispatch($job->id)->delay(now()->addSeconds(20));
            }

            return;
        }
        if (! $locked) {
            $job->update(['state' => 'failed', 'result' => ['error' => 'Server heeft al een actieve taak.']]);

            return;
        }
        try {
            $job->refresh();
            if ($job->state !== 'queued') {
                return;
            }
            $job->update(['state' => 'running']);
            $server = ManagedServer::findOrFail($job->server_id);
            abort_if($server->retiring_at, 409, 'Deze VM wordt verwijderd.');
            abort_if($server->external_vmid !== null && ($job->action !== 'inventory' || ! $server->external_inventory),
                403, 'Voor deze bestaande VM is alleen expliciet ingeschakelde inventarisatie beschikbaar.');
            abort_if($job->action !== 'inventory' && $server->isHub(), 403, 'De Olympra-hub is geen deploymentdoel.');
            if ($job->background_inventory) {
                abort_unless($job->action === 'inventory' && $job->user_id === null, 403, 'Ongeldige systeemtaak.');
                if (! app(InventoryCollection::class)->settings()['enabled']) {
                    $job->update(['state' => 'cancelled', 'result' => ['message' => 'Achtergrondinventarisatie is uitgeschakeld.']]);

                    return;
                }
                $actorSubject = 'system:inventory';
            } else {
                $user = User::findOrFail($job->user_id);
                $identity->refresh($user, true);
                $candidate = $job->application_id ? Application::find($job->application_id) : null;
                $allowed = $job->action === 'inventory' ? $server->inventoryableBy($user)
                    : ($candidate?->engine === 'coolify' ? $candidate->manageableBy($user) : $server->manageableBy($user));
                abort_unless($allowed, 403);
                $actorSubject = $user->subject;
            }
            if ($job->action === 'inventory') {
                $server->update(['snapshot' => $target->run($server, ['action' => 'inventory'])]);
                $result = ['observedAt' => now()->toIso8601String()];
            } else {
                $app = Application::findOrFail($job->application_id);
                abort_unless($app->server_id === $server->id, 403);
                abort_if($app->engine === 'coolify' && StackMove::where('application_id', $app->id)->whereNotIn('state', ['planned', 'completed', 'cancelled'])->exists(), 409, 'De stack wordt verhuisd.');
                abort_unless($app->engine === 'coolify' ? $app->manageableBy($user) : ($app->user_id === $user->id || $user->isSuperUser()), 403);
                abort_if($app->isDirectStack() && $job->automatic, 403);
                if (in_array($job->action, ['promote-image', 'git-test-image', 'registry-image'], true)) {
                    abort_unless($app->isDirectStack() && $user->isSuperUser(), 403);
                    $release = app(ComposeImageRelease::class);
                    $result = match ($job->action) {
                        'promote-image' => $release->apply($app, $user, $job->result, $job->id),
                        'git-test-image' => $release->updateTest($app, $user, $job->result, $job->id),
                        'registry-image' => $release->applyRegistry($app, $user, $job->result),
                    };
                    $job->update(['state' => 'submitted', 'result' => $result]);
                    AuditEvent::record($actorSubject, 'stack.image.release.submitted', $job->id);

                    return;
                }
                if ($app->engine === 'coolify' && str_starts_with($job->action, 'coolify:')) {
                    $result = app(CoolifyIntegration::class)->action($app, substr($job->action, 8));
                    $job->update(['state' => 'succeeded', 'result' => $result]);
                    AuditEvent::record($actorSubject, 'coolify.action.accepted', $job->id);

                    return;
                }
                abort_unless($job->action === 'deploy', 422);
                if ($app->isDirectStack()) {
                    abort_unless(User::find($app->user_id)?->is_active, 403);
                    $result = app(CoolifyIntegration::class)->deployDirect($app);
                    $job->update(['state' => 'succeeded', 'result' => $result]);
                    AuditEvent::record($actorSubject, 'coolify.action.accepted', $job->id);

                    return;
                }
                if ($job->automatic) {
                    if ($app->engine === 'coolify') {
                        $config = $app->provider_data;
                        abort_unless(($config['repositoryProvider'] ?? null) === 'github' && $app->auto_branch === $config['branch']
                            && ! isset($config['promotionSource']) && empty($config['migration']) && $app->webhook_secret_hash, 403);
                    }
                    $delivery = $job->webhook_delivery ?? $job->sha;
                    abort_unless($app->auto_deploy && $job->webhook_key === hash('sha256', $app->id.'|'.$app->webhook_secret_hash.'|'.$delivery), 403);
                }
                $gitlab = GitLab::forApplication($app);
                abort_unless($gitlab->commit($app->project, $job->sha) === $job->sha, 409);
                if ($job->automatic && $gitlab->commit($app->project, $app->auto_branch) !== $job->sha) {
                    $job->update(['state' => 'superseded', 'result' => ['message' => 'Branch heeft inmiddels een nieuwere commit.']]);

                    return;
                }
                if (! empty($app->provider_data['localProfile']) || isset($job->result['previous'])) {
                    abort_unless(($job->result['providerId'] ?? null) === $app->provider_uuid && ! $job->automatic
                        && $gitlab->commit($app->project, $app->provider_data['branch']) === $job->sha, 409, 'Controleer het lokale profiel en de commit opnieuw.');
                    app(CoolifyIntegration::class)->remote($app);
                    $host = app(LocalProfileHost::class);
                    if ($job->result['buildRequired'] ?? false) {
                        $host->build($app, $job->sha, $job->result['previous'], $gitlab->archive($app->project, $job->sha));
                        $app->refresh();
                        abort_unless($app->server_id === $job->server_id && $app->provider_uuid === $job->result['providerId']
                            && GitLab::forApplication($app)->commit($app->project, $app->provider_data['branch']) === $job->sha,
                            409, 'De stack of branch is tijdens de bouw gewijzigd. Controleer opnieuw.');
                        app(CoolifyIntegration::class)->remote($app);
                    }
                    $result = $host->deploy($app, $job->sha, $job->result['previous']);
                } else {
                    $result = $app->engine === 'coolify' ? app(CoolifyIntegration::class)->deploy($app, $job->sha)
                        : $target->run($server, ['action' => 'deploy', 'app' => $app->slug, 'sha' => $job->sha,
                            'port' => $app->port, 'containerPort' => $app->container_port, 'archive' => base64_encode($gitlab->archive($app->project, $job->sha))]);
                }
            }
            $job->update(['state' => ($result['provider'] ?? '') === 'coolify' ? 'submitted' : 'succeeded', 'result' => $result]);
            AuditEvent::record($actorSubject, 'job.succeeded', $job->id);
        } catch (\Throwable $error) {
            $message = $error instanceof HttpExceptionInterface && $error->getMessage() !== '' ? mb_substr($error->getMessage(), 0, 500)
                : ($job->action === 'inventory'
                    ? 'De SSH-inventarisatie kon niet worden opgehaald. Controleer de verbinding en de Olympra-targethelper.'
                    : 'Controleer actuele rechten, verbinding, GitLab-toegang, Dockerfile en targetstatus. Geen automatische rollback.');
            $job->update(['state' => 'failed', 'result' => [...($job->action === 'registry-image' ? $job->result : []), 'error' => $message]]);
            AuditEvent::record($job->background_inventory ? 'system:inventory' : (string) $job->user_id, 'job.failed', $job->id);
        } finally {
            $lock->release();
        }
    }

    public function failed(?\Throwable $exception): void
    {
        $job = Deployment::find($this->deploymentId);
        $job?->update(['state' => 'interrupted', 'result' => [
            ...($job->action === 'registry-image' ? $job->result : []),
            'error' => 'Worker gestopt of timeout bereikt. Controleer target.',
        ]]);
    }
}
