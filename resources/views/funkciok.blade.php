@extends('layouts.app')

@section('title', __('Késésfigyelő – Funkciók és készültség'))

@section('content')
<h1 style="margin-top:0">{{ __('Funkciók és készültség') }}</h1>

<div class="kfg-region">
    <div class="kfg-region-body">
        <p style="margin:0">{{ __('Ez az oldal összegzi, mit tud a rendszer: az alapfunkciókat és az extrákat a készültségi fokukkal. A lista a repó README-jével és a FEJLESZTÉSI-IRÁNYOK.md fájllal együtt értendő – ami „tervben" áll, ott az ntfy-s vagy más megoldás már most is működik.') }}</p>
    </div>
</div>

<x-table
    title="{{ __('Alapfunkciók') }}"
    :headers="[__('Funkció'), __('Státusz'), __('Megjegyzés')]"
    :rows="[
        [__('GTFS-RT gyűjtő (TripUpdates, VehiclePositions, Alerts)'), __('✓ kész'), __('percenként, öngyógyító watchdog-gal')],
        [__('GTFS zip napi frissítés'), __('✓ kész'), __('statikus menetrend, 03:40-kor')],
        [__('Adatminőség-nézet'), __('✓ kész'), __('óránkénti sikeresség, lyukak, folyamatosság-bizonyíték')],
        [__('Megbízhatósági mutatók'), __('✓ kész'), __('medián + P90 + >5 perc arány + pontszám')],
        [__('Elemzések'), __('✓ kész'), __('Top3/Bottom3, órai alakulás, megállóhalmozódás, headway-CV, hiányzó járatok')],
        [__('Saját kérdés (FUTÁR-becslés pontossága)'), __('✓ kész'), __('becsült vs. tényleges indulás párosítva')],
        [__('Laikusbarát felület'), __('✓ kész'), __('minden grafikonhoz egy mondat, mit mutat')],
        [__('3 nap megszakítás nélküli futás'), __('✓ kész'), __('az Adatminőség oldalon ezredmp-pontosan bizonyítva')],
        [__('Újrafuttathatóság'), __('✓ kész'), __('nyers/feldolgozott szétválasztás, tesztek a kulcslogikára')],
    ]"
    caption="{{ __('Az alapfunkciók mindegyike elkészült és élő adatokkal működik - az állítások mögött a repóban (README, MODSZERTAN) és az Adatminőség oldalon megnézhető a bizonyíték.') }}"
/>

<x-table
    title="{{ __('Extrák és bővítések készültséggel') }}"
    :headers="[__('Extra'), __('Készültség'), __('Megjegyzés')]"
    :rows="[
        [__('Élő térkép (járművek + megállókésés)'), __('✓ kész (100%)'), __('Leaflet, elmúlt 3 perc')],
        [__('AI-asszisztens'), __('✓ kész (100%)'), __('Groq (openai/gpt-oss-120b), 4 adateszközzel')],
        [__('Vonal-összehasonlító oldal'), __('✓ kész (100%)'), __('A vs B: grafikon + mutatók + headway')],
        [__('Napi automatikus összefoglaló'), __('✓ kész (100%)'), __('reggeli digest + push')],
        [__('Világos/sötét téma'), __('✓ kész (100%)'), __('localStorage-alapú, felvillanás nélkül')],
        [__('Riasztások push-sal'), __('✓ kész (100%)'), __('ntfy.sh, +20 pontos eltérésnél')],
        [__('Folyamatossági bizonyíték'), __('✓ kész (100%)'), __('ezredmásodperc-pontos számláló')],
        [__('Külső API-k egészségügyi kijelzője'), __('✓ kész (100%)'), __('Groq, ntfy, open-meteo, 15 percenként')],
        [__('Időjárás/zavar-korreláció'), __('✓ kész (100%)'), __('open-meteo + BKK Alerts összevetés')],
        [__('Zavarok ok-elemzése'), __('✓ kész (100%)'), __('zavaros óra vs. az óra átlaga, visszamérve')],
        [__('Headway-előrejelzés'), __('✓ kész (100%)'), __('CV-trend-extrapoláció a következő 2×15 percre')],
        [__('Megállószintű előrejelzés'), __('✓ kész (100%)'), __('várható késés + intervallum a FUTÁR-hibából')],
        [__('Pontszám-előrejelzés'), __('✓ kész (100%)'), __('következő óra, előzmény-napok láthatóan')],
        [__('PWA (telepíthető)'), __('✓ kész (100%)'), __('manifest + ikonok')],
        [__('Naptár-nézet'), __('✓ kész (100%)'), __('vonal × nap mátrix, hálózati átlaggal + hétvége-jelöléssel')],
        [__('CSV-export'), __('✓ kész (100%)'), __('minden táblázathoz')],
        [__('Natív Web Push (VAPID)'), __('✓ kész (100%)'), __('saját service worker, kfg:push-keys; az ntfy megmaradt másodlagos csatornának')],
        [__('E-mail-értesítés'), __('✓ kész (100%)'), __('a napi digestből, DIGEST_MAIL_TO beállítással')],
        [__('Queue-feldolgozás'), __('✓ kész (100%)'), __('kfg:parse --queue + queue:worker (skálázás 50+ vonalhoz)')],
    ]"
    caption="{{ __('A FEJLESZTÉSI-IRÁNYOK.md lista teljesítve: minden tervben szereplő elem elkészült; az ntfy-s csatorna továbbra is működik tartaléknak.') }}"
/>
@endsection
