@extends('layouts.app')

@section('title', 'Késésfigyelő – Vonal részletesen')

@section('content')
<h1 style="margin-top:0">Vonal részletesen</h1>

<form class="kfg-filter" method="get" action="{{ route('vonal') }}">
    <label for="vonal">Vonal</label>
    <select id="vonal" name="vonal" onchange="this.form.submit()">
        @foreach($lov as $short => $rid)
            <option value="{{ $rid }}" {{ $rid === $routeId ? 'selected' : '' }}>{{ $short }}</option>
        @endforeach
    </select>
    <noscript><button type="submit">Betöltés</button></noscript>
</form>

<x-chart
    id="ora-chart" type="line"
    title="Indulási késés az óra folyamán (perc, medián - ma)"
    :labels="collect($oraChart)->pluck('ora')"
    :datasets="[['label' => 'Medián késés (perc)', 'data' => collect($oraChart)->pluck('keses_perc')]]"
    :y-min="0"
/>

<x-chart
    id="nap-chart" type="line"
    title="Medián késés napok szerint (az összegyűjtött napok)"
    :labels="collect($napChart)->pluck('nap')"
    :datasets="[['label' => 'Medián késés (perc)', 'data' => collect($napChart)->pluck('keses_perc')]]"
    :y-min="0"
    caption="Ez a görbe a kiválasztott vonal összegyűjtött napjait mutatja – így válaszolja meg az app a „hogyan változik a pontosság a napok között" kérdést. Ahogy telik a 3 nap (és tovább), a pontok egyre jobban kirajzolják a vonal trendjét."
/>

<x-chart
    id="tegnap-chart" type="line" legend
    title="Óránkénti medián késés - ma vs tegnap (perc)"
    :labels="$mtLabels"
    :datasets="[
        ['label' => 'Ma', 'data' => $maData],
        ['label' => 'Tegnap', 'data' => $tegnapData],
    ]"
    :y-min="0"
    caption="Két sorozat: a mai és a tegnapi nap óránkénti medián késése – az eltérésből látszik, hogy egy rossz nap vagy egy rossz óra okozza a kést. Tegnapra csak a gyűjtés elindulása után van adat."
/>

<x-table
    title="Hol késnek a járatok? (ma, megállónként)"
    :headers="['Megálló', 'Megfigyelések', 'Átlagos késés (perc)', 'Medián késés (perc)', '>5 perc (%)']"
    :rows="collect($megallok)->map(fn($m) => [$m->megallo, $m->megfigyelesek, $m->atlag_kes_perc, $m->median_kes_perc, $m->pct_gt5])"
    :numeric-cols="[1, 2, 3, 4]"
    caption="A lista azokat a megállókat sorolja, ahol a járatok átlagosan a legtöbbet késtek ma - a késés halmozódása jelzi, hol keletkezik a probléma a vonal mentén."
/>

<x-table
    title="Járműkövetés szabályossága (15 perces ablakok)"
    :headers="['Időablak', 'Átlagos követés (perc)', 'CV (szabálytalanság)', 'Plusz várakozás (mp)', 'Megfigyelések']"
    :rows="collect($headway)->map(fn($h) => [$h->ablak, $h->atlag_kovetes_perc, $h->cv, $h->plusz_varakozas_s, $h->megfigyelesek])"
    :numeric-cols="[1, 2, 3, 4]"
    caption="A táblázat a kiválasztott vonalon mért járműkövetést mutatja - a CV minél magasabb, annál jobban összetorlódnak a járművek, és a „plusz várakozás" az utast ezen felül érő többletmásodperc (sűrű vonalakon ez a fontosabb szám, mint a menetrendi késés)."
/>
@endsection
