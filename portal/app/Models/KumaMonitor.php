<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class KumaMonitor extends Model
{
    public $timestamps = false;

    public $incrementing = false;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['present' => 'boolean', 'groups' => 'array', 'active' => 'boolean', 'maintenance' => 'boolean', 'status' => 'integer', 'interval' => 'integer', 'ping' => 'float', 'uptime_24h' => 'float', 'checked_at' => 'datetime', 'observed_at' => 'datetime'];
    }

    public function server(): BelongsTo
    {
        return $this->belongsTo(ManagedServer::class);
    }

    public function application(): BelongsTo
    {
        return $this->belongsTo(Application::class);
    }

    public function displayName(): string
    {
        if ($this->application_id) {
            return preg_replace('/ \[olympra-stack:[a-f0-9-]{36}\]$/iD', '', $this->name);
        }
        $name = preg_replace('/ \[olympra:[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12}\]$/iD', '', $this->name);

        $legacyName = preg_match('/^Olympra\s*[·–-]\s*test[ -]vm$/iDu', $name);
        if (($legacyName || $name === ManagedServer::HUB_NAME) && $this->server?->isHub()) {
            return $this->server->displayName();
        }
        if ($legacyName && $this->server) {
            return $this->server->name;
        }

        return $name;
    }

    public function visibleTo(User $user, array $visibleServers): bool
    {
        if ($this->application_id) {
            return $this->application?->visibleTo($user) ?? false;
        }

        return $user->is_active && in_array($user->role, ['admin', 'operator', 'viewer'], true) && ($user->isSuperUser() || ($this->server_id ? in_array($this->server_id, $visibleServers, true) : count(array_intersect($user->groups ?? [], $this->groups ?? [])) > 0));
    }
}
