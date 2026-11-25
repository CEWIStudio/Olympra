<?php

namespace App\Http\Controllers;

use App\Models\AuditEvent;
use App\Models\ManagedServer;
use App\Models\User;
use App\Models\VmProvision;
use App\Services\AutomaticSshAccess;
use App\Services\PersonalSshKeys;
use App\Services\VmSshAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;

class SshAccessController extends Controller
{
    public function show(Request $request, PersonalSshKeys $keys): JsonResponse
    {
        $user = $request->user();
        $ids = VmProvision::where('state', 'succeeded')->whereNotNull('server_id')->pluck('server_id');
        $servers = ManagedServer::where(fn ($query) => $query->whereIn('id', $ids)->orWhereNotNull('external_vmid'))
            ->where('ansible_ready', true)->get()->filter(fn ($server) => $server->sshManageableBy($user) && $user->ssh_public_key)
            ->map(fn ($server) => ['name' => $server->name, 'host' => $server->host, 'state' => $server->ssh_sync_state,
                'sudo' => $server->external_vmid === null])->values();

        return response()->json([...$keys->status($user), 'servers' => $servers])->header('Cache-Control', 'no-store');
    }

    public function download(Request $request, PersonalSshKeys $keys): Response
    {
        abort_unless($request->isSecure(), 422, 'Gebruik HTTPS om je private key te downloaden.');
        $data = $request->validate(['password' => 'required|string|max:256']);
        $private = $keys->consume($request->user(), $data['password']);
        AuditEvent::record($request->user()->subject, 'ssh.private.downloaded', (string) $request->user()->id);

        return response($private, 200, ['Content-Type' => 'application/octet-stream',
            'Content-Disposition' => 'attachment; filename="olympra-'.$request->user()->ssh_username.'-ed25519"',
            'Cache-Control' => 'no-store, private, max-age=0', 'Pragma' => 'no-cache', 'X-Content-Type-Options' => 'nosniff']);
    }

    public function generate(Request $request, int $id, PersonalSshKeys $keys): JsonResponse
    {
        abort_unless($request->user()->role === 'admin', 403);

        $request->validate(['replace' => 'sometimes|boolean']);

        return Cache::lock('ssh-download:'.$id, 30)->block(5, function () use ($request, $id, $keys) {
            $user = User::findOrFail($id);
            abort_unless($user->is_active && $user->local_login_enabled, 422, 'Activeer eerst lokale toegang voor de wachtwoordbevestiging.');
            $oldId = $user->ssh_download_id;
            if ($user->ssh_public_key) {
                abort_unless($request->boolean('replace'), 409, 'Deze gebruiker heeft al een sleutel.');
                $user->ssh_public_key = null;
            }
            $keys->generate($user);
            if ($oldId && is_file($keys->path($oldId))) {
                unlink($keys->path($oldId));
            }
            AutomaticSshAccess::changed();
            AuditEvent::record($request->user()->subject, 'ssh.key.generated', (string) $id);

            return response()->json($keys->status($user), 201);
        });
    }

    public function access(Request $request, string $id): JsonResponse
    {
        $server = ManagedServer::findOrFail($id);
        abort_unless($server->sshManageableBy($request->user()) || $server->canPrepareExistingSsh($request->user()), 403);
        $provision = VmProvision::where('server_id', $server->id)->where('state', 'succeeded')->first();

        $users = User::where('is_active', true)->orderBy('name')->get()->filter(fn ($user) => $server->visibleTo($user));

        return response()->json(['automatic' => true, 'ready' => $server->ansible_ready, 'supported' => (bool) $provision || $server->external_vmid !== null,
            'existingVm' => $server->external_vmid !== null,
            'canPrepare' => $server->canPrepareExistingSsh($request->user()), 'prepareState' => $server->external_vmid !== null
                ? \App\Models\ManagementRun::where('server_id', $id)->where('action', 'prepare')->latest()->first()?->only(['state','result']) : null,
            'grants' => $server->ssh_access ?? [], 'state' => $server->ssh_sync_state ?? 'Nog niet toegepast',
            'users' => $users->map(fn ($user) => ['name' => $user->name, 'username' => $user->ssh_username, 'role' => $user->role,
                'ssh' => $server->sshManageableBy($user) && (bool) $user->ssh_public_key, 'sudo' => $server->external_vmid === null && $server->sshManageableBy($user) && (bool) $user->ssh_public_key,
                'reason' => ! $server->sshManageableBy($user) ? 'Alleen bekijken' : (! $user->ssh_public_key ? 'Wacht op persoonlijke SSH-sleutel' : 'Via rol en servertoewijzing')])->values()]);
    }

    public function saveAccess(Request $request, string $id, PersonalSshKeys $keys): JsonResponse
    {
        $server = ManagedServer::findOrFail($id);
        abort_unless($server->sshManageableBy($request->user()), 403);
        abort_if($request->exists('grants'), 422, 'SSH en sudo worden automatisch bepaald door de rol en servertoewijzing.');
        abort_unless($server->external_vmid !== null || VmProvision::where('server_id', $id)->where('state', 'succeeded')->exists(), 422, 'Deze VM ondersteunt geen SSH-beheer.');
        $state = app(VmSshAccess::class)->queue($server, $request->user()->id);
        AuditEvent::record($request->user()->subject, 'ssh.acl.queued', $id);

        return response()->json(['state' => $state, 'message' => $state === 'failed' ? 'SSH-rechten opgeslagen, maar de Ansible-playbookbron is niet bereikbaar. Er is niets op de VM aangepast.' : 'Ingepland'], $state === 'queued' ? 202 : 502);
    }

    public function candidates(Request $request, string $id): JsonResponse
    {
        $server = ManagedServer::findOrFail($id);
        abort_unless($server->manageableBy($request->user()), 403);
        $users = User::where('is_active', true)->whereNotNull('ssh_public_key')->get()
            ->filter(fn ($user) => $request->user()->isSuperUser() || $server->visibleTo($user));

        return response()->json($users->map(fn ($user) => ['id' => $user->id, 'name' => $user->name, 'active' => true,
            'ssh' => ['username' => $user->ssh_username, 'publicKey' => $user->ssh_public_key]])->values());
    }
}
