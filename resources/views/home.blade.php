@extends('layouts.app')

@section('title', __('Késésfigyelő – Áttekintő'))
@section('body-attrs') data-autorefresh @endsection

@section('content')
<div class="kfg-hero">
    <h1>{{ __('Késésfigyelő') }}</h1>
    <p>{{ __('A rendszer percenként gyűjti a budapesti közösségi közlekedés valós idejű adatait (BKK GTFS-RT), és azt mutatja meg, hogy melyik vonalon, mikor romlik el a menetrend – és mennyi plusz várakozást jelent ez az utasnak. Adatforrás: BKK Zrt., CC BY 4.0.') }}</p>
</div>

<div class="kfg-region">
    <h2>{{ __('Mai számok') }}</h2>
    <div class="kfg-region-body">
        <div class="kfg-cards">
            @foreach($kpis as $kpi)
                <div class="kfg-card">
                    <div class="kfg-card-title">{{ $kpi['cim'] }}</div>
                    <div class="kfg-card-value"
                         @if(isset($kpi['uptime']) && $kpi['uptime']['run_start'])
                            id="kfg-uptime" data-run-start="{{ \Carbon\Carbon::parse($kpi['uptime']['run_start'], 'UTC')->toIso8601String() }}"
                         @endif
                    >{{ $kpi['ertek'] }}</div>
                    <div class="kfg-card-subtitle">{{ $kpi['felirat'] }}</div>
                </div>
            @endforeach
        </div>
    </div>
</div>

<x-table
    title="{{ __('Szokatlanul rossz teljesítmény (utolsó órák)') }}"
    :headers="[__('Vonal'), __('Óra'), __('Órai >5 perc (%)'), __('Napi átlag (%)')]"
    :rows="collect($alerts)->map(fn($a) => [$a->vonal, $a->ora, $a->orai_pct, $a->napi_atlag_pct])"
    :numeric-cols="[1, 2, 3]"
    export="riasztasok"
    caption="{{ __('A rendszer óránként összeveti minden vonal pontosságát a saját napi átlagával - ha egy órában szokatlanul sokat késnek a járatok (+20 pontnál nagyobb eltérés), itt jelenik meg a jelzés. Üres lista = minden vonal a megszokottan megy. Push-értesítés a fejléc harang ikonjával kapcsolható.') }}"
/>

<div class="kfg-region">
    <h2>{{ __('Reggeli összefoglaló') }}</h2>
    <div class="kfg-region-body">
        @if($digest)
            <strong>{{ __('Tegnap összefoglalva') }}</strong>
            <p style="margin:8px 0 0">{{ __('Tegnap (:nap): átlagos medián késés :atlag perc. Legpontosabb: :legjobb (:legjobbPerc perc), legrosszabb: :legrosszabb (:legrosszabbPerc perc). Hiányzó járatok: :hianyzo, riasztások: :riasztas.', [
                'nap' => $digest->nap,
                'atlag' => $digest->atlag_median_perc ?? '–',
                'legjobb' => $digest->legjobb_vonal ?? '–',
                'legjobbPerc' => $digest->legjobb_perc ?? '–',
                'legrosszabb' => $digest->legrosszabb_vonal ?? '–',
                'legrosszabbPerc' => $digest->legrosszabb_perc ?? '–',
                'hianyzo' => $digest->hianyzo_jaratok ?? '–',
                'riasztas' => $digest->riasztasok ?? '–',
            ]) }}</p>
        @else
            <p class="kfg-muted" style="margin:0">{{ __('Még nincs napi összefoglaló – az első a gyűjtés első teljes napja után, reggel 06:45-kor készül.') }}</p>
        @endif
    </div>
    <p class="kfg-caption">{{ __('A rendszer minden reggel automatikusan elkészíti és kiküldi (push-ban is) az előző nap elemzését - a napi sorok a kfg_daily_digest táblában visszakereshetők.') }}</p>
</div>

<div class="kfg-region">
    <h2>{{ __('Mai hálózati pontszám (átlag a választott vonalakon)') }}</h2>
    <div class="kfg-region-body" style="text-align:center">
        @if($networkScore !== null)
            @php
                $cls = $networkScore >= 90 ? 'kfg-jol' : ($networkScore >= 70 ? 'kfg-kozepes' : 'kfg-rossz');
            @endphp
            <div class="kfg-badge {{ $cls }}" style="font-size:34px; padding:14px 30px;">{{ $networkScore }} / 100</div>
        @else
            <p class="kfg-muted">{{ __('Még nincs mai pontszám – az órás aggregáció után jelenik meg.') }}</p>
        @endif
    </div>
    <p class="kfg-caption">{{ __('Ez a mérő a mai nap átlagos megbízhatósági pontszáma a választott vonalakon - 100 = minden járat pontosan ment, minél lejjebb áll a mutató, annál többet kellett az utasoknak várakozniuk.') }}</p>
</div>

<x-chart
    id="trend-chart" type="line"
    title="{{ __('Hálózati pontszám alakulása (naponként)') }}"
    :labels="collect($trend)->pluck('nap')"
    :datasets="[['label' => __('Pontszám'), 'data' => collect($trend)->pluck('pontszam')]]"
    :y-min="0" :y-max="100"
    caption="{{ __('Ez a görbe a hálózat átlagos napi pontszámát mutatja napok szerint - így látható, hogy a közlekedés általános pontossága javul-e vagy romlik az idő előrehaladtával.') }}"
/>

<x-chart
    id="pontszam-chart" type="bar"
    title="{{ __('Megbízhatósági pontszám vonalanként (ma)') }}"
    :labels="collect($routeScores)->pluck('vonal')"
    :datasets="[['label' => __('Pontszám'), 'data' => collect($routeScores)->pluck('pontszam')]]"
    :y-min="0" :y-max="100"
/>

<x-table
    title="{{ __('Vonalankénti összesítés (ma)') }}"
    :headers="[__('Vonal'), __('Megfigyelések (db)'), __('Járat-megfigyelések'), __('Átlagos medián késés (perc)'), __('Átlagos P90 késés (perc)'), __('>5 perc késés (%)')]"
    :rows="collect($routes)->map(fn($r) => [$r->vonal, $r->megfigyelesek, $r->jarat_megfigyelesek, $r->atlag_median_perc, $r->atlag_p90_perc, $r->pct_gt5])"
    :numeric-cols="[1, 2, 3, 4, 5]"
    export="vonalak"
    caption="{{ __('A táblázat ugyanazokat a vonalakat sorolja ki számszerűen - minden szám mögött ennyi megfigyelés áll, így látható, mennyire megbízható az adat.') }}"
/>
@endsection
