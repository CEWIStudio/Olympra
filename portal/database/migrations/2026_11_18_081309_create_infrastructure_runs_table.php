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
        Schema::create('infrastructure_runs', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('provision_id')->constrained('vm_provisions')->restrictOnDelete();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->string('state', 30);
            $table->text('desired');
            $table->json('summary')->nullable();
            $table->string('connection_key', 64)->nullable();
            $table->string('plan_hash', 64)->nullable();
            $table->text('error')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (DB::table('infrastructure_runs')->exists()) {
            throw new RuntimeException('OpenTofu-historie bestaat. Herstel een volledige back-up in plaats van deze migratie terug te draaien.');
        }
        Schema::dropIfExists('infrastructure_runs');
    }
};
