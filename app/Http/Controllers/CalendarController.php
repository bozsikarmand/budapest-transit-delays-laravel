<?php

namespace App\Http\Controllers;

use App\Services\Kfg\ReportQueries;
use Carbon\Carbon;

/** 6. oldal - Naptar (vonalankenti napi pontszam, szinkodolva) */
class CalendarController extends Controller
{
    public function __invoke(ReportQueries $q)
    {
        $scores = $q->calendarScores();
        $networkAvg = collect($q->calendarNetworkAvg())->pluck('atlag', 'nap');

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

        // Nap-fejlecek: m-d + het napja + hetvege jeloles
        $headers = [];
        foreach ($days as $day) {
            $d = Carbon::parse($day);
            $headers[$day] = (object) [
                'cimke' => $d->format('m-d').' '.$d->isoFormat('dd'),
                'hetvege' => $d->isWeekend(),
            ];
        }

        return view('calendar', [
            'matrix' => $matrix,
            'days' => $days,
            'headers' => $headers,
            'networkAvg' => $networkAvg,
        ]);
    }
}
