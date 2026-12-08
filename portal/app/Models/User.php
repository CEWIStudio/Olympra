<?php

namespace App\Models;

use Filament\Auth\MultiFactor\App\Concerns\InteractsWithAppAuthentication;
use Filament\Auth\MultiFactor\App\Concerns\InteractsWithAppAuthenticationRecovery;
use Filament\Auth\MultiFactor\App\Contracts\HasAppAuthentication;
use Filament\Auth\MultiFactor\App\Contracts\HasAppAuthenticationRecovery;
// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Filament\Models\Contracts\FilamentUser;
use Filament\Panel;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

#[Fillable(['name', 'email', 'password', 'subject', 'role', 'groups', 'authentik_token', 'authentik_refresh_token', 'identity_expires_at', 'identity_checked_at', 'is_active', 'local_login_enabled', 'managed_locally', 'authentik_subject', 'authentik_issuer'])]
#[Hidden(['password', 'remember_token', 'authentik_token', 'authentik_refresh_token', 'ssh_download_id'])]
class User extends Authenticatable implements FilamentUser, HasAppAuthentication, HasAppAuthenticationRecovery
{
    use InteractsWithAppAuthentication, InteractsWithAppAuthenticationRecovery;
    use SoftDeletes;

    protected $attributes = ['is_active' => true, 'local_login_enabled' => false, 'managed_locally' => false];

    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'ssh_download_expires_at' => 'datetime',
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'is_active' => 'boolean', 'local_login_enabled' => 'boolean', 'managed_locally' => 'boolean',
            'groups' => 'array',
            'test_database_quota' => 'integer',
            'authentik_token' => 'encrypted',
            'authentik_refresh_token' => 'encrypted',
            'identity_expires_at' => 'datetime',
            'identity_checked_at' => 'datetime',
        ];
    }

    public function canAccessPanel(Panel $panel): bool
    {
        return $this->is_active && in_array($this->role, ['admin', 'operator', 'viewer'], true);
    }

    public function isSuperUser(): bool
    {
        return $this->is_active && $this->role === 'admin';
    }

    public function isServerAdministrator(): bool
    {
        return $this->is_active && in_array($this->role, ['admin', 'operator'], true);
    }
}
