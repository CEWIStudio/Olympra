@php($branding = \App\Services\Branding::publicSettings())
<style id="olympra-branding-vars">
:root{--brand-primary:{{ $branding['primaryColor'] }};--brand-accent:{{ $branding['accentColor'] }};--brand-primary-text:{{ $branding['primaryText'] }};--brand-background:url("{{ $branding['backgroundUrl'] }}")}
</style>
<link rel="stylesheet" href="/css/brand.css?v={{ filemtime(public_path('css/brand.css')) }}">
