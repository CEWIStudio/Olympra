<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class ManagedServer extends Model
{
    use HasUuids;

    protected $guarded = [];

    protected $hidden = ['software_profile', 'coolify'];

    protected function casts(): array
    {
        return ['coolify' => 'encrypted:array', 'software_revision' => 'integer', 'ansible_ready' => 'boolean', 'software_profile' => 'encrypted:array', 'ssh_sync_revision' => 'integer', 'ssh_access' => 'array', 'groups' => 'array', 'subjects' => 'array', 'snapshot' => 'array', 'port' => 'integer'];
    }

    public function visibleTo(User $user): bool
    {
        return $user->is_active && in_array($user->role, ['admin', 'operator', 'viewer'], true) && ($user->isSuperUser() || in_array($user->subject, $this->subjects ?? [], true)
            || count(array_intersect($user->groups ?? [], $this->groups ?? [])) > 0);
    }

    public function deployableBy(User $user): bool
    {
        return $this->manageableBy($user);
    }

    public function manageableBy(User $user): bool
    {
        return $this->visibleTo($user) && $user->isServerAdministrator();
    }
}
