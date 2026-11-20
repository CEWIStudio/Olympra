<?php

namespace App\Jobs;

use App\Models\AuditEvent;
use App\Models\ManagedServer;
use App\Models\User;
use App\Services\CoolifyIntegration;
use App\Services\Identity;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;

class ConnectCoolifyServer implements ShouldQueue
{
    use Queueable;

    public int $timeout = 1800;

    public int $tries = 1;

    public function __construct(public string $serverId, public int $actorId) {}

    public function handle(CoolifyIntegration $integration): void
    {
        $server = ManagedServer::findOrFail($this->serverId);
        $lock = Cache::lock('server:'.$server->id, 1860);
        if (! $lock->get()) {
            $this->failState($server, 'Er loopt al een andere servertaak. Koppel later opnieuw.');

            return;
        }
        try {
            $actor = User::findOrFail($this->actorId);
            app(Identity::class)->refresh($actor, true);
            abort_unless($actor->isSuperUser() && $server->ansible_ready && ($server->coolify['state'] ?? '') === 'queued', 403);
            $integration->connect($server);
            AuditEvent::record($actor->subject, 'coolify.server.connected', $server->id);
        } catch (\Throwable) {
            $this->failState($server->fresh(), 'Koppeling mislukt. Controleer Ansible, de lokale Coolify-service en eventuele aangemaakte resources. Geen automatische herhaling.');
        } finally {
            $lock->release();
        }
    }

    private function failState(ManagedServer $server, string $message): void
    {
        $server->update(['coolify' => [...($server->coolify ?? []), 'state' => 'failed', 'error' => $message]]);
    }

    public function failed(?\Throwable $exception): void
    {
        if ($server = ManagedServer::find($this->serverId)) {
            $this->failState($server, 'Koppelproces onderbroken. Controleer de externe resources vóór een nieuwe poging.');
        }
    }
}
