<?php

namespace App\Http\Controllers;

use App\Jobs\MoveCoolifyStack;
use App\Models\Application;
use App\Models\AuditEvent;
use App\Models\ManagedServer;
use App\Models\StackMove;
use App\Services\CoolifyClient;
use App\Services\StackMover;
use App\Services\StackReservations;
use App\Services\StackRouting;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class StackMoveController extends Controller
{
    private function admin(Request $request): void
    {
        abort_unless($request->user()->isSuperUser(), 403);
    }

    private function shape(StackMove $move): array
    {
        $plan = $move->plan;
        $routing = app(StackRouting::class);
        $stack = Application::findOrFail($move->application_id);
        $target = ManagedServer::findOrFail($move->target_id);

        return ['id' => $move->id, 'state' => $move->state, 'source' => ManagedServer::findOrFail($move->source_id)->name,
            'target' => $target->name, 'sha' => $plan['sha'], 'routeExposure' => $plan['routeExposure'] ?? null, 'routeDomain' => $plan['routeDomain'] ?? null,
            'volumes' => array_map(fn ($volume) => ['name' => $volume['suffix'], 'bytes' => $volume['bytes']], $plan['volumes']['volumes']),
            'environmentKeys' => array_column($plan['environment'], 'key'), 'result' => $move->result,
            'targetUrl' => 'http://'.$target->host.':'.$move->target_port,
            'firewall' => $routing->shape($stack) ? ['source' => $routing->settings($routing->edgeFor($target->coolify['environment'] ?? 'test'))['host'],
                'destination' => $plan['targetHost'] ?? $target->host, 'port' => $move->target_port] : null,
            'expiresAt' => $plan['expiresAt']];
    }

    public function plan(Request $request, string $id, StackMover $mover): JsonResponse
    {
        $this->admin($request);
        $data = $request->validate(['targetId' => 'required|uuid']);
        $app = Application::where('engine', 'coolify')->findOrFail($id);
        $move = $mover->plan($app, ManagedServer::findOrFail($data['targetId']), $request->user());
        AuditEvent::record($request->user()->subject, 'stack.move.planned', $move->id);

        return response()->json($this->shape($move));
    }

    public function show(Request $request, string $id, CoolifyClient $client): JsonResponse
    {
        $this->admin($request);
        $move = StackMove::findOrFail($id);
        $data = $this->shape($move);
        if (! empty($move->plan['deployment'])) {
            try {
                $client->assertOrigin($move->plan);
                $deployment = $client->request('GET', '/deployments/'.$client->id($move->plan['deployment']));
                $data['deploymentStatus'] = is_string($deployment['status'] ?? null) ? substr($deployment['status'], 0, 80) : 'unknown';
            } catch (\Throwable) {
                $data['deploymentStatus'] = 'unknown';
            }
        }

        return response()->json($data);
    }

    public function logs(Request $request, string $id, CoolifyClient $client): JsonResponse
    {
        $this->admin($request);
        $move = StackMove::findOrFail($id);
        $client->assertOrigin($move->plan);
        abort_unless(! empty($move->plan['deployment']), 422, 'Er is nog geen doeldeployment gestart.');
        $data = $client->request('GET', '/deployments/'.$client->id($move->plan['deployment']));
        $logs = $data['logs'] ?? 'Nog geen deploymentlog beschikbaar.';

        return response()->json(['logs' => mb_substr(is_string($logs) ? $logs : json_encode($logs, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE), -65536)])->header('Cache-Control', 'no-store');
    }

    public function queue(Request $request, string $id, StackMover $mover): JsonResponse
    {
        $this->admin($request);
        $request->validate(['confirm' => 'required|accepted', 'downtimeAccepted' => 'required|accepted']);
        $reservation = Cache::lock('stack-reservation', 10);
        abort_unless($reservation->get(), 409, 'Er wordt al een hostpoort gereserveerd. Probeer opnieuw.');
        try {
            $move = DB::transaction(function () use ($id, $request, $mover): StackMove {
                $move = StackMove::query()->lockForUpdate()->findOrFail($id);
                $app = Application::query()->lockForUpdate()->findOrFail($move->application_id);
                abort_if(! empty($app->provider_data['deleting']), 409, 'Deze stack wordt verwijderd.');
                abort_unless($move->state === 'planned' && Carbon::parse($move->plan['expiresAt'])->isFuture() && $mover->fingerprint($app) === $move->plan['fingerprint'], 409, 'Het verhuisplan is verlopen of gewijzigd. Maak een nieuw plan.');
                foreach ([$move->source_id, $move->target_id] as $serverId) {
                    $server = ManagedServer::findOrFail($serverId);
                    abort_unless(! $server->retiring_at && ($server->coolify['state'] ?? '') === 'ready', 409, 'Een server is gewijzigd. Maak een nieuw verhuisplan.');
                }
                app(StackReservations::class)->assertFree($move->target_id, $move->target_port, $move->id);
                abort_if(! empty($app->provider_data['migration']), 409, 'Er loopt al een verhuizing.');
                $app->update(['provider_data' => [...$app->provider_data, 'migration' => $move->id], 'auto_deploy' => false]);
                $move->update(['state' => 'queued', 'user_id' => $request->user()->id]);
                MoveCoolifyStack::dispatch($move->id)->onQueue('provisioning')->afterCommit();

                return $move;
            });
        } finally {
            $reservation->release();
        }
        AuditEvent::record($request->user()->subject, 'stack.move.queued', $move->id);

        return response()->json($this->shape($move), 202);
    }

    public function finish(Request $request, string $id, StackMover $mover): JsonResponse
    {
        $this->admin($request);
        $request->validate(['confirm' => 'required|accepted', 'applicationChecked' => 'required|accepted']);
        $move = StackMove::findOrFail($id);
        if (($move->plan['routeExposure'] ?? null) === 'external') {
            $request->validate(['publish' => 'required|accepted']);
        }
        Cache::lock('stack-move-finalize:'.$id, 1900)->block(2, fn () => $mover->finish($move->fresh(), $request->user()));
        AuditEvent::record($request->user()->subject, 'stack.move.completed', $move->id);

        return response()->json($this->shape($move->fresh()));
    }

    public function recover(Request $request, string $id, StackMover $mover): JsonResponse
    {
        $this->admin($request);
        $request->validate(['confirm' => 'required|accepted', 'discardTargetChanges' => 'required|accepted']);
        $move = StackMove::findOrFail($id);
        Cache::lock('stack-move-finalize:'.$id, 1900)->block(2, fn () => $mover->recover($move->fresh(), $request->user()));
        $move->refresh();
        $verified = $move->state === 'cancelled';
        AuditEvent::record($request->user()->subject, $verified ? 'stack.move.source_recovery.verified' : 'stack.move.source_recovery.pending', $move->id);

        return response()->json($this->shape($move), $verified ? 200 : 202);
    }
}
