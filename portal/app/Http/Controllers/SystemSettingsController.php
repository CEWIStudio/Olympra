<?php

namespace App\Http\Controllers;

use App\Models\AuditEvent;
use App\Models\Setting;
use App\Services\VmLayout;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class SystemSettingsController extends Controller
{
    public function vmPaths(Request $request, VmLayout $layout): JsonResponse
    {
        abort_unless($request->user()->isSuperUser(), 403);

        return response()->json($layout->settings());
    }

    public function saveVmPaths(Request $request, VmLayout $layout): JsonResponse
    {
        abort_unless($request->user()->isSuperUser(), 403);
        $data = $request->validate(['root' => 'required|string|max:64']);
        $root = $layout->validate($data['root']);
        DB::transaction(function () use ($root): void {
            $current = Setting::query()->lockForUpdate()->find(1)?->value ?? Setting::current();
            Setting::saveCurrent([...$current, 'vmLayout' => ['root' => $root]]);
        });
        AuditEvent::record($request->user()->subject, 'vm.paths.updated');

        return response()->json($layout->settings());
    }

    public function paths(Request $request): JsonResponse
    {
        abort_unless($request->user()->isSuperUser(), 403);
        $file = config('olympra.layout_file');
        $data = is_file($file) && ! is_link($file) && filesize($file) <= 8192 ? json_decode(file_get_contents($file), true) : null;
        abort_unless(is_array($data), 503, 'De installatie heeft nog geen padenregistratie. Voer het bijgewerkte installatiepakket uit.');
        $result = [];
        foreach (['root', 'application', 'storage', 'coolifyStorage', 'ssh', 'stacks'] as $key) {
            abort_unless(is_string($data[$key] ?? null) && str_starts_with($data[$key], '/') && ! preg_match('/[\x00-\x1f]/', $data[$key]), 503, 'Ongeldige padenregistratie.');
            $result[$key] = $data[$key];
        }
        $result['migrationRequired'] = $result['application'] !== $result['root'];

        return response()->json($result)->header('Cache-Control', 'no-store');
    }
}
