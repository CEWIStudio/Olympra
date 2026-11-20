<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('zabbix_host_registrations', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('server_id')->unique()->constrained('managed_servers')->cascadeOnDelete();
            $table->string('state', 30);
            $table->text('plan');
            $table->string('host_id', 30)->nullable();
            $table->json('result')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        if (DB::table('zabbix_host_registrations')->exists()) {
            throw new RuntimeException('Zabbix-registratiehistorie bestaat. Herstel een volledige back-up om terug te draaien; hosts en historie worden niet automatisch verwijderd.');
        }
        Schema::dropIfExists('zabbix_host_registrations');
    }
};
