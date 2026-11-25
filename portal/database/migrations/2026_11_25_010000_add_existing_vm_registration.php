<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('managed_servers', function (Blueprint $table): void {
            $table->string('external_cluster', 64)->nullable();
            $table->unsignedInteger('external_vmid')->nullable();
            $table->string('external_identity', 64)->nullable();
            $table->boolean('external_inventory')->default(false);
            $table->unique(['external_cluster', 'external_vmid']);
        });
    }

    public function down(): void
    {
        Schema::table('managed_servers', function (Blueprint $table): void {
            $table->dropUnique(['external_cluster', 'external_vmid']);
            $table->dropColumn(['external_cluster', 'external_vmid', 'external_identity', 'external_inventory']);
        });
    }
};
