@extends('layouts.app')

@section('title', __('Késésfigyelő – Hol késnek a járatok?'))

@push('head')
<link rel="stylesheet" href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css">
@endpush

@section('content')
<div class="kfg-region">
    <h2>{{ __('Hol késnek a járatok? – térkép') }}</h2>
    <div class="kfg-region-body">
        <p class="kfg-caption-header">{!! __('A térkép két dolgot mutat egyszerre: a <strong>járművek élő helyzetét</strong> az elmúlt 3 percben (pontok) és azt, hogy <strong>melyik megállóban mennyit késnek</strong> ma a járatok (a pirosabb nagyobb késést jelent). Így látható, hogy hol keletkezik a késés.') !!}</p>
        <div id="kfg-map" aria-label="{{ __('Térkép: megállók átlagos késése és élő járművek') }}" aria-describedby="kfg-map-alt-note"></div>
        <p class="kfg-small kfg-muted" style="margin:10px 0 0">
            <span aria-hidden="true">🟢</span> {{ __('legfeljebb 2 perc') }} ·
            <span aria-hidden="true">🟡</span> {{ __('2–5 perc') }} ·
            <span aria-hidden="true">🔴</span> {{ __('több mint 5 perc átlagos késés') }} ·
            <span aria-hidden="true">🚌</span> {{ __('élő jármű (elmúlt 3 perc)') }}
        </p>
        <p id="kfg-map-alt-note" class="kfg-small kfg-muted" style="margin:6px 0 0">{{ __('A térkép adatai szövegesen, táblázatban is elérhetők alább.') }}</p>
    </div>
</div>

{{-- 1.1.1, 1.4.1, 2.1.1: a terkep szoveges, billentyuzettel bejarhato megfeleloje --}}
<x-table
    title="{{ __('Megállók átlagos késése ma, szövegesen') }}"
    :headers="[__('Megálló'), __('Átlagos késés (perc)'), __('Állapot')]"
    :rows="collect($stops)->sortByDesc('keses_perc')->values()->map(fn ($s) => [
        $s['name'],
        $s['keses_perc'],
        $s['keses_perc'] <= 2 ? __('pontos (≤2 perc)') : ($s['keses_perc'] <= 5 ? __('kisebb késés (2–5 perc)') : __('jelentős késés (>5 perc)')),
    ])->all()"
    :numeric-cols="[1]"
/>

<x-table
    title="{{ __('Élő járművek vonalanként (elmúlt 3 perc)') }}"
    :headers="[__('Vonal'), __('Járművek száma')]"
    :rows="collect($vehicles)->groupBy(fn ($v) => strtok(trim($v['tooltip'] ?? '') ?: '?', ' '))->map(fn ($g, $line) => [$line, $g->count()])->sortByDesc(1)->values()->all()"
    :numeric-cols="[1]"
/>
@endsection

@push('scripts')
<script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js"></script>
<script>
(function () {
    var map = L.map('kfg-map').setView([47.49, 19.05], 12);

    function tileUrl() {
        // Sotet: Esri Dark Gray Canvas - kulcs nelkul; a CARTO dark_all
        // 2026-tol API-kulcost kovetel (vizjel a csempeken), az Esri nem.
        return document.documentElement.getAttribute('data-theme') === 'dark'
            ? 'https://server.arcgisonline.com/ArcGIS/rest/services/Canvas/World_Dark_Gray_Base/MapServer/tile/{z}/{y}/{x}'
            : 'https://tile.openstreetmap.org/{z}/{x}/{y}.png';
    }
    var tiles = L.tileLayer(tileUrl(), { attribution: {{ \Illuminate\Support\Js::from(__('© OpenStreetMap contributors · sötét alaptérkép: Esri')) }}, maxZoom: 19 }).addTo(map);

    // sotet/vilagos tema kovetese (a kfg-theme.js kapcsolojara)
    var origToggle = window.kfgToggleTheme;
    window.kfgToggleTheme = function () {
        origToggle();
        tiles.setUrl(tileUrl());
    };

    // Megallok mai atlagos kesessel (szinkodolt kor)
    var stops = @json($stops);
    stops.forEach(function (s) {
        var color = s.keses_perc <= 2 ? '#16a34a' : (s.keses_perc <= 5 ? '#d97706' : '#dc2626');
        L.circleMarker([s.lat, s.lon], {
            radius: 6, color: color, fillColor: color, fillOpacity: 0.55, weight: 1.5
        }).addTo(map).bindTooltip(s.tooltip);
    });

    // Elo jarmuvek (elmult 3 perc) - ikonok: villamos/metro sinit jelol, egyeb buszt
    function jarmuIcon(glyph) {
        return L.divIcon({
            className: 'kfg-vehicle-marker',
            html: '<span class="kfg-vehicle-glyph">' + glyph + '</span>',
            iconSize: [24, 24], // 2.5.8: legalabb 24x24 px-es celterulet
            iconAnchor: [12, 12],
        });
    }
    var busIcon = jarmuIcon('&#128652;');   // busz
    var railIcon = jarmuIcon('&#128651;');  // villamos/metro (sines jarmu)
    var vehicles = @json($vehicles);
    vehicles.forEach(function (v) {
        var icon = (v.route_type === 0 || v.route_type === 1) ? railIcon : busIcon;
        // keyboard:false: a jarmuvek a lenti tablazatban is elerhetok, igy a sok
        // ezer jelolo nem kerul a tab-sorrendbe (2.4.3; 2.5.8 egyenerteku vezerlo)
        L.marker([v.lat, v.lon], { icon: icon, keyboard: false }).addTo(map).bindTooltip(v.tooltip || {{ \Illuminate\Support\Js::from(__('jármű')) }});
    });
})();
</script>
@endpush
