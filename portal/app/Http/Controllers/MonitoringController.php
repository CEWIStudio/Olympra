<?php

namespace App\Http\Controllers;

use App\Models\AuditEvent;
use App\Models\KumaMonitor;
use App\Models\ManagedServer;
use App\Models\Setting;
use App\Models\VmProvision;
use App\Services\KumaMonitoring;
use App\Services\KumaSocket;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class MonitoringController extends Controller
{
    private function admin(Request $request): void
    {
        abort_unless($request->user()->role === 'admin', 403);
    }

    public function dashboard(Request $request, KumaMonitoring $kuma): JsonResponse
    {
        return response()->json($kuma->dashboard($request->user(), $request->boolean('summary')))->header('Cache-Control', 'no-store');
    }

    public function settings(Request $request, KumaMonitoring $kuma): JsonResponse
    {
        $this->admin($request);
        $config = $kuma->settings();

        return response()->json(['enabled' => (bool) $config['enabled'], 'autoRegister' => (bool) $config['autoRegister'], 'connected' => (bool) $config['controlToken'],
            'vmServerIds' => VmProvision::where('state', 'succeeded')->whereNotNull('server_id')->pluck('server_id')
                ->merge(ManagedServer::whereNotNull('external_vmid')->whereNull('retiring_at')->pluck('id'))->unique()->values(),
            'monitors' => KumaMonitor::with('server')->orderBy('name')->get()->map(fn ($monitor) => ['id' => $monitor->id, 'name' => $monitor->displayName(), 'type' => $monitor->type, 'serverId' => $monitor->server_id, 'applicationId' => $monitor->application_id, 'groups' => $monitor->groups ?? [], 'present' => $monitor->present]),
            'servers' => ManagedServer::orderBy('name')->get()->map(fn ($server) => ['id' => $server->id, 'name' => $server->displayName(), 'isHub' => $server->isHub(), 'registrationState' => $server->kuma_registration_state, 'monitorId' => $server->kuma_monitor_id]),
            'dashboard' => $kuma->dashboard($request->user())]);
    }

    public function save(Request $request): JsonResponse
    {
        $this->admin($request);
        $data = $request->validate(['enabled' => 'required|boolean', 'autoRegister' => 'required|boolean']);
        DB::transaction(function () use ($data): void {
            $settings = Setting::query()->lockForUpdate()->find(1)?->value ?? Setting::current();
            Setting::saveCurrent([...$settings, 'kuma' => [...($settings['kuma'] ?? []), ...$data]]);
        });
        AuditEvent::record($request->user()->subject, 'kuma.settings.updated');

        return response()->json(['ok' => true]);
    }

    public function connect(Request $request, KumaSocket $socket): JsonResponse
    {
        $this->admin($request);
        abort_unless($request->isSecure(), 422, 'Gebruik HTTPS om Kuma te koppelen.');
        $data = $request->validate(['username' => 'required|string|max:100', 'password' => 'required|string|max:256', 'token' => ['nullable', 'regex:/^[0-9]{6}$/D']]);
        try {
            $socket->open();
            $result = $socket->call('login', [['username' => $data['username'], 'password' => $data['password'], 'token' => $data['token'] ?? '']]);
            abort_if(! empty($result['tokenRequired']), 422, 'Vul ook de eenmalige Kuma-2FA-code in.');
            abort_unless(($result['ok'] ?? false) === true && is_string($result['token'] ?? null) && strlen($result['token']) <= 16384, 422, 'Kuma-login is niet geslaagd. Controleer de Kuma-inloggegevens.');
            $socket->awaitMonitorList();
            DB::transaction(function () use ($result): void {
                $settings = Setting::query()->lockForUpdate()->find(1)?->value ?? Setting::current();
                Setting::saveCurrent([...$settings, 'kuma' => [...($settings['kuma'] ?? []), 'controlToken' => $result['token'], 'enabled' => true]]);
            });
            app(KumaMonitoring::class)->ingest($socket);
        } finally {
            $socket->close();
        }
        AuditEvent::record($request->user()->subject, 'kuma.connected');

        return response()->json(['ok' => true]);
    }

    public function collect(Request $request, KumaMonitoring $kuma): JsonResponse
    {
        $this->admin($request);
        $kuma->poll();

        return response()->json($kuma->dashboard($request->user()));
    }

    public function assign(Request $request, int $id): JsonResponse
    {
        $this->admin($request);
        $data = $request->validate(['serverId' => 'present|nullable|uuid|exists:managed_servers,id', 'groups' => 'present|array|max:100', 'groups.*' => 'required|string|distinct|exists:local_groups,name']);
        $monitor = KumaMonitor::findOrFail($id);
        abort_if($monitor->application_id !== null, 422, 'Deze monitor volgt automatisch de stacktoegang.');
        $monitor->update(['server_id' => $data['serverId'], 'groups' => $data['groups']]);
        AuditEvent::record($request->user()->subject, 'kuma.monitor.assigned', (string) $id);

        return response()->json(['ok' => true]);
    }

    public function register(Request $request, string $id, KumaMonitoring $kuma): JsonResponse
    {
        $this->admin($request);
        $server = ManagedServer::findOrFail($id);
        abort_unless($server->isHub() || $server->external_vmid !== null
            || VmProvision::where('server_id', $id)->where('state', 'succeeded')->exists(), 422, 'Deze VM is niet succesvol in Olympra geregistreerd.');
        $config = $kuma->settings();
        abort_unless($config['enabled'] && $config['controlToken'], 422, 'Koppel eerst Kuma.');
        DB::transaction(function () use ($server): void {
            $current = ManagedServer::whereKey($server->id)->lockForUpdate()->firstOrFail();
            abort_if($current->retiring_at, 409, 'Deze VM wordt verwijderd.');
            $current->update(['kuma_registration_state' => 'queued']);
        });
        AuditEvent::record($request->user()->subject, 'kuma.monitor.queued', $id);

        return response()->json(['state' => 'queued'], 202);
    }
}
