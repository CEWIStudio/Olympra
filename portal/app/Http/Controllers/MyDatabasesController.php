<?php

namespace App\Http\Controllers;

use App\Models\Application;
use App\Models\AuditEvent;
use App\Models\ManagedServer;
use App\Models\Setting;
use App\Models\TestDatabaseAccess;
use App\Services\StackCatalog;
use App\Services\TestDatabaseAccessService;
use App\Services\TestDatabaseHost;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class MyDatabasesController extends Controller
{
    public function show(Request $request, StackCatalog $catalog): JsonResponse
    {
        $access = TestDatabaseAccess::find($request->user()->id);
        if (! $request->user()->is_active) {
            return response()->json(['enabled' => false])->header('Cache-Control', 'no-store');
        }

        $setup = Setting::current()['databaseHostSetup'] ?? [];
        $host = ManagedServer::find($setup['hostId'] ?? '');
        $defaultQuota = TestDatabaseAccessService::selfServiceQuota($setup, $host);
        $quota = TestDatabaseAccessService::accessQuota($request->user(), $access, $defaultQuota);
        $canCreate = $defaultQuota > 0 && $quota > 0 && (! $access || $access->host_id === $host->id);
        $stacks = Application::where('engine', 'coolify')->where('user_id', $request->user()->id)->orderBy('slug')->get();
        $servers = ManagedServer::whereIn('id', $stacks->pluck('server_id')->unique())->get()->keyBy('id');
        $readers = $access?->credentials['stackReaders'] ?? [];
        $canGrant = $request->user()->isSuperUser() && $access?->enabled;
        $stackDatabases = $stacks->flatMap(function (Application $stack) use ($catalog, $servers, $readers, $canGrant) {
            $server = $servers->get($stack->server_id);
            return collect($catalog->connections($stack))->map(fn (array $connection) => [
                ...$connection, 'stackId' => $stack->id, 'stackName' => $stack->slug,
                'serverName' => $server?->name, 'environment' => $server?->coolify['environment'] ?? null,
                'canGrantReader' => $canGrant && ($connection['mode'] ?? '') === 'central'
                    && ($connection['engine'] ?? '') === 'pgsql' && ($connection['state'] ?? '') === 'ready',
                'readerReady' => $canGrant && ! empty($readers[$stack->id]['ready'])
                    && ($readers[$stack->id]['database'] ?? null) === ($connection['database'] ?? null),
            ]);
        })->values();
        if (! $access?->enabled) {
            return response()->json(['enabled' => false, 'canCreate' => $canCreate, 'quota' => $quota, 'stackDatabases' => $stackDatabases])->header('Cache-Control', 'no-store');
        }
        $credentials = $access->credentials;
        return response()->json(['enabled' => true, 'quota' => $quota ?: $access->quota, 'canCreate' => $canCreate,
            'stackDatabases' => $stackDatabases,
            'pgadminUrl' => TestDatabaseHost::pgAdminUrl($setup, ManagedServer::find($access->host_id)),
            'pgadminUser' => $credentials['pgadmin'], 'pgadminPassword' => isset($credentials['pendingPgadminPassword']) ? null : $credentials['pgadminPassword'],
            'databases' => collect($credentials['databases'])->map(fn ($db) => [
                'label' => $db['label'], 'name' => $db['name'], 'ready' => $db['ready'],
                'username' => $db['ready'] ? $db['name'].'_login' : null,
                'password' => $db['ready'] ? $db['password'] : null,
                'appUsername' => $db['ready'] ? $db['name'].'_app' : null,
                'appPassword' => $db['ready'] ? $db['appPassword'] : null,
            ])->values(),
        ])->header('Cache-Control', 'no-store');
    }

    public function create(Request $request, TestDatabaseAccessService $access): JsonResponse
    {
        $data = $request->validate(['label' => 'required|string|max:80']);
        $access->create($request->user(), $data['label']);
        AuditEvent::record($request->user()->subject, 'database.test.created');

        return response()->json(['ok' => true], 201);
    }

    public function activatePgAdmin(Request $request, TestDatabaseAccessService $access): JsonResponse
    {
        $access->activatePgAdmin($request->user());
        AuditEvent::record($request->user()->subject, 'database.test.pgadmin.activated');

        return response()->json(['ok' => true]);
    }

    public function grantStackReader(Request $request, TestDatabaseAccessService $access): JsonResponse
    {
        $input = $request->validate(['stackId' => 'required|uuid']);
        $access->grantStackReader($request->user(), $input['stackId']);
        AuditEvent::record($request->user()->subject, 'database.stack.reader.granted', $input['stackId']);

        return response()->json(['ok' => true]);
    }

    public function resetPgAdmin(Request $request, TestDatabaseAccessService $access): JsonResponse
    {
        $access->resetPgAdmin($request->user());
        AuditEvent::record($request->user()->subject, 'database.test.pgadmin.password.reset');

        return response()->json(['ok' => true]);
    }
}
