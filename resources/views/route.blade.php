@extends('layouts.app')

@section('title', __('Késésfigyelő – Vonal részletesen'))

@section('content')
<h1 style="margin-top:0">{{ __('Vonal részletesen') }}</h1>

<form class="kfg-filter" method="get" action="{{ route('route') }}">
    <label for="vonal">{{ __('Vonal') }}</label>
    <select id="vonal" name="vonal">
        @foreach($lov as $short => $rid)
            <option value="{{ $rid }}" {{ $rid === $routeId ? 'selected' : '' }}>{{ $short }}</option>
        @endforeach
    </select>
    {{-- 3.2.2: a valasztas onmagaban nem tolt be uj oldalt --}}
    <button type="submit">{{ __('Betöltés') }}</button>
</form>

<x-chart
    id="ora-chart" type="line"
    title="{{ __('Indulási késés az óra folyamán (perc, medián - ma)') }}"
    :labels="collect($oraChart)->pluck('ora')"
    :datasets="[['label' => __('Medián késés (perc)'), 'data' => collect($oraChart)->pluck('keses_perc')]]"
    :y-min="0"
/>

<x-chart
    id="nap-chart" type="line"
    title="{{ __('Medián késés napok szerint (az összegyűjtött napok)') }}"
    :labels="collect($napChart)->pluck('nap')"
    :datasets="[['label' => __('Medián késés (perc)'), 'data' => collect($napChart)->pluck('keses_perc')]]"
    :y-min="0"
    caption="{{ __('Ez a görbe a kiválasztott vonal összegyűjtött napjait mutatja – így válaszolja meg az app a „hogyan változik a pontosság a napok között" kérdést. Ahogy telik a 3 nap (és tovább), a pontok egyre jobban kirajzolják a vonal trendjét.') }}"
/>

<x-chart
    id="tegnap-chart" type="line" legend
    title="{{ __('Óránkénti medián késés - ma vs tegnap (perc)') }}"
    :labels="$mtLabels"
    :datasets="[
        ['label' => __('Ma'), 'data' => $maData],
        ['label' => __('Tegnap'), 'data' => $tegnapData],
    ]"
    :y-min="0"
    caption="{{ __('Két sorozat: a mai és a tegnapi nap óránkénti medián késése – az eltérésből látszik, hogy egy rossz nap vagy egy rossz óra okozza a kést. Tegnapra csak a gyűjtés elindulása után van adat.') }}"
/>

<x-table
    title="{{ __('Hol késnek a járatok? (ma, megállónként)') }}"
    :headers="[__('Megálló'), __('Megfigyelések'), __('Átlagos késés (perc)'), __('Medián késés (perc)'), __('>5 perc (%)')]"
    :rows="collect($megallok)->map(fn($m) => [$m->megallo, $m->megfigyelesek, $m->atlag_kes_perc, $m->median_kes_perc, $m->pct_gt5])"
    :numeric-cols="[1, 2, 3, 4]"
    caption="{{ __('A lista azokat a megállókat sorolja, ahol a járatok átlagosan a legtöbbet késtek ma - a késés halmozódása jelzi, hol keletkezik a probléma a vonal mentén.') }}"
/>

<x-table
    title="{{ __('Járműkövetés szabályossága (15 perces ablakok)') }}"
    :headers="[__('Időablak'), __('Átlagos követés (perc)'), __('CV (szabálytalanság)'), __('Plusz várakozás (mp)'), __('Megfigyelések')]"
    :rows="collect($headway)->map(fn($h) => [$h->ablak, $h->atlag_kovetes_perc, $h->cv, $h->plusz_varakozas_s, $h->megfigyelesek])"
    :numeric-cols="[1, 2, 3, 4]"
    caption="{{ __('A táblázat a kiválasztott vonalon mért járműkövetést mutatja - a CV minél magasabb, annál jobban összetorlódnak a járművek, és a „plusz várakozás" az utast ezen felül érő többletmásodperc (sűrű vonalakon ez a fontosabb szám, mint a menetrendi késés).') }}"
/>

<x-table
    title="{{ __('Követési előrejelzés (a következő 2×15 perc)') }}"
    :headers="[__('Várható időablak'), __('Irány'), __('Várható CV'), __('Várható plusz várakozás (mp)'), __('A trend alapjául szolgáló ablakok')]"
    :rows="collect($headwayPred)->map(fn($p) => [$p->ablak, $p->direction_id, $p->vart_cv, $p->vart_plusz_varakozas_s, $p->slots_used])"
    :numeric-cols="[1, 2, 3, 4]"
    caption="{{ __('Az utolsó 2 óra követési szabálytalanságának (CV) trendjéből extrapoláljuk a következő két negyedórát - a „várható CV" a felszállási torlodás mértékét jelzi előre. Minél több ablak áll rendelkezésre, annál biztosabb a trend.') }}"
/>

<x-table
    title="{{ __('Megállónkénti késés-előrejelzés a következő órára') }}"
    :headers="[__('Megálló'), __('Óra'), __('Várható késés (perc)'), __('Intervallum alsó (perc)'), __('Intervallum felső (perc)'), __('Megfigyelések')]"
    :rows="collect($stopPred)->map(fn($p) => [$p->megallo, $p->pred_ora, $p->vart_keses_perc, $p->also_perc, $p->felso_perc, $p->megfigyelesek])"
    :numeric-cols="[1, 2, 3, 4, 5]"
    caption="{{ __('Az utolsó két óra megállónkénti késéséből becsüljük a következő órát; az intervallum szélessége a FUTÁR-becslés eddigi hibájából adódik (minél pontosabb volt a becslés, annál szűkebb a sáv).') }}"
/>
@endsection
