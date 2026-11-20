<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class SystemSettingsController extends Controller
{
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
