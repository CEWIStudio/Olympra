<?php

namespace App\Http\Controllers;

use App\Models\AuditEvent;
use App\Models\Setting;
use App\Models\User;
use App\Services\AppAuthentication;
use App\Services\Identity;
use GuzzleHttp\Client;
use Illuminate\Contracts\View\View;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use Laravel\Socialite\Facades\Socialite;
use SocialiteProviders\Manager\Config;

class AuthentikController extends Controller
{
    private function provider(bool $offline = false): mixed
    {
        $settings = Setting::current()['oidc'];
        $url = parse_url($settings['issuer']);
        $base = $url['scheme'].'://'.$url['host'].(isset($url['port']) ? ':'.$url['port'] : '');

        return Socialite::driver('authentik')->setConfig(new Config($settings['clientId'], $settings['clientSecret'], route('authentik.callback'), ['base_url' => $base]))
            ->setHttpClient(new Client(['timeout' => 10, 'allow_redirects' => false]))->enablePKCE()->setScopes(['openid', 'profile', 'email', ...($offline ? ['offline_access'] : [])]);
    }

    public function redirect(Request $request): RedirectResponse
    {
        $settings = Setting::current();
        $testing = $request->boolean('test');
        abort_unless($settings['authMode'] === 'authentik' || ($testing && $request->user()?->role === 'admin'), 403);
        abort_unless($settings['oidc']['clientId'] && $settings['oidc']['clientSecret'], 422, 'Configureer eerst de Authentik-client.');
        $request->session()->put('auth_test_user', $testing ? $request->user()->id : null);
        $request->session()->put('auth_started_at', time());
        $request->session()->put('auth_offline', $request->boolean('offline'));
        $request->session()->put('auth_link_actor', $request->boolean('offline') ? $request->user()?->id : null);

        return $this->provider($request->boolean('offline'))->redirect();
    }

    public function callback(Request $request): RedirectResponse
    {
        $started = $request->session()->pull('auth_started_at');
        abort_unless($started && time() - $started < 300, 401);
        $tester = $request->session()->pull('auth_test_user');
        try {
            $identity = $this->provider((bool) $request->session()->pull('auth_offline'))->user();
        } catch (\Throwable) {
            abort(401, 'Authentik-login mislukt of verlopen.');
        }
        $raw = $identity->getRaw();
        $groups = array_values(array_filter($raw['groups'] ?? [], 'is_string'));
        $settings = Setting::current();
        $role = Identity::role($groups, $settings['oidc']);
        abort_unless($identity->getId(), 403, 'Geen geldige Authentik-identiteit ontvangen.');
        $actor = $request->session()->pull('auth_link_actor');
        if ($tester) {
            $testerUser = User::findOrFail($tester);
            abort_unless($request->user()?->id === $testerUser->id && $testerUser->is_active && $testerUser->role === 'admin', 403, 'Start de test vanuit een actief Olympra-beheeraccount.');
            Setting::saveCurrent([...$settings, 'oidcVerified' => hash('sha256', serialize($settings['oidc']))]);
            Auth::login(User::findOrFail($tester));
        } else {
            abort_unless($settings['authMode'] === 'authentik', 403);
            $issuer = rtrim($settings['oidc']['issuer'], '/');
            $subject = (string) $identity->getId();
            abort_if(strlen($subject) > 255, 403);
            $user = User::where('authentik_issuer', $issuer)->where('authentik_subject', $subject)->first();
            $email = strtolower(trim((string) ($identity->getEmail() ?: ($raw['email'] ?? ''))));
            $validEmail = filter_var($email, FILTER_VALIDATE_EMAIL);
            $tokens = ['authentik_token' => $identity->token, 'authentik_refresh_token' => $identity->refreshToken,
                'identity_expires_at' => now()->addSeconds(max(1, min($identity->expiresIn ?? 900, 3600))), 'identity_checked_at' => now()];
            if (! $user) {
                $matches = $validEmail ? User::whereRaw('LOWER(email) = ?', [$email])->get() : collect();
                abort_if($matches->count() > 1, 409, 'Meerdere accounts hebben dit e-mailadres. Vraag een beheerder om dit op te lossen.');
                if ($matches->isNotEmpty()) {
                    $user = $matches->first();
                    abort_unless($user->is_active && $user->local_login_enabled && $user->subject !== 'local:breakglass', 403, 'Dit account kan niet automatisch worden gekoppeld. Vraag een beheerder om lokale toegang in te stellen.');
                    abort_if($actor && (int) $actor !== $user->id, 403, 'Koppel de Authentik-identiteit van je eigen account.');
                    $pending = ['userId' => $user->id, 'email' => $email, 'issuer' => $issuer, 'subject' => $subject, 'tokens' => $tokens,
                        'expires' => time() + 300, 'fingerprint' => hash('sha256', serialize($settings['oidc']))];
                    $request->session()->put('auth_pending_link', Crypt::encryptString(json_encode($pending, JSON_THROW_ON_ERROR)));

                    return redirect()->route('authentik.link');
                }
                abort_if($actor, 403, 'Gebruik voor deze koppeling dezelfde identiteit als je Olympra-account.');
                abort(403, 'Er is nog geen Olympra-account voor deze identiteit. Laat een beheerder eerst je lokale account aanmaken.');
            }
            abort_unless($user->is_active, 403, 'Dit Olympra-account is uitgeschakeld.');
            abort_if($actor && (int) $actor !== $user->id, 403, 'Gebruik je eigen Authentik-account.');
            if (! $tokens['authentik_refresh_token']) {
                $tokens['authentik_refresh_token'] = $user->authentik_refresh_token;
            }
            if (! $user->managed_locally) {
                $tokens['role'] = $role;
                $tokens['groups'] = $groups;
                abort_unless($role, 403);
            }
            $user->update($tokens);
            Auth::login($user);
        }
        $request->session()->regenerate();
        AuditEvent::record(Auth::user()->subject, $tester ? 'authentik.test.succeeded' : 'login.authentik');

        return redirect('/');
    }

