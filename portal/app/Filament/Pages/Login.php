<?php

namespace App\Filament\Pages;

use App\Models\Setting;
use Filament\Auth\Http\Responses\Contracts\LoginResponse;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Component;
use Illuminate\Contracts\Support\Htmlable;

class Login extends \Filament\Auth\Pages\Login
{
    public function authenticate(): ?LoginResponse
    {
        if (\App\Services\AccessPolicy::active()) {
            $this->data['remember'] = false;
        }
        if (parent::authenticate() !== null) {
            session()->forget('url.intended');
            if (\App\Services\AccessPolicy::active()) {
                session()->put('factor.user', auth()->id());
            }
            $this->redirect('/workspace');
        }

        return null;
    }

    public function getTitle(): string|Htmlable
    {
        return 'Aanmelden';
    }

    public function getHeading(): string|Htmlable
    {
        return 'Welkom bij '.Setting::current()['name'];
    }

    protected function getEmailFormComponent(): Component
    {
        return TextInput::make('email')->label('E-mailadres')->email()->required()->autocomplete('username')->autofocus();
    }

    protected function getCredentialsFromFormData(array $data): array
    {
        return ['email' => strtolower(trim($data['email'])), 'password' => $data['password'], 'is_active' => true,
            fn ($query) => $query->when(\App\Services\AccessPolicy::active() && ! \App\Services\AccessPolicy::local(request()),
                fn ($q) => $q->where('subject', '!=', 'local:breakglass'))->where(fn ($allowed) => $allowed->where('local_login_enabled', true)->orWhere('subject', 'local:breakglass'))];
    }
}
