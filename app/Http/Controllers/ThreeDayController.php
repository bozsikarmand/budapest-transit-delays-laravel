<?php

namespace App\Http\Controllers;

use App\Services\Kfg\ReportQueries;

/** 9. oldal - A teljes gyujtesi idoszak egyben */
class ThreeDayController extends Controller
{
    public function __invoke(ReportQueries $q)
    {
        return view('three-days', [
            'rangsor' => $q->rankingAllTime(),
            'hianyzo' => $q->missingAllTime(),
            'orai' => $q->hourlyAllTime(),
            'headway' => $q->headwayAllTime(),
            'forecast' => $q->forecastAllTime(),
        ]);
    }
}
