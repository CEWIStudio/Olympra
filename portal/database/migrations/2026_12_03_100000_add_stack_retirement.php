<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('applications', function (Blueprint $table): void {
            $table->integer('port')->nullable()->change();
            $table->softDeletes();
        });
    }

    public function down(): void
    {
        if (\Illuminate\Support\Facades\DB::table('applications')->whereNull('port')->exists()) {
            throw new \RuntimeException('Er bestaan verwijderde stacks met bewaarde taakgeschiedenis.');
        }
        Schema::table('applications', function (Blueprint $table): void {
            $table->dropSoftDeletes();
            $table->integer('port')->nullable(false)->change();
        });
    }
};
