<?php

namespace App\Http\Controllers;

use App\Jobs\RunManagement;
use App\Models\AuditEvent;
use App\Models\ManagedServer;
use App\Models\ManagementRun;
use App\Models\Setting;
use App\Models\VmProvision;
use App\Models\ZabbixHostRegistration;
use App\Services\PlaybookSource;
use App\Services\SoftwareProfile;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

class ManagementController extends Controller
{
    private function admin(Request $request): void
    {
        abort_unless($request->user()->role === 'admin', 403);
    }

    public static function defaults(): array
    {
        return PlaybookSource::defaults();
    }

    public function settings(Request $request): JsonResponse
    {
        $this->admin($request);
        $settings = app(PlaybookSource::class)->settings();
        $settings['hasToken'] = ! empty($settings['token']);
        $settings['token'] = '';
        $settings['defaults']['zabbix']['hasPsk'] = ! empty($settings['defaults']['zabbix']['psk']);
        $settings['defaults']['zabbix']['psk'] = '';

        return response()->json($settings);
    }

    private function profileRules(string $prefix = ''): array
    {
        return SoftwareProfile::rules($prefix);
    }

    public function saveSettings(Request $request): JsonResponse
    {
        $this->admin($request);
        $pathRule = ['required', 'string', 'max:200', 'regex:/^[a-zA-Z0-9_][a-zA-Z0-9_.\/-]*\.ya?ml$/D'];
        $rules = $this->profileRules('defaults.');
        $hasZabbix = $request->has('defaults.zabbix');
        if (! $hasZabbix) {
            $rules = array_filter($rules, fn ($key) => ! str_starts_with($key, 'defaults.zabbix'), ARRAY_FILTER_USE_KEY);
        }
        $data = $request->validate([...$rules, 'source' => 'required|in:bundled,gitlab', 'projectId' => 'nullable|integer|min:1',
            'ref' => ['required', 'string', 'max:200', 'regex:/^[A-Za-z0-9][A-Za-z0-9_.\/-]*$/D'], 'token' => ['nullable', 'string', 'max:2048', 'regex:/^[^\r\n]+$/D'],
            'accessPlaybook' => $pathRule, 'softwarePlaybook' => $pathRule, 'updatePlaybook' => $pathRule]);
        foreach (['accessPlaybook', 'softwarePlaybook', 'updatePlaybook'] as $field) {
            abort_if(in_array('..', explode('/', $data[$field]), true), 422, 'Relatieve bovenliggende paden zijn niet toegestaan.');
        }
        $current = app(PlaybookSource::class)->settings();
        $data['token'] = $data['token'] ?: $current['token'];
        if (! $hasZabbix) {
            $data['defaults']['zabbix'] = $current['defaults']['zabbix'];
        }
        $data['defaults']['zabbix']['psk'] = ($data['defaults']['zabbix']['psk'] ?? '') ?: $current['defaults']['zabbix']['psk'];
        $data['defaults']['zabbix']['pskIdentity'] = ($data['defaults']['zabbix']['pskIdentity'] ?? '') ?: 'olympra';
        abort_if($data['defaults']['zabbix']['enabled'] && (empty($data['defaults']['zabbix']['server']) || empty($data['defaults']['zabbix']['activeServer'])), 422, 'Vul de centrale Zabbix-server en actieve server in.');
        abort_if($data['source'] === 'gitlab' && (! $data['projectId'] || ! $data['token'] || empty(Setting::current()['gitlabUrl'])), 422, 'Stel eerst jullie GitLab-server, project-ID en token in.');
        DB::transaction(function () use ($data): void {
            $value = Setting::query()->lockForUpdate()->find(1)?->value ?? Setting::current();
            Setting::saveCurrent([...$value, 'ansible' => $data]);
        });
        AuditEvent::record($request->user()->subject, 'ansible.settings.updated');

        return response()->json(['ok' => true]);
    }

    public function testSource(Request $request, PlaybookSource $source): JsonResponse
    {
        $this->admin($request);

        return response()->json(['source' => $source->snapshot('access')]);
    }

