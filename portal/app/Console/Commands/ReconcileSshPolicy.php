<?php

namespace App\Console\Commands;

use App\Services\AutomaticSshAccess;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('olympra:ssh-reconcile')]
#[Description('Synchroniseer SSH/sudo met Olympra-rollen en servertoewijzingen')]
class ReconcileSshPolicy extends Command
{
    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        AutomaticSshAccess::changed();
        $this->info('Automatische SSH-rechtencontrole ingepland.');

        return self::SUCCESS;
    }
}
