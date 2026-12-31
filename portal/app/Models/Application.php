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

    public function stackName(): string
    {
        if (! preg_match('/^mc-([a-z0-9-]+)-[a-f0-9]{8}$/D', $this->slug, $match)) {
            return $this->slug;
        }

        $repository = $this->provider_data['repository'] ?? null;
        if (is_string($repository) && preg_match('~^[\w.-]+(?:/[\w.-]+)+$~D', $repository)) {
            return basename($repository, '.git');
        }

        return match ($match[1]) {
            'actual', 'actual-budget', 'actualbudget' => 'Actual Budget',
            'nginx' => 'Nginx',
            'repository' => $this->slug,
            default => ucwords(str_replace('-', ' ', $match[1])),
        };
    }

    public function isDirectStack(): bool
    {
        return in_array($this->provider_data['source'] ?? null, ['image', 'compose'], true);
    }

    private function stackAccess(User $user): ?string
    {
        if ($this->engine !== 'coolify' || ! $user->is_active || ! in_array($user->role, ['admin', 'operator', 'viewer'], true)) {
            return null;
        }
        if ($user->isSuperUser() || $this->user_id === $user->id) {
            return 'manage';
        }

        $config = $this->provider_data;
        $roles = [$config['access'][$user->id] ?? null];
        foreach ($user->groups ?? [] as $group) {
            $roles[] = $config['groupAccess'][$group] ?? null;
        }

        return in_array('manage', $roles, true) ? 'manage' : (in_array('view', $roles, true) ? 'view' : null);
    }

    public function visibleTo(User $user): bool
    {
        return $this->stackAccess($user) !== null;
    }

    public function manageableBy(User $user): bool
    {
        return $this->stackAccess($user) === 'manage';
    }
}
