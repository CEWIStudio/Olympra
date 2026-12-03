<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class Application extends Model
{
    use HasUuids;
    use SoftDeletes;

    protected $guarded = [];

    protected $hidden = ['webhook_secret_hash', 'provider_data', 'provider_uuid'];

    protected function casts(): array
    {
        return ['provider_data' => 'encrypted:array', 'port' => 'integer', 'container_port' => 'integer', 'project' => 'integer', 'auto_deploy' => 'boolean'];
    }

    public function isDirectStack(): bool
    {
        return in_array($this->provider_data['source'] ?? null, ['image', 'compose'], true);
    }

    public function visibleTo(User $user): bool
    {
        if (! $user->is_active || ! in_array($user->role, ['admin', 'operator', 'viewer'], true)) {
            return false;
        }
        $server = ManagedServer::find($this->server_id);
        if ($user->isSuperUser() || $server?->manageableBy($user)) {
            return true;
        }

        return $this->engine === 'coolify' && ($this->user_id === $user->id || isset(($this->provider_data['access'] ?? [])[(string) $user->id])
            || count(array_intersect($user->groups ?? [], array_keys($this->provider_data['groupAccess'] ?? []))) > 0);
    }

    public function manageableBy(User $user): bool
    {
        return $this->visibleTo($user) && ($user->isSuperUser() || ManagedServer::find($this->server_id)?->manageableBy($user)
            || $this->user_id === $user->id || ($this->provider_data['access'][(string) $user->id] ?? '') === 'manage'
            || count(array_intersect($user->groups ?? [], array_keys(array_filter($this->provider_data['groupAccess'] ?? [], fn ($role) => $role === 'manage')))) > 0);
    }
}
