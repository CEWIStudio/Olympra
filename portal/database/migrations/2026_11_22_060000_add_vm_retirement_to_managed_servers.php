<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('managed_servers', function (Blueprint $table) {
            $table->timestamp('retiring_at')->nullable();
            $table->softDeletes();
        });
    }

    public function down(): void
    {
        if (DB::table('managed_servers')->whereNotNull('retiring_at')->orWhereNotNull('deleted_at')->exists()) {
            throw new RuntimeException('VM-verwijderhistorie kan niet worden teruggedraaid. Gebruik een volledige back-up.');
        }
        Schema::table('managed_servers', function (Blueprint $table) {
            $table->dropColumn(['retiring_at', 'deleted_at']);
        });
    }
};
