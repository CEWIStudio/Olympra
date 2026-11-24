<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class TestDatabaseAccess extends Model
{
    protected $table = 'test_database_access';

    protected $primaryKey = 'user_id';

    public $timestamps = false;

    public $incrementing = false;

    protected $guarded = [];

    protected $hidden = ['credentials'];

    protected function casts(): array
    {
        return ['credentials' => 'encrypted:array', 'enabled' => 'boolean', 'quota' => 'integer'];
    }
}
