<?php

namespace App\Services;

use App\Models\ManagedServer;
use App\Models\Setting;
use App\Models\VmProvision;

class VmLayout
{
    public function validate(string $root): string
    {
        abort_unless(preg_match('~^/srv/[a-z][a-z0-9_-]{0,47}$~D', $root), 422, 'Gebruik één map direct onder /srv, bijvoorbeeld /srv/dse; alleen kleine letters, cijfers, _ en -.');

        return $root;
    }

    public function settings(): array
    {
        return $this->describe($this->validate(Setting::current()['vmLayout']['root'] ?? '/srv/olympra'));
    }

    public function describe(string $root): array
    {
        return ['root' => $root, 'apps' => $root.'/apps', 'stacks' => $root.'/stacks', 'storage' => $root.'/storage'];
    }

    public function forServer(ManagedServer $server): ?array
    {
        $row = VmProvision::where('server_id', $server->id)->where('state', 'succeeded')->first();
        $root = $row?->plan['vmRoot'] ?? null;

        return $root ? $this->describe($this->validate($root)) : null;
    }
}
