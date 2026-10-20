@extends('layouts.app')

@section('title', 'Késésfigyelő – Elemzés')

@section('content')
<h1 style="margin-top:0">Elemzés</h1>

<div class="kfg-region">
    <h2>Mit és hogyan mérünk?</h2>
    <div class="kfg-region-body">
        <p style="margin:0">A megbízhatóságot nem egyszerűen „hány perc a késés"-sel mérjük, hanem <strong>medián + 90. percentilis indulási késéssel</strong> és az <strong>5 percnél nagyobb késések arányával</strong> – így egy-egy elakadt jármű nem torzítja el az egész vonal képét. Sűrű vonalon (4-6) a menetrendi késés helyett a <strong>járművek követési szabálytalansága</strong> számít, mert az utas úgyis felszáll az elsőre – a plusz várakozás a követés szórásából adódik. A teljes definíció a MODSZERTAN.md-ben olvasható.</p>
    </div>
</div>

<x-table
    title="A 3 legmegbízhatóbb és a 3 legkevésbé megbízható vonal ma"
    :headers="['Csoport', 'Vonal', 'Pontszám', 'Medián késés (perc)', 'Megfigyelés (db)']"
    :rows="collect($top3)->map(fn($r) => [$r->csoport, $r->vonal, $r->pontszam, $r->median_perc, $r->megfigyeles])"
    :numeric-cols="[2, 3, 4]"
    caption="A központi kérdésre közvetlen válasz: a mai nap legjobb három és legrosszabb három vonala a megbízhatósági pontszám szerint, a pontszám mögötti megfigyelésszámmal együtt."
/>

<p class="kfg-caption-header"><strong>Saját kérdés – mennyire pontos a FUTÁR késésbecslése?</strong> A feed minden percben <em>becsüli</em>, mikor indul a jármű. Összepárosítottuk a becsült indulást a tényleges megálló-érkezéssel (ugyanazon a járművön, csak az érkezés előtt legalább 5 perccel készült becsléssel). Eredmény: a becslés medián hibája vonalanként <strong>1 percen belül</strong> van.</p>

<x-table
    title="Vonalak rangsora ma (reliability pontszám)"
    :headers="['Vonal', 'Pontszám', 'Megfigyelések (db)', 'Medián késés (perc)', '>5 perc (%)']"
    :rows="collect($rangsor)->map(fn($r) => [$r->vonal, $r->pontszam, $r->megfigyelesek, $r->median_perc, $r->pct_gt5])"
    :numeric-cols="[1, 2, 3, 4]"
    export="rangsor"
/>

<x-chart
    id="napi-chart" type="line" legend
    title="Medián indulási késés az órákban - 4-6 villamos vs. 4-es betétjárat (perc)"
    :labels="$chartHours"
    :datasets="[
        ['label' => '4-6 villamos', 'data' => $chart46],
        ['label' => '4-es betétjárat', 'data' => $chart4],
    ]"
    :y-min="0"
/>

<x-table
    title="Előrejelzés a következő órára (várható pontszám)"
    :headers="['Vonal', 'Várt pontszám', 'Előzmény (nap)']"
    :rows="collect($elorejelzes)->map(fn($r) => [$r->vonal, $r->vart_pontszam, $r->elozmeny_napok])"
    :numeric-cols="[1, 2]"
    export="elorejelzes"
    caption="A táblázat a következő órára várható megbízhatósági pontszámot mutatja vonalanként - az előrejelzés az adott óra korábbi napokbeli átlagán alapul (az előzmény-napok száma mindig látható). Ahogy gyűlik a többnapos adat, az előrejelzés egyre pontosabb lesz, és a rendszer a későbbiekben a visszamérést is tárolja."
/>

<x-table
    title="Csapadék hatása a pontosságra (órai összevetés)"
    :headers="['Csapadék', 'Átlagos >5 perc (%)', 'Óra-megfigyelések']"
    :rows="collect($idojaras)->map(fn($r) => [$r->csapadek, $r->atlag_gt5_pct, $r->ora_megfigyelesek])"
    :numeric-cols="[1, 2]"
    export="idojaras"
    caption="A táblázat azt vizsgálja, hogy a csapadékos órákban átlagosan többet késnek-e a járatok - az open-meteo ingyenes időjárás-adatával párosítva. Figyelem: az eredmény korreláció, nem ok-okozat, és a minta mérete (az óra-megfigyelések száma) minden sorban látszik."
