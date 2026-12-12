<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class ManagedServer extends Model
{
    use HasUuids, SoftDeletes;

    public const HUB_NAME = 'Olympra-hub';

    protected $guarded = [];

    protected $hidden = ['software_profile', 'coolify', 'external_cluster', 'external_identity'];

    protected function casts(): array
    {
        return ['coolify' => 'encrypted:array', 'software_revision' => 'integer', 'ansible_ready' => 'boolean', 'software_profile' => 'encrypted:array', 'ssh_sync_revision' => 'integer', 'ssh_access' => 'array', 'groups' => 'array', 'subjects' => 'array', 'snapshot' => 'array', 'port' => 'integer',
            'external_vmid' => 'integer', 'external_inventory' => 'boolean'];
    }

    public function visibleTo(User $user): bool
    {
        return $user->is_active && in_array($user->role, ['admin', 'operator', 'viewer'], true)
            && ($user->isSuperUser() || (! $this->database_host && (in_array($user->subject, $this->subjects ?? [], true)
                || count(array_intersect($user->groups ?? [], $this->groups ?? [])) > 0)));
    }

    public function isHub(): bool
    {
        return strcasecmp(rtrim($this->host, '.'), 'host.docker.internal') === 0;
    }

    public function displayName(): string
    {
        return $this->isHub() ? Setting::current()['name'].'-hub' : $this->name;
    }

    public function normalizedName(): string
    {
        if ($this->isHub() && preg_match('/^(?:Lokale (?:testserver|deployomgeving)\s*[-–—]\s*rootless Docker|Olympra\s*[-–—]\s*Test\s*[-–—]\s*VM)$/iuD', $this->name)) {
            return self::HUB_NAME;
        }

        return $this->name;
    }

    public function deployableBy(User $user): bool
    {
        return ! $this->isHub() && ! $this->database_host && $this->manageableBy($user);
    }

    public function manageableBy(User $user): bool
    {
        return $this->external_vmid === null && ! $this->retiring_at && $this->visibleTo($user) && $user->isServerAdministrator();
    }

    public function isPreparedImport(): bool
    {
        return $this->external_vmid !== null && $this->ansible_ready && ! $this->retiring_at
            && ! $this->isHub() && $this->port === 22 && $this->external_cluster && $this->external_identity;
    }

    public function softwareManageableBy(User $user): bool
    {
        return $this->external_vmid === null ? $this->manageableBy($user)
            : $this->isPreparedImport() && $user->isSuperUser();
    }

    public function supportsVmManagement(): bool
    {
        return $this->external_vmid !== null ? $this->isPreparedImport()
            : VmProvision::where('server_id', $this->id)->where('state', 'succeeded')->exists();
    }

    public function inventoryableBy(User $user): bool
    {
        return $this->external_vmid === null ? $this->manageableBy($user)
            : (bool) $this->external_inventory && ! $this->retiring_at && $this->visibleTo($user) && $user->isServerAdministrator();
    }

    public function sshManageableBy(User $user): bool
    {
        if ($this->isHub()) {
            return $user->is_active && $user->isSuperUser() && ! $this->retiring_at;
        }

        return $this->external_vmid === null ? $this->manageableBy($user)
            : $this->ansible_ready && ! $this->retiring_at && $this->visibleTo($user) && $user->isServerAdministrator();
    }

    public function canPrepareExistingSsh(User $user): bool
    {
        return $this->external_vmid !== null && ! $this->ansible_ready && ! $this->retiring_at
            && $this->port === 22 && $user->isSuperUser();
    }

    public function acceptsStacksFrom(User $user): bool
    {
        return ! $this->isHub() && ! $this->database_host && ! $this->retiring_at && ($this->coolify['state'] ?? '') === 'ready'
            && ($this->softwareManageableBy($user) || (($this->coolify['selfService'] ?? false) && $this->visibleTo($user)));
    }
}
