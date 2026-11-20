<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('subject')->nullable()->unique();
            $table->string('role')->default('viewer');
            $table->json('groups')->nullable();
            $table->text('authentik_token')->nullable();
            $table->timestamp('identity_expires_at')->nullable();
            $table->timestamp('identity_checked_at')->nullable();
        });
        Schema::create('settings', function (Blueprint $table) {
            $table->id();
            $table->text('value');
        });
        Schema::create('managed_servers', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('name');
            $table->string('host');
            $table->integer('port')->default(22);
            $table->string('ssh_user');
            $table->json('groups');
            $table->json('subjects');
            $table->json('snapshot')->nullable();
            $table->timestamps();
        });
        Schema::create('applications', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('server_id')->constrained('managed_servers');
            $table->foreignId('user_id')->constrained();
            $table->string('slug');
            $table->unsignedBigInteger('project');
            $table->integer('port');
            $table->integer('container_port');
            $table->timestamps();
            $table->unique(['server_id', 'slug']);
            $table->unique(['server_id', 'port']);
        });
        Schema::create('deployments', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('server_id')->constrained('managed_servers');
            $table->foreignUuid('application_id')->nullable()->constrained('applications');
            $table->foreignId('user_id')->constrained();
            $table->string('action');
            $table->string('state')->default('queued');
            $table->string('sha')->nullable();
            $table->json('result')->nullable();
            $table->timestamps();
        });
        Schema::create('gitlab_accounts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained();
            $table->string('base');
            $table->text('token');
            $table->string('username');
            $table->timestamps();
        });
        Schema::create('audit_events', function (Blueprint $table) {
            $table->id();
            $table->timestamp('at');
            $table->string('actor');
            $table->string('action');
            $table->string('object');
        });
    }

    public function down(): void
    {
        foreach (['audit_events', 'gitlab_accounts', 'deployments', 'applications', 'managed_servers', 'settings'] as $name) {
            Schema::dropIfExists($name);
        }
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['subject', 'role', 'groups', 'authentik_token', 'identity_expires_at', 'identity_checked_at']);
        });
    }
};