    private function pendingLink(Request $request): array
    {
        try {
            $pending = json_decode(Crypt::decryptString((string) $request->session()->get('auth_pending_link')), true, flags: JSON_THROW_ON_ERROR);
        } catch (\Throwable) {
            abort(401, 'Koppeling verlopen. Start de Authentik-login opnieuw.');
        }
        $settings = Setting::current();
        abort_unless(($pending['expires'] ?? 0) > time() && $settings['authMode'] === 'authentik'
            && hash_equals($pending['fingerprint'], hash('sha256', serialize($settings['oidc']))), 401, 'Koppeling verlopen of provider gewijzigd. Start de login opnieuw.');

        return $pending;
    }

    public function linkForm(Request $request): View
    {
        $pending = $this->pendingLink($request);

        return view('auth.link-account', [
            'email' => $pending['email'],
            'mfaEnabled' => (bool) User::findOrFail($pending['userId'])->getAppAuthenticationSecret(),
        ]);
    }

    public function confirmLink(Request $request): RedirectResponse
    {
        $request->validate(['password' => 'required|string|max:256', 'code' => 'nullable|digits:6']);
        $pending = $this->pendingLink($request);
        try {
            $user = DB::transaction(function () use ($request, $pending): User {
                $user = User::query()->lockForUpdate()->findOrFail($pending['userId']);
                abort_unless($user->is_active && $user->local_login_enabled && $user->subject !== 'local:breakglass'
                    && strtolower($user->email) === $pending['email'], 403);
                if (! Hash::check($request->string('password')->toString(), $user->password)) {
                    throw ValidationException::withMessages(['password' => 'Het lokale wachtwoord klopt niet.']);
                }
                $secret = $user->getAppAuthenticationSecret();
                if ($secret && ! AppAuthentication::forLocalLogin()->verifyCode($request->string('code')->toString(), $secret, shouldPreventCodeReuse: true)) {
                    throw ValidationException::withMessages(['code' => 'De verificatiecode klopt niet of is verlopen.']);
                }
                abort_if(User::where('authentik_issuer', $pending['issuer'])->where('authentik_subject', $pending['subject'])->where('id', '!=', $user->id)->exists(), 409, 'Deze identiteit is al gekoppeld.');
                $tokens = $pending['tokens'];
                if (! $tokens['authentik_refresh_token']) {
                    $sameIdentity = $user->authentik_issuer === $pending['issuer'] && $user->authentik_subject === $pending['subject'];
                    $tokens['authentik_refresh_token'] = $sameIdentity ? $user->authentik_refresh_token : null;
                }
                $user->update([...$tokens, 'authentik_issuer' => $pending['issuer'], 'authentik_subject' => $pending['subject'], 'managed_locally' => true]);

                return $user;
            });
        } catch (UniqueConstraintViolationException) {
            abort(409, 'Deze identiteit is inmiddels aan een ander account gekoppeld.');
        }
        $request->session()->forget('auth_pending_link');
        Auth::login($user);
        $request->session()->regenerate();
        AuditEvent::record($user->subject, 'authentik.account.linked');

        return redirect('/');
    }
}
