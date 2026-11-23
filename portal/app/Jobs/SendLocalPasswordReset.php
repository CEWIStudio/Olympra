<?php

namespace App\Jobs;

use App\Models\Setting;
use App\Services\LocalPasswordReset;
use App\Services\WelcomeMail;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Password;

class SendLocalPasswordReset implements ShouldQueue
{
    use Queueable;

    public function __construct(public string $email) {}

    public function handle(WelcomeMail $mail): void
    {
        $settings = $mail->settings(Setting::current());
        if ($settings['host'] === '' || $settings['fromAddress'] === '') {
            return;
        }

        Password::broker('users')->sendResetLink(LocalPasswordReset::credentials($this->email), $mail->sendPasswordReset(...));
    }
}
