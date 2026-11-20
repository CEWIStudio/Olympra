@php($branding = \App\Services\Branding::publicSettings())
<style id="olympra-branding-vars">
:root{--brand-primary:{{ $branding['primaryColor'] }};--brand-accent:{{ $branding['accentColor'] }};--brand-primary-text:{{ $branding['primaryText'] }};--brand-background:url("{{ $branding['backgroundUrl'] }}")}
</style>
