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
                [__('Vonal'), __('Megfigyelések'), __('Járat-megfigyelések'), __('Átlagos medián késés (perc)'), __('Átlagos P90 késés (perc)'), __('>5 perc késés (%)')],
                fn () => array_map(fn ($r) => [$r->vonal, $r->megfigyelesek, $r->jarat_megfigyelesek, $r->atlag_median_perc, $r->atlag_p90_perc, $r->pct_gt5], $q->routeSummaryToday()),
            ],
            'riasztasok' => [
                'kesesfigyelo_riasztasok.csv',
                [__('Vonal'), __('Óra'), __('Órai >5 perc (%)'), __('Napi átlag (%)')],
                fn () => array_map(fn ($r) => [$r->vonal, $r->ora, $r->orai_pct, $r->napi_atlag_pct], $q->homeAlerts()),
            ],
            'rangsor' => [
                'kesesfigyelo_rangsor.csv',
                [__('Vonal'), __('Pontszám'), __('Megfigyelések (db)'), __('Medián késés (perc)'), __('>5 perc (%)')],
                fn () => array_map(fn ($r) => [$r->vonal, $r->pontszam, $r->megfigyelesek, $r->median_perc, $r->pct_gt5], $q->rankingToday()),
            ],
            'elorejelzes' => [
                'kesesfigyelo_elorejelzes.csv',
                [__('Vonal'), __('Várt pontszám'), __('Előzmény (nap)')],
                fn () => array_map(fn ($r) => [$r->vonal, $r->vart_pontszam, $r->elozmeny_napok], $q->predictions()),
            ],
            'idojaras' => [
                'kesesfigyelo_idojaras.csv',
                [__('Csapadék'), __('Átlagos >5 perc (%)'), __('Óra-megfigyelések')],
                fn () => array_map(fn ($r) => [$r->csapadek, $r->atlag_gt5_pct, $r->ora_megfigyelesek], $q->weatherImpact()),
            ],
            'zavarok' => [
                'kesesfigyelo_zavarok.csv',
                [__('Óra típusa'), __('Átlagos >5 perc (%)'), __('Óra-megfigyelések')],
                fn () => array_map(fn ($r) => [$r->allapot, $r->atlag_gt5_pct, $r->ora_megfigyelesek], $q->alertCorrelation()),
            ],
            'zavar-ok' => [
                'kesesfigyelo_zavar_ok_elemzes.csv',
                [__('Nap'), __('Óra'), __('Vonal'), __('Zavar'), __('Zavaros óra >5 perc (%)'), __('Az óra átlaga (%)'), __('Eltérés (pont)')],
                fn () => array_map(fn ($r) => [$r->nap, $r->ora, $r->vonal, $r->zavar, $r->zavaros_ora_pct, $r->atlag_pct, $r->elteres_pct], $q->alertImpactList(500)),
            ],
            'megallo-elorejelzes' => [
                'kesesfigyelo_megallo_elorejelzes.csv',
                [__('Vonal (részlet)'), __('Megálló'), __('Óra'), __('Várható késés (perc)'), __('Intervallum alsó (perc)'), __('Intervallum felső (perc)'), __('Megfigyelések')],
                fn () => array_map(fn ($r) => [$r->route_id, $r->megallo, $r->pred_ora, $r->vart_keses_perc, $r->also_perc, $r->felso_perc, $r->megfigyelesek], $q->allStopPredictions()),
            ],
            'hianyzo' => [
                'kesesfigyelo_hianyzo_jaratok.csv',
                [__('Vonal'), __('Óra'), __('Tervezett'), __('Megfigyelt'), __('Hiányzik')],
                fn () => array_map(fn ($r) => [$r->vonal, $r->ora, $r->tervezett, $r->megfigyelt, $r->hianyzik], $q->missingToday()),
            ],
            'adatminoseg' => [
                'kesesfigyelo_adatminoseg.csv',
                [__('Óra (budapesti)'), __('Feed'), __('Lekérdezések'), __('Sikeres'), __('Hibás'), __('Perc lefedve'), __('Átlagos méret (B)')],
                fn () => array_map(fn ($r) => [$r->ora, $r->feed, $r->lekerdezesek, $r->sikeres, $r->hibas, $r->perc_lefedve, $r->atlag_meret], $q->qualityHourly(500)),
            ],
            'rangsor_teljes' => [
                'kesesfigyelo_rangsor_teljes.csv',
                [__('Vonal'), __('Napok (db)'), __('Medián késés (perc)'), __('P90 késés (perc)'), __('>5 perc (%)'), __('Pontszám'), __('Megfigyelés (db)')],
                fn () => array_map(fn ($r) => [$r->vonal, $r->napok, $r->median_perc, $r->p90_perc, $r->pct_gt5, $r->pontszam, $r->megfigyeles], $q->rankingAllTime()),
            ],
            'forecast' => [
                'kesesfigyelo_forecast.csv',
                [__('Vonal'), __('Óra'), __('Medián hiba (mp)'), __('1 percen belül (%)'), __('Megfigyelések')],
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
