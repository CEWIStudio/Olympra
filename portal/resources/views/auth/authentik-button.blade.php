@php($settings = \App\Models\Setting::current())
<div class="mb-6 space-y-4">
    @if (session('status'))
        <p class="olympra-login-description text-center text-sm" role="status">{{ session('status') }}</p>
    @endif
    @if ($settings['authMode'] === 'authentik')
        <x-filament::button :href="route('authentik.redirect')" tag="a" size="lg" class="w-full" icon="heroicon-o-shield-check">Aanmelden met Authentik</x-filament::button>
        <p class="olympra-login-description text-center text-sm">Je kunt ook aanmelden met je lokale {{ $settings['name'] }}-account.</p>
    @else
        <p class="olympra-login-description text-center text-sm">Meld je aan met je {{ $settings['name'] }}-account.</p>
    @endif
    @if (! empty($settings['welcomeMail']['host']) && ! empty($settings['welcomeMail']['fromAddress']))
        <p class="text-center text-sm"><a href="{{ route('local-password.request', absolute: false) }}" style="color: var(--brand-accent)">Lokaal wachtwoord vergeten?</a></p>
    @endif
</div>
@if (! \App\Services\Branding::current()['backgroundFile'])
    <label class="ambient-switch"><input class="ambient-pause" type="checkbox"> Achtergrond pauzeren</label>
@endif
