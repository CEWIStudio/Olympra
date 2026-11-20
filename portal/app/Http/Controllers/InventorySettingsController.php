<?php

namespace App\Http\Controllers;

use App\Models\AuditEvent;
use App\Models\Setting;
use App\Services\InventoryCollection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class InventorySettingsController extends Controller
{
    public function show(Request $request, InventoryCollection $inventory): JsonResponse
    {
        abort_unless($request->user()->role === 'admin', 403);

        return response()->json([...$inventory->settings(), 'collector' => Cache::get('inventory:collector')]);
    }

    public function save(Request $request): JsonResponse
    {
        abort_unless($request->user()->role === 'admin', 403);
        $data = $request->validate(['enabled' => 'required|boolean', 'intervalMinutes' => 'required|integer|min:1|max:1440']);
        DB::transaction(function () use ($data): void {
            $stored = Setting::whereKey(1)->lockForUpdate()->first()?->value ?? Setting::current();
            Setting::saveCurrent([...$stored, 'inventory' => $data]);
        });
        AuditEvent::record($request->user()->subject, 'inventory.settings.saved');

        return response()->json(['ok' => true]);
    }
}
