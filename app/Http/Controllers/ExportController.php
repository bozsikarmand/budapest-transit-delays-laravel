<?php

namespace App\Http\Controllers;

use App\Services\Kfg\ReportQueries;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * CSV-export minden tablazathoz (az APEX "CSV export" attributum portja).
 * A {report} nev feherlista-szeru - csak a kotiheto lekerdezesek engedettek.
 */
class ExportController extends Controller
{
    public function __invoke(string $report, ReportQueries $q)
    {
        $reports = [
            'vonalak' => [
                'kesesfigyelo_export.csv',
                ['Vonal', 'Megfigyelések', 'Járat-megfigyelések', 'Átlagos medián késés (perc)', 'Átlagos P90 késés (perc)', '>5 perc késés (%)'],
                fn () => array_map(fn ($r) => [$r->vonal, $r->megfigyelesek, $r->jarat_megfigyelesek, $r->atlag_median_perc, $r->atlag_p90_perc, $r->pct_gt5], $q->routeSummaryToday()),
            ],
            'riasztasok' => [
                'kesesfigyelo_riasztasok.csv',
                ['Vonal', 'Óra', 'Órai >5 perc (%)', 'Napi átlag (%)'],
                fn () => array_map(fn ($r) => [$r->vonal, $r->ora, $r->orai_pct, $r->napi_atlag_pct], $q->homeAlerts()),
            ],
            'rangsor' => [
                'kesesfigyelo_rangsor.csv',
                ['Vonal', 'Pontszám', 'Megfigyelések (db)', 'Medián késés (perc)', '>5 perc (%)'],
                fn () => array_map(fn ($r) => [$r->vonal, $r->pontszam, $r->megfigyelesek, $r->median_perc, $r->pct_gt5], $q->rankingToday()),
            ],
            'elorejelzes' => [
                'kesesfigyelo_elorejelzes.csv',
                ['Vonal', 'Várt pontszám', 'Előzmény (nap)'],
                fn () => array_map(fn ($r) => [$r->vonal, $r->vart_pontszam, $r->elozmeny_napok], $q->predictions()),
            ],
            'idojaras' => [
                'kesesfigyelo_idojaras.csv',
                ['Csapadék', 'Átlagos >5 perc (%)', 'Óra-megfigyelések'],
                fn () => array_map(fn ($r) => [$r->csapadek, $r->atlag_gt5_pct, $r->ora_megfigyelesek], $q->weatherImpact()),
            ],
            'zavarok' => [
                'kesesfigyelo_zavarok.csv',
                ['Óra típusa', 'Átlagos >5 perc (%)', 'Óra-megfigyelések'],
                fn () => array_map(fn ($r) => [$r->allapot, $r->atlag_gt5_pct, $r->ora_megfigyelesek], $q->alertCorrelation()),
            ],
            'zavar-ok' => [
                'kesesfigyelo_zavar_ok_elemzes.csv',
                ['Nap', 'Óra', 'Vonal', 'Zavar', 'Zavaros óra >5 perc (%)', 'Az óra átlaga (%)', 'Eltérés (pont)'],
                fn () => array_map(fn ($r) => [$r->nap, $r->ora, $r->vonal, $r->zavar, $r->zavaros_ora_pct, $r->atlag_pct, $r->elteres_pct], $q->alertImpactList(500)),
            ],
            'megallo-elorejelzes' => [
                'kesesfigyelo_megallo_elorejelzes.csv',
                ['Vonal (részlet)', 'Megálló', 'Óra', 'Várható késés (perc)', 'Intervallum alsó (perc)', 'Intervallum felső (perc)', 'Megfigyelések'],
                fn () => array_map(fn ($r) => [$r->route_id, $r->megallo, $r->pred_ora, $r->vart_keses_perc, $r->also_perc, $r->felso_perc, $r->megfigyelesek], $q->allStopPredictions()),
            ],
            'hianyzo' => [
                'kesesfigyelo_hianyzo_jaratok.csv',
                ['Vonal', 'Óra', 'Tervezett', 'Megfigyelt', 'Hiányzik'],
                fn () => array_map(fn ($r) => [$r->vonal, $r->ora, $r->tervezett, $r->megfigyelt, $r->hianyzik], $q->missingToday()),
            ],
            'adatminoseg' => [
                'kesesfigyelo_adatminoseg.csv',
                ['Óra (budapesti)', 'Feed', 'Lekérdezések', 'Sikeres', 'Hibás', 'Perc lefedve', 'Átlagos méret (B)'],
                fn () => array_map(fn ($r) => [$r->ora, $r->feed, $r->lekerdezesek, $r->sikeres, $r->hibas, $r->perc_lefedve, $r->atlag_meret], $q->qualityHourly(500)),
            ],
            'rangsor_teljes' => [
                'kesesfigyelo_rangsor_teljes.csv',
                ['Vonal', 'Napok (db)', 'Medián késés (perc)', 'P90 késés (perc)', '>5 perc (%)', 'Pontszám', 'Megfigyelés (db)'],
                fn () => array_map(fn ($r) => [$r->vonal, $r->napok, $r->median_perc, $r->p90_perc, $r->pct_gt5, $r->pontszam, $r->megfigyeles], $q->rankingAllTime()),
            ],
            'forecast' => [
                'kesesfigyelo_forecast.csv',
                ['Vonal', 'Óra', 'Medián hiba (mp)', '1 percen belül (%)', 'Megfigyelések'],
                fn () => array_map(fn ($r) => [$r->vonal, $r->ora, $r->med_hiba_s, $r->egy_percen_belul_pct, $r->megfigyelesek], $q->forecastToday()),
            ],
        ];

        if (! isset($reports[$report])) {
            abort(404);
        }

        [$filename, $header, $rowsFn] = $reports[$report];

        return new StreamedResponse(function () use ($header, $rowsFn) {
            $out = fopen('php://output', 'w');
            fputcsv($out, $header, ';');
            foreach ($rowsFn() as $row) {
                fputcsv($out, $row, ';');
            }
            fclose($out);
        }, 200, [
            'Content-Type' => 'text/csv; charset=utf-8',
            'Content-Disposition' => 'attachment; filename="'.$filename.'"',
        ]);
    }
}
