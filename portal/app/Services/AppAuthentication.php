<?php

namespace App\Services;

use chillerlan\QRCode\QRCode;
use Filament\Auth\MultiFactor\App\AppAuthentication as FilamentAppAuthentication;
use Filament\Auth\MultiFactor\App\Contracts\HasAppAuthenticationRecovery;
use SensitiveParameter;

class AppAuthentication extends FilamentAppAuthentication
{
    public static function forLocalLogin(): static
    {
        return static::make()->codeWindow(1)->recoverable();
    }

    /** @return array<string> */
    public function getRecoveryCodes(HasAppAuthenticationRecovery $user): array
    {
        return $user->getAppAuthenticationRecoveryCodes() ?? [];
    }

    public function setupQrCode(string $account, string $issuer, #[SensitiveParameter] string $secret): string
    {
        return (new QRCode)->render($this->google2FA->getQRCodeUrl($issuer, $account, $secret));
    }
}
