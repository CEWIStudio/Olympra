<?php

namespace App\Http\Controllers;

use App\Jobs\SendWelcomeMail;
use App\Models\Application;
use App\Models\AuditEvent;
use App\Models\Deployment;
use App\Models\GitlabAccount;
use App\Models\InfrastructureRun;
use App\Models\KumaMonitor;
use App\Models\LocalGroup;
use App\Models\ManagedServer;
use App\Models\ManagementRun;
use App\Models\Setting;
use App\Models\User;
use App\Models\VmProvision;
use App\Services\AutomaticSshAccess;
use App\Services\PersonalSshKeys;
use App\Services\TestDatabaseAccessService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class UserManagementController extends Controller
{
    private function admin(Request $request): void
    {
        abort_unless($request->user()->role === 'admin', 403);
    }

    private function shape(User $user): array
    {
        return ['mfaEnabled' => (bool) $user->getAppAuthenticationSecret(), 'serverIds' => ManagedServer::all()->filter(fn ($server) => in_array($user->subject, $server->subjects ?? [], true))->pluck('id')->values(),
            'ssh' => app(PersonalSshKeys::class)->status($user), 'id' => $user->id, 'name' => $user->name, 'email' => $user->email, 'role' => $user->role, 'groups' => $user->groups ?? [], 'active' => $user->is_active, 'localLogin' => $user->local_login_enabled || $user->subject === 'local:breakglass', 'managedLocally' => $user->managed_locally, 'authentikLinked' => (bool) $user->authentik_subject, 'protected' => $user->subject === 'local:breakglass'];
    }

    public function emergency(Request $request): JsonResponse
    {
        $this->admin($request);
        $policy = \App\Services\AccessPolicy::settings();
        abort_unless(($policy['enforce'] ?? false) === true, 403);
        if ($request->isMethod('PUT')) {
            $actor = $request->user();
            abort_if($actor->subject === 'local:breakglass', 403);
            $data = $request->validate(['address' => 'required|ipv4', 'code' => 'required|digits:6']);
            abort_unless(\App\Services\AccessPolicy::valid($data['address']), 422, 'Kies één privé IPv4-adres.');
            $secret = $actor->getAppAuthenticationSecret();
            abort_unless($secret && \App\Services\AppAuthentication::forLocalLogin()
                ->verifyCode((string) $data['code'], $secret, shouldPreventCodeReuse: true), 403, 'Gebruik een nieuwe verificatiecode.');
            DB::transaction(function () use ($data, $actor): void {
                $record = Setting::lockForUpdate()->findOrFail(2);
                $record->update(['value' => [...$record->value, 'address' => $data['address']]]);
                AuditEvent::record($actor->subject, 'emergency.address.changed', $data['address']);
            });
            $policy = \App\Services\AccessPolicy::settings();
        }

        return response()->json(['address' => $policy['address'], 'host' => $policy['host']])->header('Cache-Control', 'no-store');
    }

    public function index(Request $request): JsonResponse
    {
        $this->admin($request);

        return response()->json(User::orderBy('name')->get()->map(fn ($user) => $this->shape($user)));
    }

    public function destroy(Request $request, int $id, PersonalSshKeys $keys): JsonResponse
    {
        $this->admin($request);
        $request->validate(['confirm' => 'required|accepted']);
        abort_if($id === $request->user()->id, 422, 'Je kunt je eigen account niet verwijderen.');
        $target = User::findOrFail($id);
        abort_if($target->subject === 'local:breakglass', 422, 'De noodbeheerder kan niet worden verwijderd.');
        Cache::lock('ssh-download:'.$id, 30)->block(5, function () use ($request, $id, $keys): void {
            DB::transaction(function () use ($request, $id, $keys): void {
                $user = User::whereKey($id)->lockForUpdate()->firstOrFail();
                abort_if($user->subject === 'local:breakglass', 422, 'De noodbeheerder kan niet worden verwijderd.');
                if ($user->ssh_download_id) {
                    $path = $keys->path($user->ssh_download_id);
                    abort_if(is_link($path), 503, 'Ongeldige tijdelijke sleutelopslag.');
                    if (is_file($path)) {
                        abort_unless(unlink($path), 503, 'De tijdelijke sleutel kon niet worden verwijderd. Probeer opnieuw.');
                    }
                }
                $subject = $user->subject;
                app(TestDatabaseAccessService::class)->markRevoked($id);
                DB::table('password_reset_tokens')->where('email', $user->email)->delete();
                $user->forceFill(['is_active' => false, 'local_login_enabled' => false, 'managed_locally' => true,
                    'role' => 'viewer', 'groups' => [], 'email' => 'deleted-'.$user->id.'-'.Str::uuid().'@olympra.invalid',
                    'password' => Str::random(64), 'remember_token' => Str::random(60), 'authentik_subject' => null, 'authentik_issuer' => null,
                    'authentik_token' => null, 'authentik_refresh_token' => null, 'identity_expires_at' => null, 'identity_checked_at' => null,
                    'ssh_public_key' => null, 'ssh_fingerprint' => null, 'ssh_download_id' => null, 'ssh_download_expires_at' => null])->save();
                DB::table('sessions')->where('user_id', $id)->delete();
                GitlabAccount::where('user_id', $id)->delete();
                Application::where('user_id', $id)->update(['auto_deploy' => false, 'webhook_secret_hash' => null]);
                Deployment::where('user_id', $id)->where('state', 'queued')->update(['state' => 'cancelled']);
                ManagementRun::where('user_id', $id)->where('state', 'queued')->update(['state' => 'cancelled']);
                InfrastructureRun::where('user_id', $id)->whereIn('state', ['planning', 'ready', 'queued'])->update(['state' => 'cancelled']);
                VmProvision::where('user_id', $id)->where('state', 'queued')->update(['state' => 'cancelled', 'stage' => 'cancelled']);
                foreach (ManagedServer::query()->lockForUpdate()->get() as $server) {
                    if (in_array($subject, $server->subjects ?? [], true)) {
                        $server->update(['subjects' => array_values(array_diff($server->subjects, [$subject]))]);
                    }
                }
                $user->delete();
                AuditEvent::record($request->user()->subject, 'user.deleted', (string) $id);
                AutomaticSshAccess::changed();
            });
        });

        return response()->json(['ok' => true, 'message' => 'Gebruiker verwijderd. SSH/sudo-intrekking is ingepland; controleer de Ansible-status.']);
    }

    public function show(Request $request, int $id): JsonResponse
    {
        $this->admin($request);
        $user = User::findOrFail($id);
        $servers = ManagedServer::all()->filter(fn ($server) => ($server->sshManageableBy($user) && $user->ssh_public_key) || collect($server->ssh_access ?? [])->contains(fn ($grant) => (int) $grant['userId'] === $user->id))
            ->map(fn ($server) => ['id' => $server->id, 'name' => $server->name, 'host' => $server->host, 'state' => $server->ssh_sync_state,
                'sudo' => $server->external_vmid === null && $server->sshManageableBy($user) && (bool) $user->ssh_public_key])->values();

        return response()->json([...$this->shape($user), 'mfaEnabled' => (bool) $user->getAppAuthenticationSecret(), 'servers' => $servers]);
    }

    public function save(Request $request, ?int $id = null): JsonResponse
    {
        $this->admin($request);
        $user = $id !== null ? User::findOrFail($id) : new User;
        abort_if($user->subject === 'local:breakglass', 422, 'De noodbeheerder wordt apart beheerd via Mijn account.');
        $data = $request->validate(['sshUsername' => ['sometimes', 'nullable', 'regex:/^[a-z_][a-z0-9_-]{0,30}$/D'], 'generateSsh' => 'sometimes|boolean', 'name' => 'required|string|max:100', 'email' => 'required|email|max:254', 'role' => 'required|in:admin,operator,viewer', 'active' => 'required|boolean', 'localLogin' => 'required|boolean', 'password' => [$id ? 'nullable' : 'required', 'string', 'min:16', 'max:256'], 'groups' => 'present|array|max:100', 'groups.*' => 'required|string|distinct|exists:local_groups,name']);
        $email = strtolower(trim($data['email']));
        $data = [...$data, ...$request->validate(['serverIds' => 'sometimes|array|max:500', 'serverIds.*' => 'required|uuid|distinct|exists:managed_servers,id'])];
        abort_if(User::whereRaw('LOWER(email) = ?', [$email])->when($id, fn ($query) => $query->where('id', '!=', $id))->exists(), 422, 'Dit e-mailadres is al in gebruik.');
        abort_if($user->id === $request->user()->id && (! $data['active'] || $data['role'] !== 'admin' || ($user->local_login_enabled && ! $data['localLogin'])), 422, 'Je kunt je eigen beheerrechten of lokale toegang niet uitschakelen.');
        abort_if(! $data['localLogin'] && ! $user->authentik_subject && $data['active'], 422, 'Een actief account heeft lokale toegang of een gekoppelde Authentik-identiteit nodig.');
        abort_if($data['localLogin'] && ! $user->local_login_enabled && $user->exists && empty($data['password']), 422, 'Stel een wachtwoord in om lokale toegang te activeren.');
        $created = ! $user->exists;
        abort_if($created && ! empty($data['generateSsh']) && ! $data['localLogin'], 422, 'Lokale toegang is nodig voor de eenmalige sleuteldownload.');
        $user = DB::transaction(function () use ($user, $data, $email, $created): User {
            if (! $created && ! $data['active']) {
                $user = User::whereKey($user->id)->lockForUpdate()->firstOrFail();
                app(TestDatabaseAccessService::class)->markRevoked($user->id);
            }
            $user->fill(['name' => $data['name'], 'email' => $email, 'role' => $data['role'], 'is_active' => $data['active'], 'local_login_enabled' => $data['localLogin'], 'managed_locally' => true, 'groups' => array_values($data['groups'])]);
            if ($created) {
                $user->subject = 'local:'.Str::uuid();
            }
            if (! empty($data['password'])) {
                $user->password = $data['password'];
            }
            $user->remember_token = Str::random(60);
            $user->save();
            if (array_key_exists('serverIds', $data)) {
                foreach (ManagedServer::query()->lockForUpdate()->get() as $server) {
                    $subjects = array_values(array_diff($server->subjects ?? [], [$user->subject]));
                    if (in_array($server->id, $data['serverIds'], true)) {
                        $subjects[] = $user->subject;
                    }
                    $server->update(['subjects' => $subjects]);
                }
            }
            app(PersonalSshKeys::class)->assignUsername($user, $data['sshUsername'] ?? null);
            if ($created && ! empty($data['generateSsh'])) {
                app(PersonalSshKeys::class)->generate($user);
            }
            DB::table('sessions')->where('user_id', $user->id)->delete();

            return $user;
        });
        AutomaticSshAccess::changed();
        AuditEvent::record($request->user()->subject, $created ? 'user.created' : 'user.updated', (string) $user->id);

        if ($created && $user->is_active && (Setting::current()['welcomeMail']['enabled'] ?? false)) {
            SendWelcomeMail::dispatch($user->id, $user->email)->afterCommit();
        }

        return response()->json($this->shape($user), $created ? 201 : 200);
    }

    public function groups(Request $request): JsonResponse
    {
        $this->admin($request);

        return response()->json(LocalGroup::orderBy('name')->get(['id', 'name', 'description']));
    }

    public function saveGroup(Request $request): JsonResponse
    {
        $this->admin($request);
        $input = $request->input('name');
        $request->merge(['name' => is_string($input) ? trim($input) : $input]);
        $data = $request->validate(['name' => ['required', 'string', 'max:100', 'regex:/^[a-zA-Z0-9][a-zA-Z0-9_. -]*$/D', 'unique:local_groups,name'], 'description' => 'nullable|string|max:500']);
        $group = DB::transaction(function () use ($data): LocalGroup {
            $group = LocalGroup::create(['name' => $data['name'], 'description' => $data['description'] ?? '']);
            $this->removeStackGroupGrants($group->name);

            return $group;
        });
        AuditEvent::record($request->user()->subject, 'group.created', $group->name);

        return response()->json($group, 201);
    }

    public function deleteGroup(Request $request, int $id): JsonResponse
    {
        $this->admin($request);
        $group = LocalGroup::findOrFail($id);
        DB::transaction(function () use ($group): void {
            $group = LocalGroup::lockForUpdate()->findOrFail($group->id);
            foreach (User::all() as $user) {
                if (in_array($group->name, $user->groups ?? [], true)) {
                    $user->update(['groups' => array_values(array_diff($user->groups, [$group->name]))]);
                    DB::table('sessions')->where('user_id', $user->id)->delete();
                }
            }
            foreach (ManagedServer::all() as $server) {
                if (in_array($group->name, $server->groups ?? [], true)) {
                    $server->update(['groups' => array_values(array_diff($server->groups, [$group->name]))]);
                }
            }
            foreach (KumaMonitor::all() as $monitor) {
                if (in_array($group->name, $monitor->groups ?? [], true)) {
                    $monitor->update(['groups' => array_values(array_diff($monitor->groups, [$group->name]))]);
                }
            }
            $this->removeStackGroupGrants($group->name);
            $group->delete();
        });
        AuditEvent::record($request->user()->subject, 'group.deleted', $group->name);
        AutomaticSshAccess::changed();

        return response()->json(['ok' => true]);
    }

    private function removeStackGroupGrants(string $name): void
    {
        foreach (Application::where('engine', 'coolify')->orderBy('id')->lockForUpdate()->get() as $app) {
            $config = $app->provider_data ?? [];
            if (array_key_exists($name, $config['groupAccess'] ?? [])) {
                unset($config['groupAccess'][$name]);
                $app->update(['provider_data' => $config]);
            }
        }
    }

    public function unlink(Request $request, int $id): JsonResponse
    {
        $this->admin($request);
        $user = User::findOrFail($id);
        abort_unless($user->local_login_enabled, 422, 'Stel eerst lokale toegang in zodat de gebruiker kan blijven aanmelden.');
        $user->update(['remember_token' => Str::random(60), 'authentik_subject' => null, 'authentik_issuer' => null, 'authentik_token' => null, 'authentik_refresh_token' => null, 'identity_expires_at' => null, 'identity_checked_at' => null]);
        DB::table('sessions')->where('user_id', $id)->delete();
        AuditEvent::record($request->user()->subject, 'user.authentik.unlinked', (string) $id);

        return response()->json(['ok' => true]);
    }
}
