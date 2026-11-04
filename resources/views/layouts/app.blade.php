<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <meta name="theme-color" content="#0f766e">
    <title>@yield('title', __('Késésfigyelő'))</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&family=Space+Grotesk:wght@500;600;700&display=swap" rel="stylesheet">
    <link rel="icon" type="image/png" sizes="32x32" href="/icons/app-icon-32.png">
    <link rel="manifest" href="/manifest.json">
    @vite(['resources/css/app.css'])
    @stack('head')
</head>
<body @yield('body-attrs')>
<div class="kfg-mobile-bar">
    <button id="kfg-nav-toggle" type="button" aria-label="{{ __('Menü nyitása/zárása') }}">☰</button>
    <a class="kfg-nav-brand" href="{{ route('home') }}">
        <img src="/icons/app-icon-32.png" alt="" width="26" height="26">
        {{ __('Késésfigyelő') }}
    </a>
</div>
<div class="kfg-layout">
    <nav class="kfg-nav" id="kfg-nav" aria-label="{{ __('Főmenü') }}">
        <a class="kfg-nav-brand" href="{{ route('home') }}">
            <img src="/icons/app-icon-32.png" alt="" width="28" height="28">
            {{ __('Késésfigyelő') }}
        </a>
        <ul>
            @php $current = Route::currentRouteName(); @endphp
            <li><a class="kfg-nav-link {{ $current === 'home' ? 'active' : '' }}" href="{{ route('home') }}"><span class="icon">📊</span> {{ __('Áttekintő') }}</a></li>
            <li><a class="kfg-nav-link {{ $current === 'vonal' ? 'active' : '' }}" href="{{ route('vonal') }}"><span class="icon">🚌</span> {{ __('Vonal részletesen') }}</a></li>
            <li><a class="kfg-nav-link {{ $current === 'terkep' ? 'active' : '' }}" href="{{ route('terkep') }}"><span class="icon">🗺️</span> {{ __('Térkép') }}</a></li>
            <li><a class="kfg-nav-link {{ $current === 'osszehasonlitas' ? 'active' : '' }}" href="{{ route('osszehasonlitas') }}"><span class="icon">⚖️</span> {{ __('Összehasonlítás') }}</a></li>
            <li><a class="kfg-nav-link {{ $current === 'naptar' ? 'active' : '' }}" href="{{ route('naptar') }}"><span class="icon">📅</span> {{ __('Naptár') }}</a></li>
            <li><a class="kfg-nav-link {{ $current === 'elemzes' ? 'active' : '' }}" href="{{ route('elemzes') }}"><span class="icon">📈</span> {{ __('Elemzés') }}</a></li>
            <li><a class="kfg-nav-link {{ $current === 'adatminoseg' ? 'active' : '' }}" href="{{ route('adatminoseg') }}"><span class="icon">💓</span> {{ __('Adatminőség') }}</a></li>
            <li><a class="kfg-nav-link {{ $current === 'haromnap' ? 'active' : '' }}" href="{{ route('haromnap') }}"><span class="icon">🗓️</span> {{ __('3 nap egyben') }}</a></li>
            <li><a class="kfg-nav-link {{ $current === 'funkciok' ? 'active' : '' }}" href="{{ route('funkciok') }}"><span class="icon">📋</span> {{ __('Funkciók') }}</a></li>
        </ul>
        <div class="kfg-nav-footer">
            <button id="kfg-push-toggle" type="button" hidden><span class="icon">🔔</span> <span class="label">{{ __('Push-értesítés itt') }}</span></button>
            <a href="https://ntfy.sh/kesesfigyelo" target="_blank" rel="noopener"><span class="icon">🔔</span> Push (ntfy)</a>
            <button id="kfg-theme-toggle" type="button"><span class="icon">◐</span> <span class="label">{{ __('Sötét téma') }}</span></button>
            <div class="flex gap-2 py-1">
                <a href="{{ route('locale.switch', ['locale' => 'hu']) }}" class="{{ app()->getLocale() === 'hu' ? 'pointer-events-none font-bold text-brand' : '' }}"><span class="icon">🇭🇺</span> Magyar</a>
                <a href="{{ route('locale.switch', ['locale' => 'en']) }}" class="{{ app()->getLocale() === 'en' ? 'pointer-events-none font-bold text-brand' : '' }}"><span class="icon">🇬🇧</span> English</a>
            </div>
        </div>
    </nav>
    <div class="kfg-nav-backdrop" id="kfg-nav-backdrop"></div>

    <main class="kfg-main">
        @yield('content')
    </main>
