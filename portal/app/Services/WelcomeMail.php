<?php

namespace App\Services;

use App\Models\Setting;
use App\Models\User;
use RuntimeException;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mailer\Mailer;
use Symfony\Component\Mailer\Transport\Dsn;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransportFactory;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;

class WelcomeMail
{
    public function settings(array $hub): array
    {
        return array_replace([
            'enabled' => false, 'host' => '', 'port' => 587, 'scheme' => 'smtp',
            'username' => '', 'password' => '', 'fromAddress' => '',
            'subject' => 'Welkom bij {hubnaam}',
            'body' => "Hallo {naam},\n\nJe account bij {hubnaam} is aangemaakt. Je kunt je aanmelden via:\n{aanmeldlink}",
        ], $hub['welcomeMail'] ?? []);
    }

    public function send(User $user, bool $test = false): void
    {
        $hub = Setting::current();
        $settings = $this->settings($hub);
        if (! $test && (! $settings['enabled'] || ! $user->is_active)) {
            return;
        }
        $variables = [
            '{hubnaam}' => $hub['name'],
            '{naam}' => $user->name,
            '{aanmeldlink}' => rtrim(($hub['publicUrl'] ?? '') ?: config('app.url'), '/').'/login',
        ];
        $subject = ($test ? '[Test] ' : '').strtr($settings['subject'], $variables);
        $this->sendText($user, $hub['name'], $settings, $subject, strtr($settings['body'], $variables));
    }

    public function sendPasswordReset(User $user, string $token): void
    {
        $hub = Setting::current();
        $base = rtrim(($hub['publicUrl'] ?? '') ?: config('app.url'), '/');
        $url = $base.route('local-password.reset', ['token' => $token], absolute: false);
        $minutes = config('auth.passwords.users.expire');
        $this->sendText($user, $hub['name'], $this->settings($hub), 'Wachtwoord herstellen bij '.$hub['name'],
            "Hallo {$user->name},\n\nStel binnen {$minutes} minuten een nieuw wachtwoord in via deze link:\n{$url}\n\nHeb je dit niet aangevraagd? Dan kun je deze e-mail negeren.");
    }

    private function sendText(User $user, string $hubName, array $settings, string $subject, string $body): void
    {
        if ($settings['host'] === '' || $settings['fromAddress'] === '') {
            throw new RuntimeException('Stel eerst een SMTP-server en afzender in.');
        }
        $message = (new Email)
            ->from(new Address($settings['fromAddress'], str_replace(["\r", "\n"], ' ', $hubName)))
            ->to($user->email)
            ->subject(str_replace(["\r", "\n"], ' ', $subject))
            ->text($body);
        $transport = (new EsmtpTransportFactory)->create(new Dsn(
            $settings['scheme'], $settings['host'],
            $settings['username'] !== '' ? $settings['username'] : null,
            $settings['password'] !== '' ? $settings['password'] : null,
            (int) $settings['port'], ['require_tls' => true],
        ));
        $transport->getStream()->setTimeout(8);
        try {
            (new Mailer($transport))->send($message);
        } catch (TransportExceptionInterface) {
            throw new RuntimeException('SMTP accepteerde de e-mail niet. Controleer host, poort, TLS, inloggegevens en afzender.');
        }
    }
}
