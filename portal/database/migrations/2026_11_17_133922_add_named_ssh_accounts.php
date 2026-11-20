<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('ssh_account_names', function (Blueprint $table): void {
            $table->string('name', 31)->primary();
            $table->foreignId('user_id')->constrained('users');
        });
        foreach (DB::table('users')->whereNotNull('ssh_username')->get(['id', 'ssh_username']) as $user) {
            DB::table('ssh_account_names')->insert(['name' => $user->ssh_username, 'user_id' => $user->id]);
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('ssh_account_names');
    }
};
