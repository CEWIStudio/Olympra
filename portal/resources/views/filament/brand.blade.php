<div style="display:flex;align-items:center;gap:10px;font-size:22px;font-weight:750;letter-spacing:-.5px">
    @if(\App\Services\Branding::publicSettings()['logoUrl'])
        <img src="{{ \App\Services\Branding::publicSettings()['logoUrl'] }}" alt="Bedrijfslogo" style="max-width:160px;max-height:48px;object-fit:contain">
    @else
    <svg width="34" height="34" viewBox="0 0 40 40" fill="none" aria-hidden="true"><rect width="40" height="40" rx="12" fill="#0d9488"/><path d="M8 28L20 10L32 28H8Z" stroke="#ccfbf1" stroke-width="2.4" stroke-linejoin="round"/><path d="M15 28L22 17L29 28" stroke="#5eead4" stroke-width="2.4" stroke-linejoin="round"/></svg>
    @endif
    <span>{{ \App\Models\Setting::current()['name'] }}</span>
</div>
