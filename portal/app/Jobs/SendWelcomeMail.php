<?php

namespace App\Jobs;

use App\Models\User;
use App\Services\WelcomeMail;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class SendWelcomeMail implements ShouldQueue
{
    use Queueable;

    public function __construct(public int $userId, public string $email) {}

    public function handle(WelcomeMail $mail): void
    {
        $user = User::find($this->userId);
        if ($user && $user->email === $this->email) {
            $mail->send($user);
        }
    }
}
