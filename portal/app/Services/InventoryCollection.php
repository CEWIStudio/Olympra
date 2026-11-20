<?php

namespace App\Services;

use App\Jobs\RunDeployment;
use App\Models\AuditEvent;
use App\Models\Deployment;
use App\Models\ManagedServer;
use App\Models\ManagementRun;
use App\Models\Setting;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

class InventoryCollection
{
    public function settings(): array
    {
        $stored = Setting::current()['inventory'] ?? [];

        return ['enabled' => (bool) ($stored['enabled'] ?? true), 'intervalMinutes' => max(1, min(1440, (int) ($stored['intervalMinutes'] ?? 5)))];
    }

    public function request(ManagedServer $server, ?User $actor, bool $automatic): array
    {
        abort_unless($actor ? $server->deployableBy($actor) : $automatic, 403);

        return DB::transaction(function () use ($server, $actor, $automatic): array {
            $current = ManagedServer::whereKey($server->id)->lockForUpdate()->firstOrFail();
            $config = $this->settings();
            $interval = $config['intervalMinutes'] * 60;
            if ($automatic && ! $config['enabled']) {
                return ['id' => null, 'state' => 'disabled', 'nextRefreshSeconds' => $interval];
            }
            $active = Deployment::where('server_id', $current->id)->whereIn('state', ['queued', 'running'])->first();
            if ($active) {
                abort_if(! $automatic && $active->action !== 'inventory', 409, 'Er loopt al een taak voor deze server.');

                return ['id' => $active->action === 'inventory' ? $active->id : null, 'state' => $active->action === 'inventory' ? $active->state : 'busy', 'nextRefreshSeconds' => $interval];
            }
            if ($automatic && ManagementRun::where('server_id', $current->id)->whereIn('state', ['queued', 'running'])->exists()) {
                return ['id' => null, 'state' => 'busy', 'nextRefreshSeconds' => $interval];
            }
            if ($automatic) {
                $last = Deployment::where('server_id', $current->id)->where('action', 'inventory')->latest()->first();
                if ($last && $last->created_at->gt(now()->subSeconds($interval))) {
                    return ['id' => $last->id, 'state' => 'cooldown', 'nextRefreshSeconds' => max(1, $interval - (int) $last->created_at->diffInSeconds(now()))];
                }
                try {
                    $observed = CarbonImmutable::parse($current->snapshot['observedAt'] ?? '1970-01-01');
                    if ($observed->lte(now()) && $observed->gt(now()->subSeconds($interval))) {
                        return ['id' => null, 'state' => 'fresh', 'nextRefreshSeconds' => max(1, $interval - (int) $observed->diffInSeconds(now()))];
                    }
                } catch (\Throwable) {
                    // Invalid guest timestamps must not prevent collecting a new inventory.
                }
            }
            $job = Deployment::create(['server_id' => $current->id, 'user_id' => $actor?->id, 'action' => 'inventory', 'state' => 'queued', 'background_inventory' => $actor === null]);
            RunDeployment::dispatch($job->id)->afterCommit();
            AuditEvent::record($actor?->subject ?? 'system:inventory', 'inventory.queued', $job->id);

            return ['id' => $job->id, 'state' => 'queued', 'nextRefreshSeconds' => $interval, 'created' => true];
        });
    }

    public function collectDue(): int
    {
        if (! $this->settings()['enabled']) {
            return 0;
        }
        $queued = 0;
        ManagedServer::orderBy('id')->chunkById(100, function ($servers) use (&$queued): void {
            foreach ($servers as $server) {
                $result = $this->request($server, null, true);
                if ($result['created'] ?? false) {
                    $queued++;
                }
            }
        });

        return $queued;
    }
}
