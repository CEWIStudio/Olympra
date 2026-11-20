<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->string('ssh_username')->nullable()->unique();
            $table->text('ssh_public_key')->nullable();
            $table->string('ssh_fingerprint')->nullable();
            $table->string('ssh_download_id', 64)->nullable();
            $table->timestamp('ssh_download_expires_at')->nullable();
        });
        Schema::table('managed_servers', function (Blueprint $table): void {
            $table->json('ssh_access')->nullable();
            $table->string('ssh_sync_state')->nullable();
            $table->unsignedInteger('ssh_sync_revision')->default(0);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('managed_servers', fn (Blueprint $table) => $table->dropColumn(['ssh_access', 'ssh_sync_state', 'ssh_sync_revision']));
        Schema::table('users', function (Blueprint $table): void {
            $table->dropUnique(['ssh_username']);
            $table->dropColumn(['ssh_username', 'ssh_public_key', 'ssh_fingerprint', 'ssh_download_id', 'ssh_download_expires_at']);
        });
    }
};
