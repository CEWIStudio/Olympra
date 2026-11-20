<div class="mb-6 space-y-4">
    @if (\App\Models\Setting::current()['authMode'] === 'authentik')
        <x-filament::button :href="route('authentik.redirect')" tag="a" size="lg" class="w-full" icon="heroicon-o-shield-check">Aanmelden met Authentik</x-filament::button>
        <p class="text-center text-xs text-gray-500">Je kunt ook met je lokale Olympra-account aanmelden.</p>
    @else
        <p class="text-center text-sm text-gray-500">Meld je aan met je Olympra-account. De lokale noodbeheerder blijft beschikbaar.</p>
    @endif
</div>
