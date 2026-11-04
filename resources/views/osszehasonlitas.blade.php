@extends('layouts.app')

@section('title', __('Késésfigyelő – Vonalak összehasonlítása'))

@section('content')
<h1 style="margin-top:0">{{ __('Vonalak összehasonlítása') }}</h1>

<form class="kfg-filter" method="get" action="{{ route('osszehasonlitas') }}">
    <label for="a">{{ __('A vonal') }}</label>
    <select id="a" name="a" onchange="this.form.submit()">
        @foreach($lov as $short => $rid)
            <option value="{{ $rid }}" {{ $rid === $routeA ? 'selected' : '' }}>{{ $short }}</option>
        @endforeach
    </select>
    <label for="b">{{ __('B vonal') }}</label>
    <select id="b" name="b" onchange="this.form.submit()">
        @foreach($lov as $short => $rid)
            <option value="{{ $rid }}" {{ $rid === $routeB ? 'selected' : '' }}>{{ $short }}</option>
        @endforeach
    </select>
    <noscript><button type="submit">{{ __('Összehasonlítás') }}</button></noscript>
</form>

<x-chart
    id="ora-chart" type="line" legend
    title="{{ __('Indulási késés óránként ma (perc, medián - A vs B)') }}"
    :labels="$chartLabels"
    :datasets="[
        ['label' => $nameA, 'data' => $chartA],
        ['label' => $nameB, 'data' => $chartB],
    ]"
    :y-min="0"
/>

<x-table
    title="{{ __('Mai napi mutatók A vs B') }}"
    :headers="[__('Mutató'), $nameA, $nameB]"
    :rows="$metrics"
    :numeric-cols="[1, 2]"
    caption="{{ __('A táblázat a mai nap összesített mutatóit veti össze a két választott vonalon - üres cella = ahhoz a vonalhoz ma még nincs elég adat (pl. nem közlekedik).') }}"
/>

<x-table
    title="{{ __('Mai követési szabálytalanság (többletvárakozás + max CV)') }}"
    :headers="[__('Vonal'), __('Többletvárakozás (perc/utas)'), __('Max CV (torlódás)'), __('Események (db)')]"
    :rows="collect($headway)->map(fn($h) => [$h->vonal, $h->tobbletvarakozas_perc, $h->max_cv, $h->esemenyek])"
    :numeric-cols="[1, 2, 3]"
    caption="{{ __('A CV minél magasabb, annál jobban összetorlódnak a járművek (a „plusz várakozás" az utasra eső többletperc). A sűrű vonalakon (pl. 4-6) ez a szám sokkal fontosabb, mint a menetrendi késés.') }}"
/>
@endsection
