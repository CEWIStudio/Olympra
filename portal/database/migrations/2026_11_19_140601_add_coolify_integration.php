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
        Schema::table('managed_servers', function (Blueprint $table): void {
            $table->text('coolify')->nullable();
        });
        Schema::table('applications', function (Blueprint $table): void {
            $table->string('engine')->default('local');
            $table->string('provider_uuid')->nullable()->unique();
            $table->text('provider_data')->nullable();
        });
        Schema::create('stack_moves', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('application_id')->constrained('applications');
            $table->foreignUuid('source_id')->constrained('managed_servers');
            $table->foreignUuid('target_id')->constrained('managed_servers');
            $table->unsignedInteger('target_port');
            $table->foreignId('user_id')->constrained('users');
            $table->string('state');
            $table->text('plan');
            $table->text('result')->nullable();
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (DB::table('stack_moves')->exists() || DB::table('applications')->where('engine', 'coolify')->exists() || DB::table('managed_servers')->whereNotNull('coolify')->exists()) {
            throw new RuntimeException('Coolify-beheerhistorie bestaat. Herstel een volledige back-up in plaats van deze migratie terug te draaien.');
        }
        Schema::dropIfExists('stack_moves');
        Schema::table('applications', fn (Blueprint $table) => $table->dropColumn(['engine', 'provider_uuid', 'provider_data']));
        Schema::table('managed_servers', fn (Blueprint $table) => $table->dropColumn('coolify'));
    }
};
