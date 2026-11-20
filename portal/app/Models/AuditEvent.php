<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AuditEvent extends Model
{
    public $timestamps = false;

    protected $guarded = [];

    public static function record(string $actor, string $action, string $object = ''): void
    {
        static::create(['actor' => $actor, 'action' => $action, 'object' => $object, 'at' => now()]);
    }
}
