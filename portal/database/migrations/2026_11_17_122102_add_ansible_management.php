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
        Schema::table('managed_servers', function (Blueprint $table): void {
            $table->boolean('ansible_ready')->default(false);
            $table->text('software_profile')->nullable();
            $table->unsignedInteger('software_revision')->default(0);
        });
        Schema::create('management_runs', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('server_id')->constrained('managed_servers');
            $table->foreignId('user_id')->constrained('users');
            $table->string('action');
            $table->string('state')->default('queued');
            $table->text('plan');
            $table->json('result')->nullable();
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('management_runs');
        Schema::table('managed_servers', fn (Blueprint $table) => $table->dropColumn(['ansible_ready', 'software_profile', 'software_revision']));
    }
};
