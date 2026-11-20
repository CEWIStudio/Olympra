<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('deployments', function (Blueprint $table): void {
            $table->foreignId('user_id')->nullable()->change();
            $table->boolean('background_inventory')->default(false);
        });
    }

    public function down(): void
    {
        if (DB::table('deployments')->whereNull('user_id')->exists()) {
            throw new RuntimeException('Achtergrondinventarishistorie bestaat. Herstel een volledige back-up om terug te draaien; systeemhistorie wordt niet verwijderd of aan een gebruiker toegewezen.');
        }
        Schema::table('deployments', function (Blueprint $table): void {
            $table->dropColumn('background_inventory');
            $table->foreignId('user_id')->nullable(false)->change();
        });
    }
};
