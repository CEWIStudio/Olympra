<?php

namespace App\Services;

use App\Models\ManagedServer;
use App\Models\User;

class VmSshAccess
{
    public function queue(ManagedServer $server, int $actorId, ?array $grants = null): string
    {
        abort_unless($server->sshManageableBy(User::findOrFail($actorId)), 403);
        abort_unless($grants === null, 422, 'SSH en sudo worden automatisch bepaald door rol en servertoewijzing.');
        app(AutomaticSshAccess::class)->synchronize($server, true);

        return $server->fresh()->ssh_sync_state ?? 'queued';
    }
}
