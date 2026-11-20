<?php

namespace App\Jobs;

use App\Models\AuditEvent;
use App\Models\ManagedServer;
use App\Models\User;
use App\Services\Identity;
use App\Services\VmSshAccess;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** Compatibility for serialized SSH jobs queued before the Ansible migration. */
class SyncSshAccess implements ShouldQueue
{
    use Queueable;

    public int $timeout = 60;

    public int $tries = 1;

    public function __construct(public string $serverId, public int $actorId) {}

    public function handle(VmSshAccess $access): void
    {
        $server = ManagedServer::findOrFail($this->serverId);
        try {
            $actor = User::findOrFail($this->actorId);
            app(Identity::class)->refresh($actor, true);
            abort_unless($actor->is_active && $actor->role === 'admin', 403);
            $access->queue($server, $actor->id);
            AuditEvent::record($actor->subject, 'ssh.legacy.promoted-to-ansible', $server->id);
        } catch (\Throwable) {
            $server->update(['ssh_sync_state' => 'failed']);
            AuditEvent::record((string) $this->actorId, 'ssh.legacy.failed', $server->id);
        }
    }
}
