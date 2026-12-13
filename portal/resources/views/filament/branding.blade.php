@php($branding = \App\Services\Branding::publicSettings())
<style id="olympra-branding-vars">
:root{--brand-primary:{{ $branding['primaryColor'] }};--brand-accent:{{ $branding['accentColor'] }};--brand-primary-text:{{ $branding['primaryText'] }};--brand-background:url("{{ $branding['backgroundUrl'] }}")}
</style>
@if (request()->routeIs('filament.olympra.auth.login') && ! $branding['customBackground'])
    <script defer src="/js/orbits.js?v={{ filemtime(public_path('js/orbits.js')) }}"></script>
@endif
<link rel="stylesheet" href="/css/brand.css?v={{ filemtime(public_path('css/brand.css')) }}">
