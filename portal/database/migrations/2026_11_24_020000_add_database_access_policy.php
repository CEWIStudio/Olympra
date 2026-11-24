<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->unsignedSmallInteger('test_database_quota')->nullable();
        });
        Schema::table('test_database_access', function (Blueprint $table): void {
            $table->boolean('revocation_pending')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('test_database_access', fn (Blueprint $table) => $table->dropColumn('revocation_pending'));
        Schema::table('users', fn (Blueprint $table) => $table->dropColumn('test_database_quota'));
    }
};
