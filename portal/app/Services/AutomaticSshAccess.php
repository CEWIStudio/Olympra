<?php

namespace App\Services;

use App\Jobs\ReconcileSshAccess;
use App\Jobs\RunManagement;
use App\Models\AuditEvent;
use App\Models\ManagedServer;
use App\Models\ManagementRun;
use App\Models\User;
use App\Models\VmProvision;
use Illuminate\Support\Facades\DB;

class AutomaticSshAccess
{
    public static function changed(): void
    {
        ReconcileSshAccess::dispatch()->afterCommit();
    }

    public function grants(ManagedServer $server): array
    {
        $grants = [];
        foreach (User::where('is_active', true)->whereIn('role', ['admin', 'operator'])->whereNotNull('ssh_public_key')->where('ssh_public_key', '!=', '')->whereNotNull('ssh_username')->where('ssh_username', '!=', '')->orderBy('id')->get() as $user) {
            try {
                app(Identity::class)->refresh($user);
            } catch (\Throwable) {
                continue;
            }
            if ($server->sshManageableBy($user)) {
                $grants[] = ['userId' => $user->id, 'sudo' => $server->external_vmid === null];
            }
        }

        return $grants;
    }

    public function fingerprint(array $grants): string
    {
        return hash('sha256', json_encode(app(PersonalSshKeys::class)->accounts($grants), JSON_THROW_ON_ERROR));
    }

    public function reconcile(): int
    {
        $count = 0;
        $ids = VmProvision::where('state', 'succeeded')->whereNotNull('server_id')->pluck('server_id');
        foreach (ManagedServer::where(fn ($query) => $query->whereIn('id', $ids)->orWhereNotNull('external_vmid'))
            ->whereNull('retiring_at')->where('ansible_ready', true)->get() as $server) {
            $count += $this->synchronize($server) ? 1 : 0;
        }

        return $count;
    }

    public function synchronize(ManagedServer $server, bool $force = false): bool
    {
        $grants = $this->grants($server);
        $hash = $this->fingerprint($grants);
        $latest = ManagementRun::where('server_id', $server->id)->where('action', 'access')->latest()->orderByDesc('id')->first();
        if ($latest && $latest->system_access && ($latest->plan['policyHash'] ?? '') === $hash &&
            (in_array($latest->state, ['queued', 'running'], true) || (! $force && ($latest->state === 'succeeded' || $latest->created_at->gt(now()->subMinutes(5)))))) {
            return false;
        }
        $error = null;
        try {
            $source = app(PlaybookSource::class)->snapshot('access');
        } catch (\Throwable) {
            $source = ['source' => app(PlaybookSource::class)->settings()['source'], 'commit' => 'unresolved'];
            $error = 'De Ansible-bron is niet bereikbaar. Automatische SSH-rechten zijn nog niet toegepast; de scheduler probeert het later opnieuw.';
        }

        return DB::transaction(function () use ($server, $grants, $hash, $source, $error, $force): bool {
            $current = ManagedServer::whereKey($server->id)->lockForUpdate()->firstOrFail();
            if ($current->retiring_at) {
                return false;
            }
            $latest = ManagementRun::where('server_id', $server->id)->where('action', 'access')->latest()->orderByDesc('id')->first();
            if ($latest && $latest->system_access && ($latest->plan['policyHash'] ?? '') === $hash &&
                (in_array($latest->state, ['queued', 'running'], true) || (! $force && ($latest->state === 'succeeded' || $latest->created_at->gt(now()->subMinutes(5)))))) {
                return false;
            }
            $current->update(['ssh_access' => $grants, 'ssh_sync_state' => $error ? 'failed' : 'queued', 'ssh_sync_revision' => $current->ssh_sync_revision + 1]);
            $run = ManagementRun::create(['server_id' => $current->id, 'user_id' => null, 'system_access' => true, 'action' => 'access', 'state' => $error ? 'failed' : 'queued',
                'plan' => ['source' => $source, 'revision' => $current->ssh_sync_revision, 'policyHash' => $hash], 'result' => $error ? ['error' => $error] : null]);
            if (! $error) {
                RunManagement::dispatch($run->id)->onQueue('provisioning')->afterCommit();
            }
            AuditEvent::record('system:ssh-policy', 'ssh.policy.queued', $current->id);

            return true;
        });
    }
}
