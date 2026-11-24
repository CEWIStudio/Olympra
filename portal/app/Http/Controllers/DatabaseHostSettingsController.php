<?php

namespace App\Http\Controllers;

use App\Models\AuditEvent;
use App\Models\ManagedServer;
use App\Models\Setting;
use App\Models\TestDatabaseAccess;
use App\Models\User;
use App\Models\VmProvision;
use App\Services\TestDatabaseAccessService;
use App\Services\TestDatabaseHost;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class DatabaseHostSettingsController extends Controller
{
    public function show(Request $request): JsonResponse
    {
        abort_unless($request->user()->isSuperUser(), 403);
        $configuration = Setting::current();
        $settings = $configuration['databaseHostSetup'] ?? [];
        $ids = VmProvision::where('state', 'succeeded')
            ->where('cluster_key', hash('sha256', $configuration['proxmox']['url'] ?? ''))
            ->whereNotNull('server_id')->get()->filter(fn (VmProvision $row) => $row->isTestDatabaseHost())->pluck('server_id');
        $hosts = ManagedServer::whereKey($ids)->where('database_host', true)->whereNull('retiring_at')
            ->orderBy('name')->get(['id', 'name', 'host']);

        return response()->json(['hostId' => $settings['hostId'] ?? null, 'url' => $settings['url'] ?? '',
            'checked' => $settings['checked'] ?? false, 'routeConfirmed' => $settings['routeConfirmed'] ?? false,
            'defaultQuota' => $settings['defaultQuota'] ?? 1,
            'hosts' => $hosts->map(fn ($row) => [...$row->only(['id', 'name', 'host']), 'lanUrl' => TestDatabaseHost::lanUrl($row->host)])]);
    }

    public function save(Request $request, TestDatabaseHost $host): JsonResponse
    {
        abort_unless($request->user()->isSuperUser(), 403);
        $data = $request->validate([
            'hostId' => 'required|uuid',
            'url' => ['nullable', 'string', 'max:255', 'url:https', 'regex:~\Ahttps://[a-zA-Z0-9](?:[a-zA-Z0-9.-]*[a-zA-Z0-9])?(?::[0-9]{1,5})?/?\z~'],
            'routeConfirmed' => 'sometimes|boolean',
            'defaultQuota' => 'sometimes|integer|min:1|max:10',
        ]);
        abort_if(! empty($data['url']) && parse_url($data['url']) === false, 422, 'Vul een geldige HTTPS-URL in.');
        Cache::lock('test-database-setup', 120)->block(5, function () use ($data, $host): void {
            DB::transaction(function () use ($data, $host): void {
                $configuration = Setting::query()->lockForUpdate()->find(1)?->value ?? Setting::current();
                $previous = $configuration['databaseHostSetup'] ?? [];
                $host->provision($configuration, $data['hostId']);
                abort_if(TestDatabaseAccess::where('host_id', '!=', $data['hostId'])->exists(), 409, 'Deze installatie heeft nog gebruikersgegevens op de vorige databasehost.');
                $url = rtrim($data['url'] ?? '', '/');
                $availableUrl = $url ?: TestDatabaseHost::lanUrl(ManagedServer::findOrFail($data['hostId'])->host);
                $configuration['databaseHostSetup'] = ['hostId' => $data['hostId'], 'url' => $url,
                    'defaultQuota' => (int) ($data['defaultQuota'] ?? $previous['defaultQuota'] ?? 1),
                    'checked' => $data['hostId'] === ($previous['hostId'] ?? null) && ! empty($previous['checked'])
                        && (empty($previous['url']) === ($url === '')),
                    'routeConfirmed' => $availableUrl !== '' && (bool) ($data['routeConfirmed'] ?? false)];
                Setting::saveCurrent($configuration);
            });
        });
        AuditEvent::record($request->user()->subject, 'settings.database_host.updated', $data['hostId']);

        return response()->json(['ok' => true]);
    }

    public function test(Request $request, TestDatabaseHost $host): JsonResponse
    {
        abort_unless($request->user()->isSuperUser(), 403);
        Cache::lock('test-database-setup', 120)->block(5, function () use ($host): void {
            $configuration = Setting::current();
            $id = $configuration['databaseHostSetup']['hostId'] ?? '';
            $host->verify($configuration, $id);
            DB::transaction(function () use ($id): void {
                $current = Setting::query()->lockForUpdate()->findOrFail(1)->value;
                abort_unless(($current['databaseHostSetup']['hostId'] ?? null) === $id, 409);
                $current['databaseHostSetup']['checked'] = true;
                Setting::saveCurrent($current);
            });
        });

        return response()->json(['ok' => true, 'host' => 'PostgreSQL en pgAdmin zijn bereikbaar op de databasehost.']);
    }

    public function access(Request $request, User $user, TestDatabaseAccessService $access): JsonResponse
    {
        abort_unless($request->user()->isSuperUser(), 403);
        $data = $request->validate(['quota' => 'required|integer|min:0|max:10']);
        $access->change($user, (int) $data['quota']);
        AuditEvent::record($request->user()->subject, 'database.test.access.updated', (string) $user->id);

        return response()->json(['ok' => true]);
    }
}
