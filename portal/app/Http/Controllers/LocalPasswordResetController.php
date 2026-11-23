<?php

namespace App\Http\Controllers;

use App\Jobs\SendLocalPasswordReset;
use App\Models\AuditEvent;
use App\Models\User;
use App\Services\LocalPasswordReset;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;

class LocalPasswordResetController extends Controller
{
    public function show(?string $token = null): Response
    {
        return response()->view('auth.local-password-reset', ['token' => $token])
            ->header('Cache-Control', 'no-store')
            ->header('Referrer-Policy', 'no-referrer');
    }

    public function send(Request $request): RedirectResponse
    {
        $data = $request->validate(['email' => 'required|email:rfc|max:254']);
        SendLocalPasswordReset::dispatch(strtolower(trim($data['email'])));

        return redirect()->route('local-password.request')
            ->with('status', 'Als dit e-mailadres bij een lokaal account hoort dat kan worden hersteld, ontvang je een e-mail.');
    }

    public function reset(Request $request, string $token): RedirectResponse
    {
        $data = $request->validate([
            'email' => 'required|email:rfc|max:254',
            'password' => 'required|string|min:16|max:256|confirmed',
        ]);
        $credentials = [...LocalPasswordReset::credentials($data['email'], lock: true),
            'token' => $token, 'password' => $data['password']];
        $status = DB::transaction(fn () => Password::broker('users')->reset($credentials, function (User $user, string $password): void {
            $user->forceFill(['password' => $password, 'remember_token' => Str::random(60)])->save();
            DB::table('sessions')->where('user_id', $user->id)->delete();
            AuditEvent::record($user->subject, 'user.password.reset', (string) $user->id);
        }));
        if ($status !== Password::PasswordReset) {
            return redirect()->route('local-password.reset', ['token' => $token])
                ->withErrors(['email' => 'Deze resetlink is ongeldig of verlopen. Vraag een nieuwe link aan.']);
        }

        return redirect('/login')->with('status', 'Je wachtwoord is gewijzigd. Je kunt je nu aanmelden.');
    }
}
