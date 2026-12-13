<?php

namespace App\Services;

use Illuminate\Database\Eloquent\Builder;

class LocalPasswordReset
{
    public static function credentials(string $email, bool $lock = false): array
    {
        return [
            'email' => strtolower(trim($email)),
            'is_active' => true,
            'local_login_enabled' => true,
            static function (Builder $query) use ($lock): void {
                $query->where('subject', '!=', 'local:breakglass')->whereNull('authentik_subject')->where('subject', 'not like', 'authentik:%');
                if ($lock) {
                    $query->lockForUpdate();
                }
            },
        ];
    }
}
