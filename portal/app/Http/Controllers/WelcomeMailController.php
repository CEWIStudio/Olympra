<?php

namespace App\Http\Controllers;

use App\Models\AuditEvent;
use App\Models\Setting;
use App\Services\WelcomeMail;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class WelcomeMailController extends Controller
{
    public function show(Request $request, WelcomeMail $mail): JsonResponse
    {
        abort_unless($request->user()->isSuperUser(), 403);
        $settings = $mail->settings(Setting::current());
        $hasPassword = $settings['password'] !== '';
        unset($settings['password']);

        return response()->json([...$settings, 'hasPassword' => $hasPassword, 'testRecipient' => $request->user()->email]);
    }

    public function store(Request $request, WelcomeMail $mail): JsonResponse
    {
        abort_unless($request->user()->isSuperUser(), 403);
        $data = $request->validate([
            'enabled' => 'required|boolean',
            'host' => ['nullable', 'required_if:enabled,true', 'string', 'max:253', 'regex:/^[a-z0-9](?:[a-z0-9.-]*[a-z0-9])?$/iD'],
            'port' => 'required|integer|min:1|max:65535',
            'scheme' => 'required|in:smtp,smtps',
            'username' => 'nullable|string|max:255',
            'password' => 'nullable|string|max:1024',
            'clearPassword' => 'sometimes|boolean',
            'fromAddress' => 'nullable|required_if:enabled,true|email:rfc|max:254',
            'subject' => ['required', 'string', 'max:150', 'not_regex:/[\r\n]/'],
            'body' => 'required|string|max:5000',
        ]);

        DB::transaction(function () use ($data, $mail): void {
            $hub = Setting::query()->lockForUpdate()->find(1)?->value ?? Setting::current();
            $previous = $mail->settings($hub);
            $host = strtolower($data['host'] ?? '');
            $username = $data['username'] ?? '';
            $sameConnection = $host === $previous['host'] && $username === $previous['username']
                && (int) $data['port'] === (int) $previous['port'] && $data['scheme'] === $previous['scheme'];
            $password = ($data['clearPassword'] ?? false) ? '' : ($data['password'] ?? ($sameConnection ? $previous['password'] : ''));
            unset($data['clearPassword']);
            $hub['welcomeMail'] = [...$data, 'host' => $host, 'username' => $username,
                'password' => $password, 'fromAddress' => $data['fromAddress'] ?? ''];
            Setting::saveCurrent($hub);
        });
        AuditEvent::record($request->user()->subject, 'settings.welcome-mail.updated');

        return response()->json(['ok' => true]);
    }

    public function test(Request $request, WelcomeMail $mail): JsonResponse
    {
        abort_unless($request->user()->isSuperUser(), 403);
        try {
            $mail->send($request->user(), test: true);
        } catch (RuntimeException) {
            abort(422, 'Testmail mislukt. Controleer de opgeslagen SMTP-server, poort, TLS, inloggegevens en afzender.');
        }

        return response()->json(['ok' => true]);
    }
}
