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
use Carbon\Exceptions\InvalidFormatException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;

/**
 * @phpstan-type ContainerRow array{Names?: string, Image?: string, Status?: string, Ports?: string}
 * @phpstan-type DockerMeasurement array{observedAt: string, containers: array<array-key, mixed>, stale: bool}
 */
class InventoryCollection
{
    public function settings(): array
    {
        $stored = Setting::current()['inventory'] ?? [];

        return ['enabled' => (bool) ($stored['enabled'] ?? true), 'intervalMinutes' => max(1, min(1440, (int) ($stored['intervalMinutes'] ?? 5)))];
    }

    /**
     * @return array{observedAt?: string, containers: list<ContainerRow>|null, rootlessDockerStale?: bool, systemDocker?: array{observedAt: string, containers: list<ContainerRow>, stale: bool}, ...}|null
     */
    public function publicSnapshot(ManagedServer $server, int $intervalMinutes): ?array
    {
        $snapshot = $server->snapshot;
        if ($snapshot === null) {
            return null;
        }
        $columns = ['Names', 'Image', 'Status', 'Ports'];
        $rows = static fn (array $containers): array => array_values(array_map(
            static fn (array $row): array => array_filter(Arr::only($row, $columns), 'is_string'),
            array_filter($containers, 'is_array'),
        ));
        $snapshot['containers'] = is_array($snapshot['containers'] ?? null) ? $rows($snapshot['containers']) : null;
        $rootless = $this->dockerMeasurement($server, $intervalMinutes, false);
        if ($snapshot['containers'] !== null) {
            $snapshot['rootlessDockerStale'] = $rootless['stale'] ?? true;
        }
        $system = $server->isHub() || ($server->external_vmid !== null && $server->external_inventory)
            ? $this->dockerMeasurement($server, $intervalMinutes, true) : null;
        unset($snapshot['systemDocker']);
        if ($system !== null) {
            $snapshot['systemDocker'] = [...$system, 'containers' => $rows($system['containers'])];
        }

        return $snapshot;
    }

    public function containerCount(ManagedServer $server, int $intervalMinutes): ?int
    {
        $measurement = $this->dockerMeasurement($server, $intervalMinutes, $server->isHub());
        if ($server->external_vmid !== null && $server->external_inventory && ($measurement === null || $measurement['stale'])) {
            $measurement = $this->dockerMeasurement($server, $intervalMinutes, true);
        }
        if ($measurement === null || $measurement['stale']) {
            return null;
        }

        $count = 0;
        foreach ($measurement['containers'] as $row) {
            $count += (int) is_array($row);
        }

        return $count;
    }

    /** @return DockerMeasurement|null */
    private function dockerMeasurement(ManagedServer $server, int $intervalMinutes, bool $system): ?array
    {
        $snapshot = $server->snapshot;
        $source = $system ? ($snapshot['systemDocker'] ?? null) : $snapshot;
        if (! is_array($source) || ! is_array($source['containers'] ?? null)) {
            return null;
        }

        $timestamp = $source['observedAt'] ?? null;
        if (! is_string($timestamp) || ! preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}/D', $timestamp)) {
            return null;
        }
        try {
            $sample = CarbonImmutable::parse($timestamp);
            $collected = $system ? CarbonImmutable::parse($snapshot['observedAt'] ?? $timestamp) : $sample;
        } catch (InvalidFormatException) {
            return null;
        }
        $now = now();

        return ['observedAt' => $sample->toIso8601String(), 'containers' => $source['containers'],
            'stale' => ($system && $sample->lt($collected->subMinutes(3))) || $sample->lt($now->copy()->subMinutes($intervalMinutes + 2)) || $sample->gt($now->copy()->addMinute())];
    }

    public function request(ManagedServer $server, ?User $actor, bool $automatic): array
    {
        abort_unless($actor ? $server->inventoryableBy($actor) : $automatic, 403);

        return DB::transaction(function () use ($server, $actor, $automatic): array {
            $current = ManagedServer::whereKey($server->id)->lockForUpdate()->firstOrFail();
            if ($current->external_vmid !== null && ! $current->external_inventory) {
                return ['id' => null, 'state' => 'disabled', 'nextRefreshSeconds' => 300];
            }
            if ($current->retiring_at) {
                return ['id' => null, 'state' => 'busy', 'nextRefreshSeconds' => 60];
            }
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
