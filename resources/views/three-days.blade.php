@extends('layouts.app')

@section('title', __('Késésfigyelő – A teljes gyűjtési időszak'))

@section('content')
<h1 style="margin-top:0">{{ __('A teljes gyűjtési időszak egyben') }}</h1>

<div class="kfg-region">
    <div class="kfg-region-body">
        <p style="margin:0">{!! __('Ez az oldal <strong>a teljes, megszakítás nélküli gyűjtési időszakot</strong> (minden nap, amióta a rendszer fut) fogja össze. Ugyanazok a mutatók, mint a napi oldalakon – vonalankénti rangsor, hiányzó járatok, napszaki alakulás, követési szabálytalanság és a FUTÁR-becslés pontossága – de az összes nap együtt, a megfigyelésszámokkal együtt.') !!}</p>
    </div>
</div>

<x-table
    title="{{ __('Vonalankénti rangsor – a teljes időszak') }}"
    :headers="[__('Vonal'), __('Napok (db)'), __('Medián késés (perc)'), __('P90 késés (perc)'), __('>5 perc (%)'), __('Pontszám'), __('Megfigyelés (db)')]"
    :rows="collect($rangsor)->map(fn($r) => [$r->vonal, $r->napok, $r->median_perc, $r->p90_perc, $r->pct_gt5, $r->pontszam, $r->megfigyeles])"
    :numeric-cols="[1, 2, 3, 4, 5, 6]"
    export="ranking-all-time"
    caption="{{ __('A teljes időszak átlaga vonalanként - a „napok" oszlop mutatja, hány napon át, a megfigyelésszám pedig azt, hogy ez nem pár mérésből áll. Ez a fő rangsor: a legpontosabb és a legkevésbé megbízható vonal a teljes időszak együttesén.') }}"
/>

<x-table
    title="{{ __('Hiányzó járatok napok szerint') }}"
    :headers="[__('Nap'), __('Vonal'), __('Tervezett'), __('Látott'), __('Hiányzó')]"
    :rows="collect($hianyzo)->map(fn($r) => [$r->nap, $r->vonal, $r->tervezett, $r->lathato, $r->hianyzo])"
    :numeric-cols="[2, 3, 4]"
    caption="{{ __('Nap × vonal mátrix a tervezett, látott és hiányzó járatokról - a teljes időszak. A hiányzó járat = a menetrend szerint közlekednie kellett volna, de egyáltalán nem jelent meg az adatban.') }}"
/>

<x-chart
    id="orai-chart" type="line"
    title="{{ __('Pontosság a nap folyamán – átlag a teljes időszakon') }}"
    :labels="collect($orai)->pluck('ora')"
    :datasets="[['label' => __('Medián késés (perc)'), 'data' => collect($orai)->pluck('keses')]]"
    :y-min="0"
    caption="{{ __('Az óránkénti medián késés átlaga az összes nap és vonal felett - így válaszolja meg az oldal a „hogyan változik a pontosság a nap folyamán" kérdést a teljes időszakra. (A napi bontást a vonal-oldal „ma vs tegnap" diagramja mutatja.)') }}"
/>

<x-table
    title="{{ __('Követési szabálytalanság – a teljes időszak') }}"
    :headers="[__('Vonal'), __('Napok (db)'), __('Többletvárakozás (perc/utas)'), __('Max CV (torlódás)'), __('Események (db)')]"
    :rows="collect($headway)->map(fn($r) => [$r->vonal, $r->napok, $r->tobblet_perc, $r->max_cv, $r->esemenyek])"
    :numeric-cols="[1, 2, 3, 4]"
    caption="{{ __('A sűrű vonalakon a követési szabálytalanság (CV, többletvárakozás) a fontosabb mérőszám - a teljes időszak alapján, a mérési események számával együtt.') }}"
/>

<x-table
    title="{{ __('FUTÁR-becslés pontossága – a teljes időszak (saját kérdés)') }}"
    :headers="[__('Vonal'), __('Napok (db)'), __('Medián hiba (mp)'), __('1 percen belül (%)'), __('Megfigyelés (db)')]"
    :rows="collect($forecast)->map(fn($r) => [$r->vonal, $r->napok, $r->median_hiba_mp, $r->percen_belul_pct, $r->megfigyeles])"
    :numeric-cols="[1, 2, 3, 4]"
    caption="{{ __('A saját kérdésem, a teljes időszakra: mennyire pontos a FUTÁR becslése a tényleges induláshoz képest. A medián hiba másodpercben, és hogy a becslések hány százaléka volt 1 percen belül - a mérések számával együtt.') }}"
/>
@endsection
