<?php

namespace App\Http\Controllers;

use App\Models\AuditEvent;
use App\Services\PlaybookPublisher;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

class PlaybookPublicationController extends Controller
{
    public function preview(Request $request, PlaybookPublisher $publisher): JsonResponse
    {
        $token = $this->token($request);

        return response()->json($publisher->inspect($token)['plan'])->header('Cache-Control', 'no-store');
    }

    public function publish(Request $request, PlaybookPublisher $publisher): JsonResponse
    {
        $token = $this->token($request);
        $data = $request->validate(['confirm' => 'required|accepted', 'digest' => ['required', 'string', 'regex:/^[a-f0-9]{64}$/D']]);
        $lock = Cache::lock('ansible-playbooks-publish', 90);
        abort_unless($lock->get(), 409, 'Er loopt al een publicatie. Controleer de branch voordat je opnieuw publiceert.');
        try {
            $result = $publisher->publish($token, $data['digest']);
            AuditEvent::record($request->user()->subject, 'ansible.playbooks.published', $result['projectId'].':'.$result['branch'].':'.$result['commit']);

            return response()->json($result)->header('Cache-Control', 'no-store');
        } finally {
            $lock->release();
        }
    }

    private function token(Request $request): string
    {
        abort_unless($request->user()->role === 'admin', 403);
        $data = $request->validate(['writeToken' => ['required', 'string', 'max:2048', 'regex:/^[^\r\n]+$/D']]);

        return $data['writeToken'];
    }
}
