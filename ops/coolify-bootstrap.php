<?php

use App\Models\InstanceSettings;
use App\Models\User;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

// Executed only inside the pinned Coolify container, not inside Olympra.
require '/var/www/html/vendor/autoload.php';
$app = require '/var/www/html/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
$settings = InstanceSettings::findOrFail(0);
$settings->forceFill(['is_api_enabled' => true, 'is_registration_enabled' => false, 'is_auto_update_enabled' => false, 'is_mcp_server_enabled' => false])->save();
$localhost = App\Models\Server::find(0);
if ($localhost) {
    $localhost->proxy->set('type', 'NONE');
    $localhost->save();
    $localhost->settings->forceFill(['force_disabled' => true, 'is_reachable' => false, 'is_usable' => false, 'is_terminal_enabled' => false, 'is_sentinel_enabled' => false])->save();
}
$user = User::find(0);
if ($user && $user->email !== 'coolify-service@olympra.local') {
    throw new RuntimeException('Refusing to adopt an existing Coolify administrator.');
}
if (! $user) {
    $user = new User;
    $user->forceFill(['id' => 0, 'name' => 'Olympra service', 'email' => 'coolify-service@olympra.local',
        'password' => Hash::make(bin2hex(random_bytes(32))), 'email_verified_at' => now(), 'current_team_id' => 0])->save();
}
if (! DB::table('team_user')->where('user_id', 0)->where('team_id', 0)->exists()) {
    DB::table('team_user')->insert(['user_id' => 0, 'team_id' => 0, 'role' => 'owner', 'created_at' => now(), 'updated_at' => now()]);
}
$user->tokens()->where('name', 'Olympra internal')->delete();
$token = $user->createToken('Olympra internal', ['read', 'read:sensitive', 'write', 'deploy', 'delete'], null, 0);
fwrite(STDOUT, json_encode(['token' => $token->plainTextToken, 'installation' => hash('sha256', config('app.key'))], JSON_THROW_ON_ERROR));
