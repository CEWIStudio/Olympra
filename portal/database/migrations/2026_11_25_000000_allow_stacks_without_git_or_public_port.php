<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('applications', function (Blueprint $table): void {
            $table->unsignedBigInteger('project')->nullable()->change();
            $table->integer('port')->nullable()->change();
            $table->integer('container_port')->nullable()->change();
        });
    }
};
