@php($settings = \App\Models\Setting::current())
<div class="mb-6 space-y-4">
    @if ($settings['authMode'] === 'authentik')
        <x-filament::button :href="route('authentik.redirect')" tag="a" size="lg" class="w-full" icon="heroicon-o-shield-check">Aanmelden met Authentik</x-filament::button>
        <p class="olympra-login-description text-center text-sm">Je kunt ook aanmelden met je lokale {{ $settings['name'] }}-account.</p>
    @else
        <p class="olympra-login-description text-center text-sm">Meld je aan met je {{ $settings['name'] }}-account.</p>
    @endif
</div>
