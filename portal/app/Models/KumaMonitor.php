<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class KumaMonitor extends Model
{
    public $timestamps = false;

    public $incrementing = false;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['present' => 'boolean', 'groups' => 'array', 'active' => 'boolean', 'maintenance' => 'boolean', 'status' => 'integer', 'interval' => 'integer', 'ping' => 'float', 'uptime_24h' => 'float', 'checked_at' => 'datetime', 'observed_at' => 'datetime'];
    }

    public function displayName(): string
    {
        return preg_replace('/ \[olympra:[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12}\]$/iD', '', $this->name);
    }

    public function visibleTo(User $user, array $visibleServers): bool
    {
        return $user->is_active && in_array($user->role, ['admin', 'operator', 'viewer'], true) && ($user->isSuperUser() || ($this->server_id ? in_array($this->server_id, $visibleServers, true) : count(array_intersect($user->groups ?? [], $this->groups ?? [])) > 0));
    }
}
