<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Setting extends Model
{
    public $timestamps = false;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['value' => 'encrypted:array'];
    }

    public static function current(): array
    {
        return static::find(1)?->value ?? [
            'name' => 'Olympra', 'authMode' => 'local', 'gitlabUrl' => '', 'proxmox' => ['url' => '', 'tokenId' => '', 'tokenSecret' => ''],
            'oidc' => ['issuer' => 'https://auth.dero-groep.nl/application/o/olympra/', 'clientId' => '', 'clientSecret' => '',
                'adminGroup' => 'olympra-admins', 'operatorGroup' => 'olympra-operators', 'viewerGroup' => 'olympra-viewers'],
        ];
    }

    public static function saveCurrent(array $value): void
    {
        static::updateOrCreate(['id' => 1], ['value' => $value]);
    }
}
