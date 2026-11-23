<?php

use App\Models\LocalGroup;
use App\Models\ManagedServer;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->boolean('is_active')->default(true);
            $table->boolean('local_login_enabled')->default(false);
            $table->boolean('managed_locally')->default(false);
            $table->string('authentik_subject')->nullable();
            $table->string('authentik_issuer', 500)->nullable();
            $table->unique(['authentik_issuer', 'authentik_subject'], 'users_authentik_identity_unique');
        });
        $issuer = rtrim(Setting::current()['oidc']['issuer'], '/');
        User::withTrashed()->get()->each(function (User $user) use ($issuer): void {
            $changes = ['managed_locally' => true, 'local_login_enabled' => $user->subject === 'local:breakglass'];
            if (str_starts_with($user->subject ?? '', 'authentik:')) {
                $changes['authentik_subject'] = substr($user->subject, 10);
                $changes['authentik_issuer'] = $issuer;
            }
            $user->forceFill($changes)->save();
        });
        foreach (User::withTrashed()->get()->pluck('groups')->merge(ManagedServer::withTrashed()->pluck('groups'))->flatten()->filter()->unique() as $name) {
            LocalGroup::firstOrCreate(['name' => $name], ['description' => 'Overgenomen uit bestaande toegangsinstellingen']);
        }
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->dropUnique('users_authentik_identity_unique');
            $table->dropColumn(['is_active', 'local_login_enabled', 'managed_locally', 'authentik_subject', 'authentik_issuer']);
        });
    }
};