/>

<x-table
    title="BKK zavarok és a késés kapcsolata (órai összevetés)"
    :headers="['Óra típusa', 'Átlagos >5 perc (%)', 'Óra-megfigyelések']"
    :rows="collect($zavarok)->map(fn($r) => [$r->allapot, $r->atlag_gt5_pct, $r->ora_megfigyelesek])"
    :numeric-cols="[1, 2]"
    export="zavarok"
    caption="A BKK zavar-feedjei alapján azon órákat, amikor a kiválasztott vonalainkat érintő forgalmi zavart jelzett a rendszer, összevetettük a zavar nélküli órákkal - hogy látszik, mennyit ront a pontosságon egy bejelentett zavar."
/>

<x-table
    title="Zavarok ok-elemzése: melyik zavarnál romlott el a pontosság?"
    :headers="['Nap', 'Óra', 'Vonal', 'Zavar', 'Zavaros óra >5 perc (%)', 'Az óra átlaga (%)', 'Eltérés (pont)']"
    :rows="collect($zavarOk)->map(fn($r) => [$r->nap, $r->ora, $r->vonal, \Illuminate\Support\Str::limit($r->zavar, 60), $r->zavaros_ora_pct, $r->atlag_pct, $r->elteres_pct])"
    :numeric-cols="[1, 4, 5, 6]"
    export="zavar-ok"
    caption="A táblázat visszaméri a konkrét zavarokat: a zavart tartalmazó óra >5 perces késésarányát összevetjük ugyanannak az órának az eddigi napokbeli átlagával. A pozitív eltérés azt mutatja, hogy az adott zavar valóban romlást okozott (nem puszta egybeesés)."
/>

<x-chart
    id="headway-chart" type="line" legend
    title="4-6 villamos - követési szabálytalanság (CV)"
    :labels="collect($headwayCv)->pluck('slot')"
    :datasets="[['label' => 'Követés szabálytalansága (CV)', 'data' => collect($headwayCv)->pluck('cv')]]"
    :y-min="0"
    caption="A CV (szórás/átlag) minél magasabb, annál szabálytalanabb a járműkövetés - sűrű vonalon ez okozza az utas plusz várakozását (a vonal-oldalon a 15 perces bontás is látható)."
/>

<x-table
    title="Tervezett vs. megfigyelt járatok (ma, óránként)"
    :headers="['Vonal', 'Óra', 'Tervezett', 'Megfigyelt', 'Hiányzik']"
    :rows="collect($hianyzo)->map(fn($r) => [$r->vonal, $r->ora, $r->tervezett, $r->megfigyelt, $r->hianyzik])"
    :numeric-cols="[1, 2, 3, 4]"
    export="hianyzo"
/>

<x-chart
    id="napok-chart" type="line" legend
    title="Napi megbízhatósági pontszám vonalanként (az elmúlt napok)"
    :labels="collect($napok)->pluck('vonal')"
    :datasets="[['label' => 'Pontszám', 'data' => collect($napok)->pluck('pontszam')]]"
    :y-min="0" :y-max="100"
    caption="A grafikon az elmúlt napok napi pontszámait veti össze vonalanként - ahogy telnek a napok, a „(előző nap)" jelölésű pontokkal követhető, hogy romlik-e vagy javul-e egy vonal megbízhatósága."
/>

<x-table
    title="Becslési hiba (|becsült - tényleges| indulás) óránként"
    :headers="['Vonal', 'Óra', 'Medián hiba (mp)', '1 percen belül (%)', 'Megfigyelések']"
    :rows="collect($forecast)->map(fn($r) => [$r->vonal, $r->ora, $r->med_hiba_s, $r->egy_percen_belul_pct, $r->megfigyelesek])"
    :numeric-cols="[1, 2, 3, 4]"
    export="forecast"
/>
@endsection
