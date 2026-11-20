<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class ManagementRun extends Model
{
    use HasUuids;

    protected $guarded = [];

    protected $hidden = ['plan'];

    protected function casts(): array
    {
        return ['system_access' => 'boolean', 'plan' => 'encrypted:array', 'result' => 'array'];
    }
}
