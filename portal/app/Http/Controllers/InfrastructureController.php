<?php

namespace App\Http\Controllers;

use App\Jobs\RunInfrastructure;
use App\Models\AuditEvent;
use App\Models\InfrastructureRun;
use App\Models\ManagedServer;
use App\Models\ManagementRun;
use App\Models\VmProvision;
use App\Services\OpenTofuConfiguration;
use App\Services\OpenTofuRunner;
use App\Services\VmRetirement;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class InfrastructureController extends Controller
{
    private function provision(Request $request, string $serverId): ?VmProvision
    {
        abort_unless(ManagedServer::findOrFail($serverId)->manageableBy($request->user()), 403);

        return VmProvision::where('server_id', $serverId)->where('state', 'succeeded')->first();
    }

    public function show(Request $request, string $id): JsonResponse
    {
        $server = ManagedServer::findOrFail($id);
        abort_unless($server->manageableBy($request->user()) || ($server->retiring_at && $request->user()->isSuperUser()), 403);
        $provision = VmProvision::where('server_id', $id)->where('state', 'succeeded')->first();
        $managed = ($provision?->plan['engine'] ?? '') === 'opentofu';
        $desired = $managed ? $provision->plan['infrastructure'] : null;

        return response()->json(['managed' => $managed, 'version' => OpenTofuConfiguration::VERSION,
            'canRetire' => $request->user()->isSuperUser() && app(VmRetirement::class)->eligible($server, $provision),
            'retiring' => (bool) $server->retiring_at,
            'desired' => $desired ? array_intersect_key($desired, array_flip(['cores', 'memory', 'diskGiB', 'started', 'node', 'vmid'])) : null,
            'runs' => $provision ? InfrastructureRun::where('provision_id', $provision->id)->latest()->limit(15)->get()->map(fn ($run) => [
                'id' => $run->id, 'state' => $run->state, 'summary' => $run->summary, 'error' => $run->error,
                'expires' => $run->expires_at?->toIso8601String(), 'created' => $run->created_at->toIso8601String(),
            ]) : []]);
    }

    private function retirementTarget(Request $request, string $id, VmRetirement $retirement): array
    {
        abort_unless($request->user()->isSuperUser(), 403);
        $server = ManagedServer::findOrFail($id);
        $provision = VmProvision::where('server_id', $id)->where('state', 'succeeded')->first();
        abort_unless($retirement->eligible($server, $provision), 409, 'Voor deze server ontbreekt een oorspronkelijke Olympra-uitrolregistratie.');

        return [$server, $provision];
    }

    public function retirement(Request $request, string $id, VmRetirement $retirement): JsonResponse
    {
        [$server, $provision] = $this->retirementTarget($request, $id, $retirement);

        return response()->json($retirement->preview($server, $provision))->header('Cache-Control', 'no-store');
    }

    public function retire(Request $request, string $id, VmRetirement $retirement): JsonResponse
    {
        [$server, $provision] = $this->retirementTarget($request, $id, $retirement);
        $data = $request->validate(['mode' => 'required|in:delete,cleanup,cancel', 'confirmation' => 'required|string|max:12']);

        return response()->json($retirement->retire($server, $provision, $request->user(), $data['mode'], $data['confirmation']));
    }

    public function plan(Request $request, string $id, OpenTofuRunner $runner): JsonResponse
    {
        $provision = $this->provision($request, $id);
        abort_unless($provision && ($provision->plan['engine'] ?? '') === 'opentofu', 409, 'Deze bestaande VM is niet door OpenTofu aangemaakt. Er vindt geen automatische overname plaats.');
        $data = $request->validate(['cores' => 'required|integer|min:1|max:32', 'memory' => 'required|integer|min:1024|max:131072',
            'diskGiB' => 'required|integer|min:8|max:2048', 'started' => 'required|boolean']);
        abort_unless((int) $data['diskGiB'] >= $provision->plan['infrastructure']['diskGiB'], 422, 'Een systeemschijf mag niet worden verkleind.');
        $runner->assertOwnership($provision);
        $run = DB::transaction(function () use ($provision, $request, $data): InfrastructureRun {
            $row = VmProvision::whereKey($provision->id)->lockForUpdate()->firstOrFail();
            abort_unless(ManagedServer::findOrFail($row->server_id)->manageableBy($request->user()), 403);
            abort_if(InfrastructureRun::where('provision_id', $row->id)->whereIn('state', ['planning', 'queued', 'applying'])->exists(), 409, 'Er loopt al een infrastructuurtaak voor deze VM.');
            abort_if(ManagementRun::where('server_id', $row->server_id)->whereIn('state', ['queued', 'running'])->exists(), 409, 'Wacht tot het Ansible-beheer is afgerond.');
            InfrastructureRun::where('provision_id', $row->id)->where('state', 'ready')->update(['state' => 'superseded']);
            $desired = [...$row->plan['infrastructure'], 'cores' => (int) $data['cores'], 'memory' => (int) $data['memory'], 'diskGiB' => (int) $data['diskGiB'], 'started' => (bool) $data['started']];
            $run = InfrastructureRun::create(['provision_id' => $row->id, 'user_id' => $request->user()->id, 'state' => 'planning', 'desired' => $desired]);
            RunInfrastructure::dispatch($run->id, false)->onQueue('provisioning')->afterCommit();
            AuditEvent::record($request->user()->subject, 'infrastructure.plan.queued', $row->server_id);

            return $run;
        });

        return response()->json(['id' => $run->id], 202);
    }

    public function apply(Request $request, string $id, string $runId, OpenTofuRunner $runner): JsonResponse
    {
        $provision = $this->provision($request, $id);
        abort_unless($provision && ($provision->plan['engine'] ?? '') === 'opentofu', 409);
        $request->validate(['confirm' => 'required|accepted']);
        DB::transaction(function () use ($provision, $request, $runId, $runner): void {
            $row = VmProvision::whereKey($provision->id)->lockForUpdate()->firstOrFail();
            $run = InfrastructureRun::where('provision_id', $row->id)->whereKey($runId)->lockForUpdate()->firstOrFail();
            abort_unless(ManagedServer::findOrFail($row->server_id)->manageableBy($request->user()), 403);
            abort_unless($run->state === 'ready' && $run->expires_at?->isFuture() && $run->plan_hash && hash_equals($run->connection_key, $runner->connectionKey()), 409, 'Dit plan is verlopen, vervangen of de Proxmox-koppeling is gewijzigd. Maak een nieuw plan.');
            abort_if(ManagementRun::where('server_id', $row->server_id)->whereIn('state', ['queued', 'running'])->exists(), 409, 'Wacht tot het Ansible-beheer is afgerond.');
            $run->update(['state' => 'queued', 'user_id' => $request->user()->id]);
            RunInfrastructure::dispatch($run->id, true)->onQueue('provisioning')->afterCommit();
            AuditEvent::record($request->user()->subject, 'infrastructure.apply.queued', $row->server_id);
        });

        return response()->json(['id' => $runId, 'state' => 'queued'], 202);
    }
}
