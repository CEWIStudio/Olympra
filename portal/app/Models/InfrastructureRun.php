<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class InfrastructureRun extends Model
{
    use HasUuids;

    protected $guarded = [];

    protected $hidden = ['desired', 'connection_key', 'plan_hash'];

    protected function casts(): array
    {
        return ['desired' => 'encrypted:array', 'summary' => 'array', 'expires_at' => 'datetime'];
    }
}
