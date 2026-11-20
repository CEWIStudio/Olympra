<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class KumaSample extends Model
{
    public $timestamps = false;

    public $incrementing = false;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['checked_at' => 'datetime', 'status' => 'integer', 'ping' => 'float'];
    }
}