    public function show(Request $request, string $id): JsonResponse
    {
        $server = ManagedServer::findOrFail($id);
        abort_unless($server->manageableBy($request->user()), 403);
        $defaults = app(PlaybookSource::class)->settings()['defaults'];
        $profile = $server->software_profile ?? $defaults;
        $profile['zabbix']['pskIdentity'] = ($profile['zabbix']['pskIdentity'] ?? '') ?: 'olympra';
        $profile['zabbix']['hostname'] = ($profile['zabbix']['hostname'] ?? '') ?: $server->name;
        $profile['zabbix']['hasPsk'] = ! empty($profile['zabbix']['psk']);
        $profile['zabbix']['psk'] = '';

        $registration = ZabbixHostRegistration::where('server_id', $id)->first();

        return response()->json(['supported' => VmProvision::where('server_id', $id)->where('state', 'succeeded')->exists(), 'ready' => $server->ansible_ready, 'zabbixRegistration' => $registration ? ['state' => $registration->state, 'error' => $registration->result['error'] ?? null] : null, 'profile' => $profile,
            'runs' => ManagementRun::where('server_id', $id)->latest()->limit(30)->get()->map(fn ($run) => ['id' => $run->id, 'action' => $run->action, 'state' => $run->state,
                'component' => $run->plan['component'] ?? null, 'source' => $run->plan['source']['source'] ?? '', 'commit' => $run->plan['source']['commit'] ?? '', 'result' => $run->result, 'created' => $run->created_at->toIso8601String()])]);
    }

    public function store(Request $request, string $id, PlaybookSource $source): JsonResponse
    {
        $server = ManagedServer::findOrFail($id);
        $data = $request->validate(['action' => 'required|in:prepare,software,update', 'reboot' => 'sometimes|boolean', 'component' => 'sometimes|in:packages,zabbix']);
        $existing = $server->external_vmid !== null;
        if ($existing) {
            abort_unless($data['action'] === 'prepare' && $server->canPrepareExistingSsh($request->user()), 403);
            $request->validate(['confirm' => 'required|accepted']);
        } else {
            abort_unless($server->manageableBy($request->user()), 403);
            abort_unless(VmProvision::where('server_id', $id)->where('state', 'succeeded')->exists(), 422, 'Deze server heeft geen succesvolle Olympra-VM-uitrol.');
        }
        abort_unless($data['action'] === 'prepare' || $server->ansible_ready, 422, 'Initialiseer eerst Ansible op deze VM.');
        $profile = [];
        if ($data['action'] === 'software') {
            $rules = $this->profileRules();
            if (isset($data['component'])) {
                $rules = array_filter($rules, fn ($key) => $data['component'] === 'packages' ? str_starts_with($key, 'packages') : str_starts_with($key, 'zabbix'), ARRAY_FILTER_USE_KEY);
            }
            $profile = $request->validate($rules);
        }
        $snapshot = $data['action'] === 'prepare' ? ['source' => 'bundled', 'playbook' => 'connection.yml', 'commit' => 'bundled-0.12.0'] : $source->snapshot($data['action']);
        $run = DB::transaction(function () use ($server, $request, $data, $snapshot, $profile, $existing): ManagementRun {
            $current = ManagedServer::query()->lockForUpdate()->findOrFail($server->id);
            abort_unless($existing ? $current->canPrepareExistingSsh($request->user()) : $current->manageableBy($request->user()), 403);
            if ($existing) {
                abort_if(ManagementRun::where('server_id', $current->id)->where('action', 'prepare')
                    ->whereIn('state', ['queued', 'running'])->exists(), 409, 'SSH-beheer wordt al voorbereid.');
            }
            if ($data['action'] === 'software') {
                $previous = $current->software_profile ?? app(PlaybookSource::class)->settings()['defaults'];
                if (($data['component'] ?? null) === 'packages') {
                    $profile = [...$previous, 'packages' => $profile['packages']];
                } elseif (($data['component'] ?? null) === 'zabbix') {
                    $profile = [...$previous, 'zabbix' => $profile['zabbix']];
                }
                $profile['zabbix']['psk'] = ($profile['zabbix']['psk'] ?? '') ?: ($previous['zabbix']['psk'] ?? '');
                $profile['zabbix']['pskIdentity'] = ($profile['zabbix']['pskIdentity'] ?? '') ?: 'olympra';
                $profile['zabbix']['hostname'] = ($profile['zabbix']['hostname'] ?? '') ?: $current->name;
                $profile = Validator::make($profile, $this->profileRules())->validate();
                abort_if($profile['zabbix']['enabled'] && (empty($profile['zabbix']['server']) || empty($profile['zabbix']['activeServer'])), 422, 'Vul de Zabbix-server/proxy en actieve server in.');
                $current->update(['software_profile' => $profile, 'software_revision' => $current->software_revision + 1]);
            }
            $run = ManagementRun::create(['server_id' => $server->id, 'user_id' => $request->user()->id, 'action' => $data['action'], 'state' => 'queued',
                'plan' => ['component' => $data['component'] ?? null, 'source' => $snapshot, 'profile' => $profile, 'profileRevision' => $current->software_revision, 'reboot' => (bool) ($data['reboot'] ?? false)]]);
            RunManagement::dispatch($run->id)->onQueue('provisioning')->afterCommit();

            return $run;
        });
        AuditEvent::record($request->user()->subject, 'ansible.'.$data['action'].'.queued', $run->id);

        return response()->json(['id' => $run->id, 'state' => 'queued'], 202);
    }
}
