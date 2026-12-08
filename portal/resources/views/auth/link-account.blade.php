<!doctype html>
<html lang="nl">
<head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Account koppelen · {{ \App\Models\Setting::current()['name'] }}</title>
<link rel="icon" href="{{ \App\Services\Branding::publicSettings()['faviconUrl'] }}">
@include('filament.branding')
<style>body{margin:0;min-height:100vh;display:grid;place-items:center;background:linear-gradient(#07111bc9,#07111bc9),var(--brand-background) center/cover;color:#edf3f7;font:15px system-ui}main{width:min(430px,calc(100% - 64px));padding:30px;border:1px solid #375360;background:#0c1925f5;border-radius:18px}h1{font-size:25px}p{color:#b1c1ce;line-height:1.6}label{display:block;margin:20px 0 8px}input{box-sizing:border-box;width:100%;padding:12px;background:#091620;color:white;border:1px solid #375360;border-radius:7px;font:inherit}button{margin-top:20px;background:var(--brand-primary);color:var(--brand-primary-text);border:0;border-radius:7px;padding:12px 18px;font:inherit;cursor:pointer}a{color:var(--brand-accent)}.error{color:#ffb4b4}</style></head>
<body><main>@include('filament.brand')<h1>Bestaand account koppelen</h1><p>Er bestaat al een Olympra-account voor <strong>{{ $email }}</strong>. Bevestig één keer met het <strong>lokale Olympra-wachtwoord</strong>. Je rechten en applicaties blijven behouden.</p>
<form method="post" action="{{ route('authentik.link.confirm') }}">
    @csrf
    <label for="password">Lokaal Olympra-wachtwoord</label>
    <input id="password" name="password" type="password" autocomplete="current-password" required autofocus>
    @error('password')<p class="error" role="alert">{{ $message }}</p>@enderror
    @if($mfaEnabled)
        <label for="code">Code uit je authenticator-app</label>
        <input id="code" name="code" inputmode="numeric" autocomplete="one-time-code" pattern="[0-9]{6}" maxlength="6" required>
        @error('code')<p class="error" role="alert">{{ $message }}</p>@enderror
    @endif
    <button type="submit">Account koppelen en aanmelden</button>
</form><p><a href="/login">Annuleren en lokaal aanmelden</a></p></main></body></html>
