<?php

namespace App\Services;

use App\Models\Setting;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

class Identity
{
    public static function role(array $groups, array $settings): ?string
    {
        foreach (['admin' => 'adminGroup', 'operator' => 'operatorGroup', 'viewer' => 'viewerGroup'] as $role => $key) {
            if (in_array($settings[$key], $groups, true)) {
                return $role;
            }
        }

        return null;
    }

    public function refresh(User $user, bool $force = false): void
    {
        abort_unless($user->is_active, 403, 'Je Olympra-account is uitgeschakeld.');
        if (str_starts_with($user->subject ?? '', 'local:') || ($user->managed_locally && $user->local_login_enabled)) {
            return;
        }
        $settings = Setting::current();
        abort_unless($settings['authMode'] === 'authentik', 401);
        if (! $force && $user->identity_expires_at?->isFuture() && $user->identity_checked_at?->gt(now()->subMinute())) {
            return;
        }
        abort_unless(! $user->authentik_issuer || $user->authentik_issuer === rtrim($settings['oidc']['issuer'], '/'), 401, 'De identiteitprovider is gewijzigd. Meld opnieuw aan.');
        $base = parse_url($settings['oidc']['issuer']);
        $url = $base['scheme'].'://'.$base['host'].(isset($base['port']) ? ':'.$base['port'] : '');
        if (! $user->identity_expires_at?->isFuture()) {
            Cache::lock('identity-refresh:'.$user->id, 30)->block(12, function () use ($user, $url, $settings): void {
                $user->refresh();
                if ($user->identity_expires_at?->isFuture()) {
                    return;
                }
                abort_unless($user->authentik_refresh_token, 401, 'Meld opnieuw aan met Authentik en offline_access.');
                $tokens = Http::asForm()->timeout(10)->withoutRedirecting()->post($url.'/application/o/token/', [
                    'grant_type' => 'refresh_token', 'refresh_token' => $user->authentik_refresh_token,
                    'client_id' => $settings['oidc']['clientId'], 'client_secret' => $settings['oidc']['clientSecret'],
                ]);
                abort_unless($tokens->successful() && is_string($tokens->json('access_token')) && is_numeric($tokens->json('expires_in')), 401);
                $user->update(['authentik_token' => $tokens->json('access_token'),
                    'authentik_refresh_token' => $tokens->json('refresh_token') ?: $user->authentik_refresh_token,
                    'identity_expires_at' => now()->addSeconds(max(1, min((int) $tokens->json('expires_in'), 3600)))]);
            });
        }
        $response = Http::withToken($user->authentik_token)->timeout(10)->withoutRedirecting()->get($url.'/application/o/userinfo/');
        abort_unless($response->successful() && (string) ($response->json('sub') ?? '') === ($user->authentik_subject ?? substr($user->subject, 10)), 401);
        $groups = array_values(array_filter($response->json('groups') ?? [], 'is_string'));
        $role = self::role($groups, $settings['oidc']);
        if ($user->managed_locally) {
            $user->update(['identity_checked_at' => now()]);

            return;
        }
        abort_unless($role, 403);
        $user->update(['groups' => $groups, 'role' => $role, 'identity_checked_at' => now()]);
    }
}
