<?php

namespace App\Console\Commands;

use App\Services\InventoryCollection;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

#[Signature('olympra:inventory-collect')]
#[Description('Queue due read-only server inventory independently of user sessions')]
class CollectInventory extends Command
{
    public function handle(InventoryCollection $inventory): int
    {
        $queued = $inventory->collectDue();
        Cache::put('inventory:collector', ['observedAt' => now()->toIso8601String(), 'queued' => $queued], now()->addDays(2));
        $this->info('Inventarisatietaken ingepland: '.$queued);

        return self::SUCCESS;
    }
}
