<?php

namespace App\Http\Controllers;

use App\Services\Kfg\ReportQueries;

/** 6. oldal - Naptar (vonalankenti napi pontszam, szinkodolva) */
class CalendarController extends Controller
{
    public function __invoke(ReportQueries $q)
    {
        $scores = $q->calendarScores();

        // Vonalsorok x napok matrix
        $matrix = [];
        $days = [];
        foreach ($scores as $row) {
            $matrix[$row->vonal][$row->nap] = $row;
            $days[$row->nap] = true;
        }
        $days = array_keys($days);
        sort($days);
        ksort($matrix);

        return view('naptar', [
            'matrix' => $matrix,
            'days' => $days,
        ]);
    }
}
