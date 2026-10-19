<?php

namespace App\Http\Controllers;

use App\Services\Kfg\ReportQueries;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** 8. oldal - Vonalak osszehasonlitasa */
class CompareController extends Controller
{
    public function __invoke(Request $request, ReportQueries $q)
    {
        $lov = ReportQueries::routeLov();

        $routeA = $request->query('a')
            ?: DB::table('kfg_chosen_route')->where('route_short_name', '4-6')->value('route_id')
            ?: array_values($lov)[0] ?? null;
        $routeB = $request->query('b')
            ?: DB::table('kfg_chosen_route')->where('route_short_name', '1')->value('route_id')
            ?: array_values($lov)[1] ?? null;

        // A ket vonal oras sorozata kozos cimkekre igazitva
        $chartA = $routeA ? $q->routeHourlyToday($routeA) : [];
        $chartB = $routeB ? $q->routeHourlyToday($routeB) : [];
        $aMap = collect($chartA)->pluck('keses_perc', 'ora');
        $bMap = collect($chartB)->pluck('keses_perc', 'ora');
        $hours = collect($chartA)->pluck('ora')->merge(collect($chartB)->pluck('ora'))
            ->unique()->sort()->values();

        return view('osszehasonlitas', [
            'lov' => $lov,
            'routeA' => $routeA,
            'routeB' => $routeB,
            'chartLabels' => $hours,
            'chartA' => $hours->map(fn ($h) => $aMap[$h] ?? null),
            'chartB' => $hours->map(fn ($h) => $bMap[$h] ?? null),
            'metrics' => ($routeA && $routeB) ? $q->compareToday($routeA, $routeB) : [],
            'headway' => ($routeA && $routeB) ? $q->compareHeadway($routeA, $routeB) : [],
            'nameA' => array_search($routeA, $lov) ?: 'A vonal',
            'nameB' => array_search($routeB, $lov) ?: 'B vonal',
        ]);
    }
}
