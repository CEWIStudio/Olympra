<?php

namespace App\Http\Controllers;

use App\Models\AuditEvent;
use App\Models\ManagedServer;
use App\Models\Setting;
use App\Models\ZabbixHostRegistration;
use App\Services\PlaybookSource;
use App\Services\SoftwareProfile;
use App\Services\ZabbixApi;
use App\Services\ZabbixRegistration;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class ZabbixSettingsController extends Controller
{
    public function show(Request $request): JsonResponse
    {
        abort_unless($request->user()->role === 'admin', 403);
        $data = app(PlaybookSource::class)->settings()['defaults']['zabbix'];
        $data['hasPsk'] = ! empty($data['psk']);
        $data['psk'] = '';

        $data['registration'] = app(ZabbixRegistration::class)->publicSettings();
        $names = ManagedServer::pluck('name', 'id');
        $data['registrations'] = ZabbixHostRegistration::latest()->limit(50)->get()->map(fn ($row) => ['id' => $row->id, 'name' => $names[$row->server_id] ?? 'Server', 'state' => $row->state, 'error' => $row->result['error'] ?? null]);

        return response()->json($data);
    }

    public function save(Request $request): JsonResponse
    {
        abort_unless($request->user()->role === 'admin', 403);
        $rules = [];
        foreach (SoftwareProfile::rules() as $key => $rule) {
            if (str_starts_with($key, 'zabbix.')) {
                $rules[substr($key, 7)] = $rule;
            }
        }
        abort_unless($request->has('enabled') || $request->has('registration'), 422, 'Geef agent- of registratie-instellingen op.');
        $data = $request->has('enabled') ? $request->validate($rules) : [];
        $registration = null;
        if ($request->has('registration')) {
            $registration = $request->validate(['registration.enabled' => 'required|boolean', 'registration.url' => 'nullable|string|max:2048', 'registration.token' => ['nullable', 'string', 'max:4096', 'regex:/^\\S+$/D'], 'registration.clearToken' => 'sometimes|boolean', 'registration.groupIds' => 'present|array|max:20', 'registration.groupIds.*' => ['required', 'distinct', 'regex:/^[1-9][0-9]{0,19}$/D'], 'registration.templateIds' => 'present|array|max:20', 'registration.templateIds.*' => ['required', 'distinct', 'regex:/^[1-9][0-9]{0,19}$/D'], 'registration.proxyId' => ['nullable', 'regex:/^[1-9][0-9]{0,19}$/D']])['registration'];
        }
        DB::transaction(function () use ($data, $registration): void {
            $stored = Setting::whereKey(1)->lockForUpdate()->first()?->value ?? Setting::current();
            $previous = app(PlaybookSource::class)->settings()['defaults']['zabbix'];
            $next = array_replace($previous, $data);
            $next['psk'] = ($data['psk'] ?? '') ?: ($previous['psk'] ?? '');
            $next['pskIdentity'] = ($next['pskIdentity'] ?? '') ?: 'olympra';
            abort_if($next['enabled'] && (empty($next['server']) || empty($next['activeServer'])), 422, 'Vul de centrale Zabbix-server/proxy en actieve server in.');
            if ($registration !== null) {
                $service = app(ZabbixRegistration::class);
                $previousApi = $service->settings();
                $api = $previousApi;
                $api['enabled'] = (bool) $registration['enabled'];
                $api['url'] = trim($registration['url'] ?? '');
                if ($api['url'] !== '') {
                    ZabbixApi::validateUrl($api['url']);
                }
                abort_if($api['url'] !== $previousApi['url'] && empty($registration['token']) && ! empty($previousApi['token']) && empty($registration['clearToken']), 422, 'Vul bij een andere API-URL het API-token opnieuw in.');
                $api['token'] = ! empty($registration['clearToken']) ? '' : (($registration['token'] ?? '') ?: $previousApi['token']);
                $api['groupIds'] = array_map('strval', $registration['groupIds']);
                $api['templateIds'] = array_map('strval', $registration['templateIds']);
                $api['proxyId'] = empty($registration['proxyId']) ? null : (string) $registration['proxyId'];
                $api['instanceId'] = $previousApi['instanceId'] ?: (string) Str::uuid();
                if (! hash_equals($service->fingerprint($api), $service->fingerprint($previousApi))) {
                    $api['verifiedKey'] = null;
                }
                if ($api['enabled']) {
                    abort_unless($api['url'] && $api['token'] && $api['groupIds'] && $api['templateIds'] && hash_equals($service->fingerprint($api), (string) $api['verifiedKey']), 422, 'Sla eerst de API-gegevens op, test de verbinding en kies een hostgroep en template voordat je hostregistratie inschakelt.');
                }
                $keys = ['enabled', 'url', 'token', 'groupIds', 'templateIds', 'proxyId', 'caFile'];
                $select = fn ($value) => array_intersect_key($value, array_flip($keys));
                if ($select($api) !== $select($previousApi) || ! $api['generation']) {
                    $api['generation'] = (string) Str::uuid();
                }
                $stored['zabbixRegistration'] = $api;
            }
            Setting::saveCurrent([...$stored, 'zabbix' => $next]);
        });
        AuditEvent::record($request->user()->subject, 'zabbix.settings.updated');

        return response()->json(['ok' => true]);
    }

    public function testConnection(Request $request): JsonResponse
    {
        abort_unless($request->user()->role === 'admin', 403);
        $catalog = app(ZabbixRegistration::class)->testConnection();
        AuditEvent::record($request->user()->subject, 'zabbix.api.tested');

        return response()->json($catalog);
    }

    public function retry(Request $request, string $id): JsonResponse
    {
        abort_unless($request->user()->role === 'admin', 403);
        $row = ZabbixHostRegistration::findOrFail($id);
        $result = app(ZabbixRegistration::class)->queue(ManagedServer::findOrFail($row->server_id), true);
        abort_unless($result, 422, 'Hostregistratie is uitgeschakeld of de agent ontbreekt.');
        AuditEvent::record($request->user()->subject, 'zabbix.registration.retry', $row->id);

        return response()->json(['state' => $result->state], 202);
    }
}
