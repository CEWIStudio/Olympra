<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('managed_servers', fn (Blueprint $table) => $table->boolean('database_host')->default(false));
    }

    public function down(): void
    {
        Schema::table('managed_servers', fn (Blueprint $table) => $table->dropColumn('database_host'));
    }
};
