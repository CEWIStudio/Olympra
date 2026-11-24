<?php

namespace App\Http\Controllers;

use App\Models\AuditEvent;
use App\Models\Setting;
use App\Models\TestDatabaseAccess;
use App\Services\TestDatabaseAccessService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class MyDatabasesController extends Controller
{
    public function show(Request $request): JsonResponse
    {
        $access = TestDatabaseAccess::find($request->user()->id);
        if (! $access?->enabled || ! $request->user()->is_active) {
            return response()->json(['enabled' => false])->header('Cache-Control', 'no-store');
        }

        $setup = Setting::current()['databaseHostSetup'] ?? [];
        $credentials = $access->credentials;
        return response()->json(['enabled' => true, 'quota' => $access->quota,
            'pgadminUrl' => ! empty($setup['routeConfirmed']) && ($setup['hostId'] ?? null) === $access->host_id ? $setup['url'] : '',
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

    public function resetPgAdmin(Request $request, TestDatabaseAccessService $access): JsonResponse
    {
        $access->resetPgAdmin($request->user());
        AuditEvent::record($request->user()->subject, 'database.test.pgadmin.password.reset');

        return response()->json(['ok' => true]);
    }
}
