<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('stack_routes', function (Blueprint $table): void {
            $table->uuid('application_id')->primary();
            $table->foreign('application_id')->references('id')->on('applications')->restrictOnDelete();
            $table->string('domain', 253)->unique();
            $table->unsignedInteger('sequence')->default(0);
            $table->string('state')->default('pending');
            $table->string('applied_host')->nullable();
            $table->string('checksum', 64)->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('stack_routes');
    }
};
