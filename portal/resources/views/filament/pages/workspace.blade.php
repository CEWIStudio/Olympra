<div id="olympra-workspace" wire:ignore>
    <link rel="stylesheet" href="{{ asset('css/olympra.css') }}?v={{ hash_file('sha256', public_path('css/olympra.css')) }}">
    <a class="skip-link" href="#app">Naar de inhoud</a>
    <button id="sidebar-shade" aria-label="Menu sluiten" type="button" hidden></button>
    <aside class="hub-sidebar" id="hub-sidebar" aria-label="Hoofdnavigatie">
        <a class="hub-brand" href="#dashboard" aria-label="Olympra overzicht">
            <svg id="default-brand-symbol" width="40" height="40" viewBox="0 0 40 40" fill="none" aria-hidden="true"><rect width="40" height="40" rx="12" fill="#143c42"/><path d="M8 28L20 10L32 28H8Z" stroke="#91ead8" stroke-width="2" stroke-linejoin="round"/><path d="M15 28L22 17L29 28" stroke="#5eead4" stroke-width="2" stroke-linejoin="round"/></svg>
            <span><span class="brand">Olympra</span><small>INFRASTRUCTURE HUB</small></span>
        </a>
        <nav id="nav" aria-label="Werkruimte"></nav>

        <p class="sidebar-slogan">One place to oversee it all.</p>
    </aside>
    <div class="hub-main">
        <header class="hub-topbar">
            <button id="menu-toggle" type="button" aria-label="Menu openen" aria-controls="hub-sidebar" aria-expanded="false">☰</button>
            <div class="breadcrumb"><span id="breadcrumb-group">Werkruimte</span><span aria-hidden="true">/</span><strong id="breadcrumb-page">Overzicht</strong></div>
            <form id="server-search" role="search"><label class="sr-only" for="global-search">Servers zoeken</label><input id="global-search" type="search" placeholder="Zoek een server…"><kbd>Enter ↵</kbd></form>
            <div class="topbar-actions" id="topbar-actions"></div>
        </header>
        <main id="app" tabindex="-1"><div class="loading-state"><span class="loading-ring"></span><p>Jouw werkruimte wordt geladen…</p></div></main>
        <footer class="hub-footer"><span id="hub-footer-name">Olympra · Infrastructure workspace</span><span>One place to oversee it all.</span></footer>
    </div>
        <aside id="notice" role="status" aria-live="polite"></aside>
    <script type="module" src="{{ asset('js/olympra.js') }}?v={{ hash_file('sha256', public_path('js/olympra.js')) }}"></script>
</div>
