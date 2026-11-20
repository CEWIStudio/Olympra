<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class GitlabAccount extends Model
{
    protected $guarded = [];

    protected $hidden = ['token'];

    protected function casts(): array
    {
        return ['token' => 'encrypted'];
    }
}
