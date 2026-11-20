<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('management_runs', function (Blueprint $table) {
            $table->unsignedBigInteger('user_id')->nullable()->change();
            $table->boolean('system_access')->default(false);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (DB::table('management_runs')->whereNull('user_id')->orWhere('system_access', true)->exists()) {
            throw new RuntimeException('Systeem-SSH-historie bestaat. Herstel een volledige back-up.');
        }
        Schema::table('management_runs', function (Blueprint $table) {
            $table->dropColumn('system_access');
            $table->unsignedBigInteger('user_id')->nullable(false)->change();
        });
    }
};
