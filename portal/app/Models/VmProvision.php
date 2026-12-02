<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class VmProvision extends Model
{
    use HasUuids;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['plan' => 'encrypted:array', 'result' => 'array', 'vmid' => 'integer'];
    }

    public function environment(): ?string
    {
        return ($this->plan['profile'] ?? null) === 'database-test' ? 'test' : ($this->plan['environment'] ?? null);
    }

    public function isTestDatabaseHost(): bool
    {
        return $this->databaseEngine() === 'postgresql' && in_array($this->environment(), ['test', 'all'], true);
    }

    public function databaseEngine(): ?string
    {
        return in_array($this->plan['profile'] ?? null, ['database', 'database-test'], true)
            ? ($this->plan['databaseEngine'] ?? 'postgresql')
            : null;
    }
}