</div>

{{-- AI-asszisztens (az APEX kfg-asszisztens portja) --}}
<button class="kfg-ai-fab" aria-label="{{ __('AI asszisztens') }}" title="{{ __('AI asszisztens - kérdezz a késésekről!') }}" type="button">🤖</button>
<div class="kfg-ai-dialog" id="kfg-ai-dialog" role="dialog" aria-label="{{ __('Késésfigyelő AI asszisztens') }}">
    <div class="kfg-ai-header">
        <span>{{ __('Késésfigyelő AI asszisztens') }}</span>
        <button id="kfg-ai-close" type="button" aria-label="{{ __('Bezárás') }}">✕</button>
    </div>
    <div class="kfg-ai-messages" id="kfg-ai-messages"></div>
    <button class="kfg-ai-quick" type="button">{{ __('Melyik vonal a legpontosabb ma?') }}</button>
    <form class="kfg-ai-form" id="kfg-ai-form">
        <input id="kfg-ai-input" type="text" placeholder="{{ __('Kérdezz a késésekről…') }}" autocomplete="off" maxlength="1000">
        <button type="submit">{{ __('Küldés') }}</button>
    </form>
</div>

{{-- Forditasok a kliensoldali JS-hez (kfg-app.js / kfg-push.js): egy helyen,
     a kulcsok az en.json-ban; a JS magyar fallbackkel is mukodik. --}}
<script>
window.KFG_I18N = {
    locale: {{ \Illuminate\Support\Js::from(app()->getLocale()) }},
    aiGreeting: {{ \Illuminate\Support\Js::from(__('Szia! A budapesti közlekedés késéseiről kérdezhetsz – pl. „melyik vonal a legpontosabb ma?" vagy „mikor volt a legnagyobb késés?". A válaszok a gyűjtött valós idejű adatokon alapulnak.')) }},
    aiNoReply: {{ \Illuminate\Support\Js::from(__('Nem érkezett válasz.')) }},
    aiNetworkError: {{ \Illuminate\Support\Js::from(__('Hálózati hiba. Próbáld újra!')) }},
    pushOn: {{ \Illuminate\Support\Js::from(__('Push bekapcsolva ✓')) }},
    pushOff: {{ \Illuminate\Support\Js::from(__('Push-értesítés itt')) }},
    pushFail: {{ \Illuminate\Support\Js::from(__('A push-feliratkozás nem sikerült')) }},
    uptime: {
        days: {{ \Illuminate\Support\Js::from(__('nap')) }},
        hours: {{ \Illuminate\Support\Js::from(__('óra')) }},
        minutes: {{ \Illuminate\Support\Js::from(__('perc')) }},
        seconds: {{ \Illuminate\Support\Js::from(__('mp')) }},
        millis: {{ \Illuminate\Support\Js::from(__('ezredmp')) }}
    }
};
</script>
<script src="https://cdn.jsdelivr.net/npm/chart.js@4/dist/chart.umd.min.js"></script>
{{-- verzio a filemod ideje alapjan: a bongeszo cache ne tartson regi JS-t --}}
<script src="/js/kfg-theme.js?v={{ filemtime(public_path('js/kfg-theme.js')) }}"></script>
<script src="/js/kfg-app.js?v={{ filemtime(public_path('js/kfg-app.js')) }}"></script>
<script src="/js/kfg-push.js?v={{ filemtime(public_path('js/kfg-push.js')) }}"></script>
@stack('scripts')
</body>
</html>
