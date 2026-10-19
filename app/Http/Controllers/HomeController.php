<?php

namespace App\Http\Controllers;

use App\Services\Kfg\ReportQueries;

/** 1. oldal - Attekinto */
class HomeController extends Controller
{
    public function __invoke(ReportQueries $q)
    {
        return view('home', [
            'kpis' => $q->homeKpis(),
            'alerts' => $q->homeAlerts(),
            'digest' => $q->latestDigest(),
            'networkScore' => $q->networkScoreToday(),
            'trend' => $q->networkScoreTrend(),
            'routeScores' => $q->routeScoresToday(),
            'routes' => $q->routeSummaryToday(),
        ]);
    }
}
