<?php

namespace App\Http\Controllers;

use App\Models\AuditEvent;
use App\Models\Setting;
use App\Models\User;
use App\Services\AppAuthentication;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class AccountMfaController extends Controller
{
    private const SESSION_KEY = 'account.mfa_setup';

    public function setup(Request $request): JsonResponse
    {
        $user = $request->user();
        abort_if(\App\Services\AccessPolicy::active() && $user->subject === 'local:breakglass', 403);
        $this->ensureLocalLogin($user);
        abort_if($user->getAppAuthenticationSecret(), 409, 'Tweestapsverificatie is al ingeschakeld.');
        $provider = AppAuthentication::forLocalLogin();
        $secret = $provider->generateSecret();
        $qrCode = $provider->setupQrCode($user->email, Setting::current()['name'], $secret);
        $request->session()->put(self::SESSION_KEY, encrypt([
            'userId' => $user->id, 'secret' => $secret, 'expires' => now()->addMinutes(10)->timestamp,
        ]));

        return response()->json(['secret' => $secret, 'qrCode' => $qrCode])->header('Cache-Control', 'no-store');
    }

    public function enable(Request $request): JsonResponse
    {
        abort_if(\App\Services\AccessPolicy::active() && $request->user()->subject === 'local:breakglass', 403);
        $data = $request->validate(['password' => 'required|string|max:256', 'code' => 'required|digits:6']);
        $pending = $request->session()->get(self::SESSION_KEY);
        abort_unless(is_string($pending), 409, 'Start de MFA-configuratie opnieuw.');
        $setup = decrypt($pending);
        abort_unless($setup['userId'] === $request->user()->id && $setup['expires'] > now()->timestamp, 409, 'De MFA-configuratie is verlopen. Start opnieuw.');

        $recoveryCodes = DB::transaction(function () use ($data, $request, $setup): array {
            $user = User::query()->lockForUpdate()->findOrFail($request->user()->id);
            $this->ensureLocalLogin($user);
            abort_if($user->getAppAuthenticationSecret(), 409, 'Tweestapsverificatie is al ingeschakeld.');
            abort_unless(Hash::check($data['password'], $user->password), 403, 'Het lokale wachtwoord klopt niet.');
            $provider = AppAuthentication::forLocalLogin();
            if (! $provider->verifyCode((string) $data['code'], $setup['secret'])) {
                throw ValidationException::withMessages(['code' => 'De verificatiecode klopt niet of is verlopen.']);
            }

            $codes = $provider->generateRecoveryCodes();
            $provider->saveSecret($user, $setup['secret']);
            $provider->saveRecoveryCodes($user, $codes);
            $this->revokeOtherSessions($request, $user);
            AuditEvent::record($user->subject, 'account.mfa.enabled');

            return $codes;
        });
        $request->session()->regenerate();
        $request->session()->forget(self::SESSION_KEY);

        return response()->json(['recoveryCodes' => $recoveryCodes])->header('Cache-Control', 'no-store');
    }

    public function disable(Request $request): JsonResponse
    {
        abort_if(\App\Services\AccessPolicy::active(), 403, 'MFA is verplicht.');
        $data = $request->validate(['password' => 'required|string|max:256', 'code' => 'required|string|max:64']);
        DB::transaction(function () use ($request, $data): void {
            $user = User::query()->lockForUpdate()->findOrFail($request->user()->id);
            $this->ensureLocalLogin($user);
            abort_unless(Hash::check($data['password'], $user->password), 403, 'Het lokale wachtwoord klopt niet.');
            $provider = AppAuthentication::forLocalLogin();
            $secret = $user->getAppAuthenticationSecret();
            abort_unless($secret, 409, 'Tweestapsverificatie is al uitgeschakeld.');
            $code = $data['code'];
            $valid = preg_match('/^[0-9]{6}$/D', $code)
                ? $provider->verifyCode($code, $secret)
                : collect($provider->getRecoveryCodes($user))->contains(fn (string $hash): bool => Hash::check($code, $hash));
            if (! $valid) {
                throw ValidationException::withMessages(['code' => 'De verificatiecode of herstelcode klopt niet.']);
            }

            $provider->saveSecret($user, null);
            $provider->saveRecoveryCodes($user, null);
            $this->revokeOtherSessions($request, $user);
            AuditEvent::record($user->subject, 'account.mfa.disabled');
        });
        $request->session()->forget(self::SESSION_KEY);

        return response()->json(['ok' => true]);
    }

    private function ensureLocalLogin(User $user): void
    {
        abort_unless($user->is_active && ($user->local_login_enabled || $user->subject === 'local:breakglass'), 403);
    }

    private function revokeOtherSessions(Request $request, User $user): void
    {
        $user->setRememberToken(Str::random(60));
        $user->save();
        if (config('session.driver') === 'database') {
            DB::connection(config('session.connection'))->table(config('session.table'))
                ->where('user_id', $user->id)->where('id', '!=', $request->session()->getId())->delete();
        }
    }
}
