<?php

use Illuminate\Support\Facades\Schedule;

/*
|--------------------------------------------------------------------------
| Kesesfigyelo utemezes (Oracle: db/scheduler/jobs.sql portja)
|--------------------------------------------------------------------------
| Futatas: php artisan schedule:work   (vagy crontab: * * * * * cd <app> &&
|   php artisan schedule:run >> /dev/null 2>&1)
|
| Az atfedes-vedelmet (LOCK_* sorok az Oracle-ban) itt a withoutOverlapping()
| adja. Minden tarolt ido UTC; a budapesti idopontokat a ->timezone() jelzi.
*/

// Percenkenti RT gyujtes (TU + VP; Alerts minden 5. percben) - KFG_FETCH_RT
// A gyujtes egyben kikapcsolhato (KFG_GYUJTES_ENABLED=false az .env-ben):
// ilyenkor az app tovabb el, az adatok megorzodnek, csak nem fut uj gyujtes.
$kfgGyujtes = env('KFG_GYUJTES_ENABLED', true);

if ($kfgGyujtes) {
    Schedule::command('kfg:fetch-rt')->everyMinute()->withoutOverlapping();

    // Percenkenti feldolgozas (a fetch utan, az eredetiben :30 mp-kor) - KFG_PARSE_RT
    Schedule::command('kfg:parse')->everyMinute()->withoutOverlapping();

    // Oraado: 3 percenkent - KFG_WATCHDOG
    Schedule::command('kfg:watchdog')->everyThreeMinutes();

    // Napi statikus GTFS frissites 03:40-kor (budapesti ido) - KFG_FETCH_STATIC
    Schedule::command('kfg:fetch-static')->dailyAt('03:40')->timezone('Europe/Budapest');

    // Orankenti aggregacio :07-kor - KFG_BUILD_METRICS (inkrementalis)
    Schedule::command('kfg:build-metrics')->hourlyAt(7)->withoutOverlapping();

    // Ejszakai TELJES napi ujraepites 03:30-kor (budapesti ido) - KFG_BUILD_FULL
    Schedule::command('kfg:build-full')->dailyAt('03:30')->timezone('Europe/Budapest')->withoutOverlapping();

    // Idojaras frissites 6 orankent - KFG_FETCH_WEATHER
    Schedule::command('kfg:fetch-weather', ['--days' => 3])->everySixHours();

    // Kulso API-k probenak 15 percenkent - KFG_PROBE_APIS
    Schedule::command('kfg:probe-apis')->everyFifteenMinutes();

    // Napi osszefoglalo reggel 06:45 (budapesti ido) - KFG_DIGEST
    Schedule::command('kfg:digest')->dailyAt('06:45')->timezone('Europe/Budapest');
}
