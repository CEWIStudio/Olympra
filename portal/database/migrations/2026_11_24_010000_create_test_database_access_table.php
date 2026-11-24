<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('test_database_access', function (Blueprint $table): void {
            $table->foreignId('user_id')->primary()->constrained('users')->restrictOnDelete();
            $table->foreignUuid('host_id')->constrained('managed_servers')->restrictOnDelete();
            $table->unsignedSmallInteger('quota');
            $table->boolean('enabled')->default(false);
            $table->text('credentials');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('test_database_access');
    }
};
