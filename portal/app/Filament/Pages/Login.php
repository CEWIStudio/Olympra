<?php

namespace App\Filament\Pages;

use App\Models\Setting;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Component;
use Illuminate\Contracts\Support\Htmlable;

class Login extends \Filament\Auth\Pages\Login
{
    public function getTitle(): string|Htmlable
    {
        return 'Aanmelden';
    }

    public function getHeading(): string|Htmlable
    {
        return 'Welkom bij '.Setting::current()['name'];
    }

    public function getSubheading(): string|Htmlable|null
    {
        return 'One place to oversee it all.';
    }

    protected function getEmailFormComponent(): Component
    {
        return TextInput::make('email')->label('E-mailadres')->email()->required()->autocomplete('username')->autofocus();
    }

    protected function getCredentialsFromFormData(array $data): array
    {
        return ['email' => strtolower(trim($data['email'])), 'password' => $data['password'], 'is_active' => true,
            fn ($query) => $query->where('local_login_enabled', true)->orWhere('subject', 'local:breakglass')];
    }
}
