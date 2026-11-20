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
        Schema::create('kuma_monitors', function (Blueprint $table): void {
            $table->unsignedBigInteger('id')->primary();
            $table->foreignUuid('server_id')->nullable()->constrained('managed_servers')->nullOnDelete();
            $table->string('name', 200);
            $table->string('type', 50);
            $table->json('groups')->nullable();
            $table->boolean('active')->default(true);
            $table->boolean('present')->default(true);
            $table->boolean('maintenance')->default(false);
            $table->unsignedInteger('interval')->default(60);
            $table->unsignedTinyInteger('status')->nullable();
            $table->double('ping')->nullable();
            $table->double('uptime_24h')->nullable();
            $table->timestamp('checked_at')->nullable();
            $table->timestamp('observed_at')->nullable();
        });
        Schema::create('kuma_samples', function (Blueprint $table): void {
            $table->unsignedBigInteger('kuma_monitor_id');
            $table->foreign('kuma_monitor_id')->references('id')->on('kuma_monitors')->cascadeOnDelete();
            $table->timestamp('checked_at');
            $table->unsignedTinyInteger('status');
            $table->double('ping')->nullable();
            $table->primary(['kuma_monitor_id', 'checked_at']);
            $table->index('checked_at');
        });
        Schema::table('managed_servers', function (Blueprint $table): void {
            $table->string('kuma_registration_state')->nullable();
            $table->unsignedBigInteger('kuma_monitor_id')->nullable();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('managed_servers', fn (Blueprint $table) => $table->dropColumn(['kuma_registration_state', 'kuma_monitor_id']));
        Schema::dropIfExists('kuma_samples');
        Schema::dropIfExists('kuma_monitors');
    }
};
