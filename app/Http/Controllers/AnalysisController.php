<?php

namespace App\Http\Controllers;

use App\Services\Kfg\ReportQueries;

/** 4. oldal - Elemzes */
class AnalysisController extends Controller
{
    public function __invoke(ReportQueries $q)
    {
        // 4-6 vs 4-es: kozos ora-cimkekre igazitva (null kitoltes)
        $chart46 = $q->routeHourlyMedianByShortName('4-6');
        $chart4 = $q->routeHourlyMedianByShortName('4');
        $map46 = collect($chart46)->pluck('keses_perc', 'ora');
        $map4 = collect($chart4)->pluck('keses_perc', 'ora');
        $chartHours = collect($chart46)->pluck('ora')->merge(collect($chart4)->pluck('ora'))
            ->unique()->sort()->values();

        return view('analysis', [
            'top3' => $q->top3Bottom3(),
            'rangsor' => $q->rankingToday(),
            'chartHours' => $chartHours,
            'chart46' => $chartHours->map(fn ($h) => $map46[$h] ?? null),
            'chart4' => $chartHours->map(fn ($h) => $map4[$h] ?? null),
            'elorejelzes' => $q->predictions(),
            'idojaras' => $q->weatherImpact(),
            'zavarok' => $q->alertCorrelation(),
            'zavarOk' => $q->alertImpactList(),
            'headwayCv' => $q->headwayCvToday('4-6'),
            'hianyzo' => $q->missingToday(),
            'napok' => $q->routeScoresByDay(2),
            'forecast' => $q->forecastToday(),
        ]);
    }
}
