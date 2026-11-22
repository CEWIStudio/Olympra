<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class StackRoute extends Model
{
    protected $primaryKey = 'application_id';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['sequence' => 'integer'];
    }
}
