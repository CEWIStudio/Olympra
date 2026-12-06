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
        Schema::table('kuma_monitors', function (Blueprint $table) {
            $table->foreignUuid('application_id')->nullable()->unique()->constrained('applications')->nullOnDelete();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('kuma_monitors', function (Blueprint $table) {
            $table->dropConstrainedForeignId('application_id');
        });
    }
};
