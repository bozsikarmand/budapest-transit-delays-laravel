<?php

namespace App\Http\Controllers;

use App\Services\Kfg\ReportQueries;
use App\Services\Kfg\UptimeService;

/** 3. oldal - Adatminoseg */
class QualityController extends Controller
{
    public function __invoke(ReportQueries $q, UptimeService $uptime)
    {
        return view('data-quality', [
            'uptime' => $uptime->current(),
            'apiCards' => $q->apiStatusCards(),
            'fetchOra' => $q->qualityHourly(),
            'megfigyelesOra' => $q->qualityObsHourly(),
            'lyukak' => $q->qualityGaps(),
        ]);
    }
}
