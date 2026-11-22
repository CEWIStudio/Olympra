<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('stack_routes', function (Blueprint $table): void {
            $table->string('exposure')->default('internal');
            $table->string('applied_exposure')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('stack_routes', fn (Blueprint $table) => $table->dropColumn(['exposure', 'applied_exposure']));
    }
};
