@extends('layouts.app')

@section('title', __('Késésfigyelő – Adatminőség'))

@section('content')
<h1 style="margin-top:0">{{ __('Adatminőség') }}</h1>

<div class="kfg-region">
    <div class="kfg-region-body">
        <p style="margin:0">{!! __('Ez az oldal azt mutatja, hogy a gyűjtő <strong>tényleg folyamatosan fut</strong>: a megszakítás nélküli rögzítés ideje ezredmásodperc-pontossággal, óránként hány lekérdezés sikerült, mennyi jármű és járat látszott az adatban, és hol vannak lyukak.') !!}</p>
    </div>
</div>

<div class="kfg-region">
    <h2>{{ __('Megszakítás nélküli adatrögzítés') }}</h2>
    <div class="kfg-region-body">
        @if($uptime['run_start'])
            <div class="kfg-cards">
                <div class="kfg-card">
                    <div class="kfg-card-title">{{ __('Eltélt idő megszakítás nélkül') }}</div>
                    <div class="kfg-card-value" id="kfg-uptime" data-run-start="{{ \Carbon\Carbon::parse($uptime['run_start'], 'UTC')->toIso8601String() }}">{{ \App\Services\Kfg\UptimeService::label($uptime) }}</div>
                </div>
                <div class="kfg-card">
                    <div class="kfg-card-title">{{ __('A szakasz kezdete (budapesti idő)') }}</div>
                    <div class="kfg-card-value" style="font-size:18px">{{ $uptime['run_start_bp'] }}</div>
                </div>
                <div class="kfg-card">
                    <div class="kfg-card-title">{{ __('Másodperc + ezredmásodperc') }}</div>
                    <div class="kfg-card-value" style="font-size:18px">{{ $uptime['mp'] }} {{ __('mp') }} {{ $uptime['ezredmp'] }} {{ __('ezredmásodperc') }}</div>
                </div>
            </div>
        @else
            <p class="kfg-muted" style="margin:0">{{ __('Még nincs sikeres rögzítés – a gyűjtő elindítása után itt jelenik meg a folyamatossági bizonyíték.') }}</p>
        @endif
    </div>
    <p class="kfg-caption">{{ __('A mérő a TRIP_UPDATES és VEHICLE_POSITIONS feedek sikeres lekérdezései alapján számol - megszakításnak az minősül, ha 5 percnél hosszabb szünet áll be a percenkénti gyűjtésben; az eltelt idő ezredmásodperc-pontosan minden másodpercben frissül.') }}</p>
</div>

<div class="kfg-region">
    <h2>{{ __('Használt külső szolgáltatások működőképessége') }}</h2>
    <div class="kfg-region-body">
        <div class="kfg-cards">
            @foreach($apiCards as $card)
                <div class="kfg-card">
                    <div class="kfg-card-title">{{ $card['cim'] }}</div>
                    <div class="kfg-card-value" style="font-size:18px">{{ $card['ertek'] }}</div>
                    <div class="kfg-card-subtitle">{{ $card['felirat'] }}</div>
                </div>
            @endforeach
        </div>
    </div>
</div>

<x-table
    title="{{ __('Lekérdezések és sikeresség óránként') }}"
    :headers="[__('Óra'), __('Feed'), __('Lekérdezések'), __('Sikeres'), __('Hibás'), __('Perc lefedve'), __('Átlagos méret (B)')]"
    :rows="collect($fetchOra)->map(fn($r) => [$r->ora, $r->feed, $r->lekerdezesek, $r->sikeres, $r->hibas, $r->perc_lefedve, $r->atlag_meret])"
    :numeric-cols="[2, 3, 4, 5, 6]"
    export="data-quality"
/>

<x-table
    title="{{ __('Látott járművek és járatok óránként') }}"
    :headers="[__('Óra'), __('Típus'), __('Darab')]"
    :rows="collect($megfigyelesOra)->map(fn($r) => [$r->ora, $r->tipus, $r->darab])"
    :numeric-cols="[2]"
/>

<x-table
    title="{{ __('Gyanús órák (kevés sikeres lekérdezés)') }}"
    :headers="[__('Óra'), __('Feed'), __('Sikeres'), __('Perc lefedve')]"
    :rows="collect($lyukak)->map(fn($r) => [$r->ora, $r->feed, $r->sikeres, $r->perc_lefedve])"
    :numeric-cols="[2, 3]"
    caption="{{ __('Ez a lista csak a gyanús órákat gyűjti össze - üres, ha a gyűjtő hibátlanul ment végig.') }}"
/>
@endsection
