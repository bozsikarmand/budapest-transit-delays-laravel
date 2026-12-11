<?php

namespace App\Http\Controllers;

use App\Services\Kfg\MetricsBuilder;
use App\Services\Kfg\ReportQueries;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** 2. oldal - Vonal reszletesen */
class RouteDetailController extends Controller
{
    public function __invoke(Request $request, ReportQueries $q)
    {
        $lov = ReportQueries::routeLov();

        $routeId = $request->query('vonal')
            ?: DB::table('kfg_chosen_route')->where('route_short_name', '4-6')->value('route_id')
            ?: array_values($lov)[0] ?? null;

        $ma = MetricsBuilder::todayBp();
        $tegnap = Carbon::parse($ma)->subDay()->toDateString();

        // Ma vs tegnap: a ket sorozatot kozos ora-cimkekre igazitjuk (null kitoltes)
        $maChart = $routeId ? $q->routeHourlyToday($routeId, $ma) : [];
        $tegnapChart = $routeId ? $q->routeHourlyToday($routeId, $tegnap) : [];
        $maMap = collect($maChart)->pluck('keses_perc', 'ora');
        $teMap = collect($tegnapChart)->pluck('keses_perc', 'ora');
        $mtHours = collect($maChart)->pluck('ora')->merge(collect($tegnapChart)->pluck('ora'))
            ->unique()->sort()->values();

        return view('route', [
            'lov' => $lov,
            'routeId' => $routeId,
            'oraChart' => $routeId ? $q->routeHourlyToday($routeId) : [],
            'napChart' => $routeId ? $q->routeDaily($routeId) : [],
            'mtLabels' => $mtHours,
            'maData' => $mtHours->map(fn ($h) => $maMap[$h] ?? null),
            'tegnapData' => $mtHours->map(fn ($h) => $teMap[$h] ?? null),
            'megallok' => $routeId ? $q->routeStopDay($routeId) : [],
            'headway' => $routeId ? $q->routeHeadway($routeId) : [],
            'headwayPred' => $routeId ? $q->routeHeadwayPrediction($routeId) : [],
            'stopPred' => $routeId ? $q->routeStopPrediction($routeId) : [],
        ]);
    }
}
