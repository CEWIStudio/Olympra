<?php

namespace App\Http\Controllers;

use App\Jobs\RunDeployment;
use App\Models\Application;
use App\Models\AuditEvent;
use App\Models\Deployment;
use App\Models\ManagedServer;
use App\Models\User;
use App\Services\GitLab;
use App\Services\Identity;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class AutoDeployController extends Controller
{
    public function configure(Request $request, string $id): JsonResponse
    {
        $app = Application::findOrFail($id);
        abort_if($app->isDirectStack(), 404);
        abort_unless($app->engine === 'coolify' ? $app->manageableBy($request->user()) : ($app->user_id === $request->user()->id || $request->user()->isSuperUser()), 404);
        abort_if(isset($app->provider_data['promotionSource']), 422, 'Rol een bevestigde commit uit via de gekoppelde Test-stack.');
        abort_if(($app->provider_data['repositoryProvider'] ?? null) === 'github', 422, 'Automatische GitHub-deployments worden nog niet ondersteund.');
        $server = ManagedServer::findOrFail($app->server_id);
        abort_unless($app->engine === 'coolify' ? $app->manageableBy($request->user()) : $server->manageableBy($request->user()), 403);
        $data = $request->validate(['enabled' => 'required|boolean', 'branch' => ['required_if:enabled,true', 'nullable', 'string', 'max:120', 'regex:/^[a-zA-Z0-9_][a-zA-Z0-9_.\/-]*$/D']]);
        abort_if($data['enabled'] && $app->engine === 'coolify', 422, 'Repository-updates voor Coolify-stacks worden handmatig bevestigd.');

        abort_if($data['enabled'] && $server->isHub(), 403, 'De Olympra-hub is geen deploymentdoel.');

        return Cache::lock('webhook-config:'.$app->id, 120)->block(5, function () use ($app, $request, $data): JsonResponse {
            $app->refresh();
            // Disable first: a failed external registration cannot leave an unintended active grant.
            $app->update(['auto_deploy' => false, 'webhook_secret_hash' => null]);
            if (! $data['enabled']) {
                AuditEvent::record($request->user()->subject, 'autodeploy.disabled', $app->id);

                return response()->json(['enabled' => false]);
            }
            $owner = User::findOrFail($app->user_id);
            abort_unless(str_starts_with($owner->subject, 'local:') || ($owner->managed_locally && $owner->local_login_enabled) || $owner->authentik_refresh_token, 422,
                'Meld de applicatie-eigenaar opnieuw aan via Authentik met de offline_access-scope.');
            app(Identity::class)->refresh($owner, true);
            abort_unless($app->engine === 'coolify' ? $app->manageableBy($owner) : ManagedServer::findOrFail($app->server_id)->deployableBy($owner), 403);
            $gitlab = GitLab::forUser($owner);
            $gitlab->commit($app->project, $data['branch']);
            $secret = Str::random(64);
            $url = route('gitlab.webhook', ['id' => $app->id]);
            $hookId = $gitlab->configureHook($app->project, $app->gitlab_hook_id, ['url' => $url, 'token' => $secret,
                'push_events' => true, 'push_events_branch_filter' => $data['branch'], 'enable_ssl_verification' => true,
                'tag_push_events' => false, 'merge_requests_events' => false]);
            $app->update(['auto_branch' => $data['branch'], 'webhook_secret_hash' => hash('sha256', $secret), 'gitlab_hook_id' => $hookId, 'auto_deploy' => true]);
            AuditEvent::record($request->user()->subject, 'autodeploy.enabled', $app->id);

            return response()->json(['enabled' => true, 'branch' => $app->auto_branch, 'url' => $url]);
        });
    }

    public function receive(Request $request, string $id): JsonResponse
    {
        abort_if(strlen($request->getContent()) > 1048576, 413);
        $app = Application::findOrFail($id);
        abort_if($app->isDirectStack(), 404);
        abort_if(ManagedServer::findOrFail($app->server_id)->isHub(), 403);
        $token = (string) $request->header('X-Gitlab-Token', '');
        abort_unless($app->auto_deploy && $app->webhook_secret_hash && strlen($token) <= 256 && hash_equals($app->webhook_secret_hash, hash('sha256', $token)), 403);
        abort_unless($request->header('X-Gitlab-Event') === 'Push Hook' && $request->input('object_kind') === 'push', 422);
        $data = $request->validate(['project_id' => 'required|integer', 'ref' => 'required|string|max:200', 'after' => ['required', 'regex:/^[a-f0-9]{40}$/D']]);
        abort_unless((int) $data['project_id'] === $app->project, 403);
        if ($data['ref'] !== 'refs/heads/'.$app->auto_branch || $data['after'] === str_repeat('0', 40)) {
            return response()->json(['ignored' => true]);
        }
        if ($app->engine === 'coolify') {
            return response()->json(['ignored' => true, 'manualConfirmationRequired' => true]);
        }
        $delivery = $request->header('webhook-id') ?? $request->header('Idempotency-Key');
        $event = $request->header('X-Gitlab-Event-UUID');
        $deliveryKey = is_string($delivery) && preg_match('/^[a-zA-Z0-9_-]{1,128}$/D', $delivery)
            ? hash('sha256', 'delivery|'.$delivery)
            : hash('sha256', 'push|'.(is_string($event) ? $event : '').'|'.$request->getContent());
        $key = hash('sha256', $app->id.'|'.$app->webhook_secret_hash.'|'.$deliveryKey);
        try {
            $job = DB::transaction(function () use ($app, $data, $key, $deliveryKey): Deployment {
                $job = Deployment::create(['server_id' => $app->server_id, 'application_id' => $app->id, 'user_id' => $app->user_id,
                    'action' => 'deploy', 'state' => 'queued', 'sha' => $data['after'], 'automatic' => true, 'webhook_key' => $key,
                    'webhook_delivery' => $deliveryKey]);
                RunDeployment::dispatch($job->id)->afterCommit();
                AuditEvent::record('gitlab:webhook', 'deployment.queued', $job->id);

                return $job;
            });
        } catch (UniqueConstraintViolationException) {
            return response()->json(['duplicate' => true]);
        }

        return response()->json(['id' => $job->id, 'sha' => $job->sha], 202);
    }
}
