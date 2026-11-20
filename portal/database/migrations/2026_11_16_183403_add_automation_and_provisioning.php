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
        Schema::table('users', function (Blueprint $table) {
            $table->text('authentik_refresh_token')->nullable();
        });
        Schema::table('applications', function (Blueprint $table) {
            $table->boolean('auto_deploy')->default(false);
            $table->string('auto_branch')->nullable();
            $table->string('webhook_secret_hash', 64)->nullable();
            $table->unsignedBigInteger('gitlab_hook_id')->nullable();
        });
        Schema::table('deployments', function (Blueprint $table) {
            $table->boolean('automatic')->default(false);
            $table->string('webhook_key', 64)->nullable()->unique();
        });
        Schema::create('vm_provisions', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignId('user_id')->constrained();
            $table->string('cluster_key', 64);
            $table->unsignedInteger('vmid');
            $table->string('state')->default('queued');
            $table->string('stage')->default('queued');
            $table->text('plan');
            $table->json('result')->nullable();
            $table->foreignUuid('server_id')->nullable()->constrained('managed_servers');
            $table->timestamps();
            $table->unique(['cluster_key', 'vmid']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('vm_provisions');
        Schema::table('deployments', function (Blueprint $table) {
            $table->dropUnique(['webhook_key']);
            $table->dropColumn(['automatic', 'webhook_key']);
        });
        Schema::table('applications', fn (Blueprint $table) => $table->dropColumn(['auto_deploy', 'auto_branch', 'webhook_secret_hash', 'gitlab_hook_id']));
        Schema::table('users', fn (Blueprint $table) => $table->dropColumn('authentik_refresh_token'));
    }
};
