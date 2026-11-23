<!doctype html>
<html lang="nl">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="referrer" content="no-referrer">
    <title>Wachtwoord herstellen · {{ \App\Models\Setting::current()['name'] }}</title>
    <link rel="icon" href="{{ \App\Services\Branding::publicSettings()['faviconUrl'] }}">
    @include('filament.branding')
    <style>
        body{margin:0;min-height:100svh;display:grid;place-items:center;background:linear-gradient(#07111bc9,#07111bc9),var(--brand-background) center/cover;color:#edf3f7;font:15px system-ui}
        main{width:min(430px,calc(100% - 80px));padding:28px;background:#0c1925f5;border:1px solid #375360;border-radius:18px}
        h1{font-size:25px}p{line-height:1.55;color:#c1d3df}label{display:block;margin:16px 0 6px}
        input{box-sizing:border-box;width:100%;padding:10px;background:#091620;color:white;border:1px solid #547084;border-radius:7px;font:inherit}
        button{margin-top:18px;background:var(--brand-primary);color:var(--brand-primary-text);border:0;border-radius:7px;padding:10px 16px;font:inherit;cursor:pointer}
        a{color:var(--brand-accent)}.error{color:#ffb4b4}
    </style>
</head>
<body>
<main>
    @include('filament.brand')
    <h1>{{ $token ? 'Nieuw wachtwoord instellen' : 'Lokaal wachtwoord vergeten?' }}</h1>
    @if (session('status'))
        <p role="status">{{ session('status') }}</p>
    @elseif (! $token)
        <p>Vul het e-mailadres van je lokale account in. Gebruik je Authentik? Herstel je wachtwoord dan bij Authentik.</p>
    @endif
    <form method="post" action="{{ $token ? route('local-password.reset', ['token' => $token], absolute: false) : route('local-password.request', absolute: false) }}">
        @csrf
        <label for="email">E-mailadres</label>
        <input id="email" name="email" type="email" autocomplete="username" value="{{ old('email') }}" required>
        @error('email')<p class="error" role="alert">{{ $message }}</p>@enderror
        @if ($token)
            <label for="password">Nieuw wachtwoord (minimaal 16 tekens)</label>
            <input id="password" name="password" type="password" autocomplete="new-password" minlength="16" required>
            @error('password')<p class="error" role="alert">{{ $message }}</p>@enderror
            <label for="password_confirmation">Herhaal het nieuwe wachtwoord</label>
            <input id="password_confirmation" name="password_confirmation" type="password" autocomplete="new-password" minlength="16" required>
        @endif
        <button type="submit">{{ $token ? 'Wachtwoord opslaan' : 'Resetlink aanvragen' }}</button>
    </form>
    <p><a href="/login">Terug naar aanmelden</a></p>
</main>
</body>
</html>
