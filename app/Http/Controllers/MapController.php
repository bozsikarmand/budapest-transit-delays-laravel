<?php

namespace App\Http\Controllers;

use App\Services\Kfg\ReportQueries;

/** 5. oldal - Terkep (elo jarmuvek + megallonkenti keses) */
class MapController extends Controller
{
    public function __invoke(ReportQueries $q)
    {
        return view('terkep', [
            'stops' => $q->mapStops(),
            'vehicles' => $q->mapVehicles(),
        ]);
    }
}
