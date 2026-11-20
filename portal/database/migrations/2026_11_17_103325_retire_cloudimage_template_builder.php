<?php

use App\Models\VmProvision;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::table('jobs')->where('queue', 'templates')->delete();
        VmProvision::whereIn('state', ['queued', 'running'])->each(function (VmProvision $row): void {
            if (($row->plan['kind'] ?? 'vm') === 'template') {
                $row->update(['state' => 'interrupted', 'result' => [...($row->result ?? []), 'error' => 'Templatebouwer verwijderd. Controleer eventueel Proxmox VMID '.$row->vmid.' en importbestanden. Geen VM of template is automatisch verwijderd.']]);
            }
        });
    }

    public function down(): void
    {
        // Retired tasks must never be restarted by a migration rollback.
    }
};
