<?php

namespace Tests\Feature;

use App\Services\Kfg\BkkFetcher;
use App\Services\Kfg\FeedParser;
use App\Services\Kfg\MetricsBuilder;
use Carbon\Carbon;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Support\Pb;
use Tests\TestCase;

/**
 * Az aggregacio tesztjei (Oracle: test_metrics.pkb + test_anal.pkb portja):
 * median/P90/pct>5, pontszam, hiányzo jaratok, headway-CV, forecast.
 */
class MetricsBuilderTest extends TestCase
{
    use RefreshDatabase;

    private int $feedTs;

    private string $nap;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();

        // Statikus mini-tartalom
        DB::table('kfg_st_route')->insert([
            ['route_id' => 'R46', 'route_short_name' => '4-6', 'route_type' => 0],
        ]);
        DB::table('kfg_st_trip')->insert([
            ['trip_id' => 'T1', 'route_id' => 'R46', 'service_id' => 'S1', 'direction_id' => 0],
            ['trip_id' => 'T2', 'route_id' => 'R46', 'service_id' => 'S1', 'direction_id' => 0],
        ]);
        DB::table('kfg_st_calendar_dates')->insert([
            ['service_id' => 'S1', 'date_str' => now('Europe/Budapest')->format('Ymd'), 'exception_type' => 1],
        ]);
        DB::table('kfg_st_stop_time')->insert([
            ['trip_id' => 'T1', 'stop_sequence' => 1, 'stop_id' => 'STOP1', 'departure_secs' => 8 * 3600],
            ['trip_id' => 'T2', 'stop_sequence' => 1, 'stop_id' => 'STOP1', 'departure_secs' => 8 * 3600 + 900],
        ]);
        DB::table('kfg_chosen_route')->where('route_short_name', '4-6')->update(['route_id' => 'R46']);

        // rogzitett napkozbeni ido: ejfel koruli futasnal az "elozo ora" mas napra esne
        Carbon::setTestNow(Carbon::now('Europe/Budapest')->setTime(12, 0)->utc());
        $this->feedTs = now('UTC')->getTimestamp();
        $this->nap = now('UTC')->setTimezone('Europe/Budapest')->toDateString();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function insertRaw(string $feedType, int $feedTs, string $payload): int
    {
        return (int) DB::table('kfg_rt_raw')->insertGetId([
            'feed_type' => $feedType,
            'fetched_at' => Carbon::createFromTimestampUTC($feedTs)->format('Y-m-d H:i:s'),
            'http_status' => 200,
            'feed_timestamp' => $feedTs,
            'payload' => $payload,
            'payload_bytes' => strlen($payload),
            'parse_status' => 'NEW',
        ]);
    }

    /**
     * Fabrikalunk egy TU-feedet N megalloval, ahol az i. megallo kesese $delays[i] mp.
     * A menetrendi horgony a realcity kiterjesztes.
     */
    private function feedWithDelays(string $tripId, array $delays, ?int $ts = null): void
    {
        $ts ??= $this->feedTs;
        $stus = [];
        foreach ($delays as $i => $delayS) {
            $schedDep = $ts + 300 + $i * 60;      // menetrendi indulas
            $estDep = $schedDep + $delayS;        // becsult indulas
            $stus[] = Pb::stopTimeUpdate($i + 1, 'STOP'.($i + 1), null, $estDep, $schedDep);
        }
        $this->insertRaw(BkkFetcher::FEED_TRIP_UPDATES, $ts, Pb::feed($ts, [
            Pb::tripUpdate('e-'.$tripId.'-'.$ts, [$tripId, null, 0, date('Ymd', $ts)], $stus, $ts, 'VEH-'.$tripId),
        ]));
    }

    public function test_delays_outside_the_window_are_dropped(): void
    {
        // -5 perc es +3 ora kozott fogadunk el kesest; azon kivul hibas adat
        $est = $this->feedTs + 300; // a parser csak a kozeli becsleseket tartja meg
        $stus = [];
        foreach ([-300, 10800, -301, 10801, 73750] as $i => $delayS) {
            $stus[] = Pb::stopTimeUpdate($i + 1, 'STOP'.($i + 1), null, $est, $est - $delayS);
        }
        $this->insertRaw(BkkFetcher::FEED_TRIP_UPDATES, $this->feedTs, Pb::feed($this->feedTs, [
            Pb::tripUpdate('e', ['T1', null, 0, date('Ymd', $this->feedTs)], $stus, $this->feedTs, 'VEH'),
        ]));
        app(FeedParser::class)->parsePending();

        $obs = app(MetricsBuilder::class)->depDelayObservations($this->nap);

        $this->assertEqualsCanonicalizing([-300.0, 10800.0], array_column($obs, 'keses_mp'));
    }

    /** Minden budapesti ora pontosan egyszer szamit, oraatallitaskor is. */
    #[TestWith(['2026-12-01', 24, 1])]
    #[TestWith(['2026-10-25', 24, 2])]
    #[TestWith(['2027-03-28', 23, 0])]
    public function test_hourly_rows_cover_the_whole_local_day(string $nap, int $orak, int $ketorai): void
    {
        $start = Carbon::parse($nap, 'Europe/Budapest');
        $end = $start->copy()->addDay();
        for ($t = $start->copy()->subHour(); $t < $end->copy()->addHour(); $t = $t->copy()->addHour()) {
            $ts = $t->getTimestamp() + 1800;
            $observed = Carbon::createFromTimestampUTC($ts)->format('Y-m-d H:i:s');
            $rawId = $this->insertRaw(BkkFetcher::FEED_TRIP_UPDATES, $ts, '');
            DB::table('kfg_rt_trip_update')->insert([
                'raw_id' => $rawId, 'entity_id' => 'e', 'trip_id' => 'T1', 'route_id' => 'R46',
                'trip_start_date' => str_replace('-', '', $nap), 'observed_at' => $observed,
            ]);
            DB::table('kfg_rt_stop_time_update')->insert([
                'raw_id' => $rawId, 'trip_id' => 'T1', 'stop_sequence' => 1, 'stop_id' => 'STOP1',
                'departure_time' => $ts + 60, 'sched_departure_time' => $ts, 'observed_at' => $observed,
            ]);
        }

        app(MetricsBuilder::class)->buildRouteHourly($nap, 0);
        app(MetricsBuilder::class)->buildStopDay($nap, 0);

        $perHour = DB::table('kfg_agg_route_hour')->where('nap', $nap)->pluck('obs_count', 'ora');
        $this->assertCount($orak, $perHour);
        $this->assertSame($ketorai, (int) ($perHour[2] ?? 0));
        $this->assertSame((int) $start->diffInHours($end), (int) $perHour->sum());
        $this->assertSame((int) $perHour->sum(), (int) DB::table('kfg_agg_stop_day')->where('nap', $nap)->value('obs_count'));
    }

    /** Ha az ujraepites megszakad, a korabbi oras sorok megmaradnak. */
    public function test_a_failed_rebuild_keeps_the_previous_rows(): void
    {
        $this->feedWithDelays('T1', [60, 120]);
        app(FeedParser::class)->parsePending();
        app(MetricsBuilder::class)->buildRouteHourly($this->nap, 0);
        $elotte = DB::table('kfg_agg_route_hour')->get()->toArray();
        $this->assertNotEmpty($elotte);

        DB::statement("create trigger hiba before insert on kfg_agg_route_hour begin select raise(abort, 'teszt'); end");
        try {
            app(MetricsBuilder::class)->buildRouteHourly($this->nap, 0);
            $this->fail('Az ujraepitesnek hibaznia kellett volna.');
        } catch (QueryException) {
        }

        $this->assertEquals($elotte, DB::table('kfg_agg_route_hour')->get()->toArray());
    }

    /** A szolgaltatasi nap kezdete del minusz 12 ora; oraatallitaskor ez nem ejfel. */
    #[TestWith(['20261201', '2026-12-01 07:00:00'])]
    #[TestWith(['20261025', '2026-10-25 07:00:00'])]
    #[TestWith(['20270328', '2027-03-28 06:00:00'])]
    public function test_static_departure_on_clock_change_days(string $startDate, string $utc): void
    {
        $sched = Carbon::parse($utc, 'UTC')->getTimestamp(); // 08:00 budapesti ido
        $rawId = $this->insertRaw(BkkFetcher::FEED_TRIP_UPDATES, $sched, '');
        $observed = Carbon::createFromTimestampUTC($sched)->format('Y-m-d H:i:s');
        DB::table('kfg_trip_map')->insert([
            'rt_trip_id' => 'T1', 'route_id' => 'R46', 'static_trip_id' => 'T1', 'mapped_at' => $observed,
        ]);
        DB::table('kfg_rt_trip_update')->insert([
            'raw_id' => $rawId, 'entity_id' => 'e', 'trip_id' => 'T1', 'route_id' => 'R46',
            'trip_start_date' => $startDate, 'observed_at' => $observed,
        ]);
        DB::table('kfg_rt_stop_time_update')->insert([
            'raw_id' => $rawId, 'trip_id' => 'T1', 'stop_sequence' => 1, 'stop_id' => 'STOP1',
            'departure_time' => $sched + 60, 'observed_at' => $observed,
        ]);

        $obs = app(MetricsBuilder::class)->depDelayObservations(substr($utc, 0, 10));

        $this->assertSame([60.0], array_column($obs, 'keses_mp'));
    }

    public function test_median_p90_pct_gt5(): void
    {
        // 10 megfigyeles: 0,10,20,...,90 mp keses (mind a maiba esik)
        $this->feedWithDelays('T1', [0, 10, 20, 30, 40, 50, 60, 70, 80, 90]);
        app(FeedParser::class)->parsePending();

        $m = app(MetricsBuilder::class);
        $m->buildRouteHourly($this->nap);

        $rows = DB::table('kfg_agg_route_hour')->where('route_id', 'R46')->get();
        $this->assertNotEmpty($rows);

        $total = $rows->sum('obs_count');
        $this->assertSame(10, $total);

        // A (folytonos) median 45 mp, a >300 mp arany 0
        $med = $rows->sum(fn ($r) => $r->median_dep_delay * $r->obs_count) / $total;
        $this->assertEqualsWithDelta(45.0, $med, 5.0); // orankenti bontas miatt kozelito
    }

    public function test_pct_gt5_counts_only_above_300s(): void
    {
        // 4 megfigyeles: 100, 400, 500, 600 -> 75% > 300
        $this->feedWithDelays('T1', [100, 400, 500, 600]);
        app(FeedParser::class)->parsePending();

        app(MetricsBuilder::class)->buildRouteHourly($this->nap);

        $row = DB::table('kfg_agg_route_hour')->where('route_id', 'R46')->first();
        $this->assertSame(75.0, (float) $row->pct_dep_gt5);
    }

    public function test_reliability_score_formula(): void
    {
        $m = app(MetricsBuilder::class);
        // Kesz agg sor: atlag 300 mp, 20% > 5 perc
        DB::table('kfg_agg_route_hour')->insert([
            'route_id' => 'R46', 'nap' => $this->nap, 'ora' => 10,
            'obs_count' => 10, 'tu_count' => 1,
            'median_dep_delay' => 300, 'p90_dep_delay' => 500,
            'avg_dep_delay' => 300, 'pct_dep_gt5' => 20,
        ]);

        // 100 - min(300,600)/600*50 - 20/100*50 = 100 - 25 - 10 = 65
        $this->assertSame(65.0, $m->reliabilityScore('R46', $this->nap));
        // adat nelkul: null
        $this->assertNull($m->reliabilityScore('R46', '1999-01-01'));
    }

    public function test_missing_trips_counts(): void
    {
        // Tervezett: T1 es T2 a 8. oraban. Megfigyelt: csak T1.
        $this->feedWithDelays('T1', [10]);
        app(FeedParser::class)->parsePending();

        app(MetricsBuilder::class)->buildMissingTrips($this->nap);

        $rows = DB::table('kfg_agg_missing')->where('route_id', 'R46')->get();
        $tervezettOra = $rows->firstWhere('ora', 8);
        $this->assertNotNull($tervezettOra);
        $this->assertSame(2, $tervezettOra->scheduled_trips);
        $this->assertSame(0, $tervezettOra->observed_trips);  // a T1 megfigyeles a mostani oraba esik
        $this->assertSame(2, $tervezettOra->missing_trips);

        // a tobbletjarat nem "hianyzik" (nincs negativ)
        $mostaniOra = (int) now('UTC')->setTimezone('Europe/Budapest')->format('H');
        $mostani = $rows->firstWhere('ora', $mostaniOra);
        $this->assertNotNull($mostani);
        $this->assertSame(1, $mostani->observed_trips);
        $this->assertSame(0, $mostani->missing_trips);
    }

    public function test_headway_cv_and_extra_wait(): void
    {
        // Egy megalloba 4 jarmu erkezik: 10:00, 10:04, 10:08, 10:12 -> headway 240,240,240 (CV=0)
        $base = Carbon::parse($this->nap.' 10:00', 'Europe/Budapest')->utc()->getTimestamp();
        foreach ([0, 1, 2, 3] as $i) {
            $ts = $base + $i * 240;
            $payload = Pb::feed($ts, [
                Pb::vehiclePosition('e'.$i, 'VEH'.$i, 47.5, 19.05, 1, 'STOP1', ['T1', null, 0], $ts),
            ]);
            $this->insertRaw(BkkFetcher::FEED_VEHICLE_POSITIONS, $ts, $payload);
        }
        app(FeedParser::class)->parsePending();

        app(MetricsBuilder::class)->buildHeadway($this->nap);

        $row = DB::table('kfg_agg_headway')->where('route_id', 'R46')->first();
        $this->assertNotNull($row);
        $this->assertEqualsWithDelta(240.0, $row->headway_avg_s, 0.1);
        $this->assertEqualsWithDelta(0.0, (float) $row->cv, 0.001);   // szabalyos kovetes
        $this->assertEqualsWithDelta(0.0, (float) $row->extra_wait_s, 0.001);
        $this->assertSame(3, $row->events_count);
    }

    public function test_forecast_accuracy_pairs(): void
    {
        // Esemeny: jarmu STOPPED_AT a STOP1-ben 10:00-kor (VP).
        // Becsles: TU-ben a becsult indulas 10:00:30, a becsles 9:54-kor keszult
        // (5+ perccel az esemeny elott -> oszinte). |hiba| = 30 mp.
        $eventTs = Carbon::parse($this->nap.' 10:00', 'Europe/Budapest')->utc()->getTimestamp();
        $estTs = $eventTs - 360;

        $this->insertRaw(BkkFetcher::FEED_VEHICLE_POSITIONS, $eventTs, Pb::feed($eventTs, [
            Pb::vehiclePosition('ev1', 'VEH1', 47.5, 19.05, 1, 'STOP1', ['T1', null, 0], $eventTs),
        ]));
        $this->insertRaw(BkkFetcher::FEED_TRIP_UPDATES, $estTs, Pb::feed($estTs, [
            Pb::tripUpdate('et1', ['T1', null, 0, date('Ymd', $estTs)], [
                Pb::stopTimeUpdate(1, 'STOP1', null, $eventTs + 30),
            ], $estTs, 'VEH1'),
        ]));
        app(FeedParser::class)->parsePending();

        app(MetricsBuilder::class)->buildForecast($this->nap);

        $row = DB::table('kfg_agg_forecast')->where('route_id', 'R46')->first();
        $this->assertNotNull($row);
        $this->assertEqualsWithDelta(30.0, $row->med_abs_err_s, 0.1);
        $this->assertSame(100.0, (float) $row->within_1min_pct);
        $this->assertSame(1, $row->obs_count);
    }

    public function test_forecast_drops_dishonest_estimates(): void
    {
        // A becsles CSAK 1 perccel az esemeny elott keszult -> nem oszinte, nem parosul
        $eventTs = Carbon::parse($this->nap.' 10:00', 'Europe/Budapest')->utc()->getTimestamp();
        $estTs = $eventTs - 60;

        $this->insertRaw(BkkFetcher::FEED_VEHICLE_POSITIONS, $eventTs, Pb::feed($eventTs, [
            Pb::vehiclePosition('ev1', 'VEH1', 47.5, 19.05, 1, 'STOP1', ['T1', null, 0], $eventTs),
        ]));
        $this->insertRaw(BkkFetcher::FEED_TRIP_UPDATES, $estTs, Pb::feed($estTs, [
            Pb::tripUpdate('et1', ['T1', null, 0, date('Ymd', $estTs)], [
                Pb::stopTimeUpdate(1, 'STOP1', null, $eventTs + 30),
            ], $estTs, 'VEH1'),
        ]));
        app(FeedParser::class)->parsePending();

        app(MetricsBuilder::class)->buildForecast($this->nap);

        $this->assertSame(0, DB::table('kfg_agg_forecast')->count());
    }

    public function test_build_route_day_aggregates_hours(): void
    {
        DB::table('kfg_agg_route_hour')->insert([
            ['route_id' => 'R46', 'nap' => $this->nap, 'ora' => 8, 'obs_count' => 10, 'tu_count' => 2, 'median_dep_delay' => 100, 'p90_dep_delay' => 200, 'avg_dep_delay' => 100, 'pct_dep_gt5' => 10],
            ['route_id' => 'R46', 'nap' => $this->nap, 'ora' => 9, 'obs_count' => 10, 'tu_count' => 2, 'median_dep_delay' => 300, 'p90_dep_delay' => 400, 'avg_dep_delay' => 300, 'pct_dep_gt5' => 30],
        ]);

        $m = app(MetricsBuilder::class);
        $m->buildRouteDay($this->nap);

        $row = DB::table('kfg_agg_route_day')->where('route_id', 'R46')->sole();
        $this->assertSame(20, $row->obs_count);
        $this->assertEqualsWithDelta(200.0, $row->median_delay_s, 0.1); // a ket orai median medianja
        $this->assertEqualsWithDelta(20.0, $row->pct_gt5, 0.1);
        $this->assertNotNull($row->score);
    }

    public function test_purge_retention(): void
    {
        // Regi sorok torlodnek, frissek megmaradnak
        $regi = now()->utc()->subHours(50)->format('Y-m-d H:i:s');
        $friss = now()->utc()->format('Y-m-d H:i:s');
        DB::table('kfg_rt_trip_update')->insert([
            ['raw_id' => $this->insertRaw(BkkFetcher::FEED_TRIP_UPDATES, $this->feedTs, Pb::feed($this->feedTs, [])), 'trip_id' => 'OLD', 'observed_at' => $regi],
            ['raw_id' => $this->insertRaw(BkkFetcher::FEED_TRIP_UPDATES, $this->feedTs + 1, Pb::feed($this->feedTs + 1, [])), 'trip_id' => 'NEW', 'observed_at' => $friss],
        ]);

        app(MetricsBuilder::class)->purgeOldData();

        $this->assertSame(['NEW'], DB::table('kfg_rt_trip_update')->pluck('trip_id')->all());
    }

    public function test_build_scheduled_populates_table(): void
    {
        app(MetricsBuilder::class)->buildScheduled($this->nap);

        $row = DB::table('kfg_agg_scheduled')->where('route_id', 'R46')->sole();
        $this->assertSame(8, $row->ora);
        $this->assertSame(2, $row->scheduled_trips); // T1 + T2 a seedben
    }

    public function test_missing_uses_scheduled_table(): void
    {
        // A scheduled-t kulon epitjuk, utana a missing ebbol dolgozik
        app(MetricsBuilder::class)->buildScheduled($this->nap);
        DB::table('kfg_agg_scheduled')->where('route_id', 'R46')->update(['scheduled_trips' => 5]);

        app(MetricsBuilder::class)->buildMissingTrips($this->nap);

        $row = DB::table('kfg_agg_missing')->where('route_id', 'R46')->where('ora', 8)->sole();
        $this->assertSame(5, $row->scheduled_trips);
    }

    public function test_incremental_missing_keeps_older_hours(): void
    {
        app(MetricsBuilder::class)->buildScheduled($this->nap);
        // Regebbi ora manualis sorral (az orankenti ablakon kivul esik)
        DB::table('kfg_agg_missing')->insert([
            'route_id' => 'R46', 'nap' => $this->nap, 'ora' => 1,
            'scheduled_trips' => 3, 'observed_trips' => 1, 'missing_trips' => 2, 'obs_count' => 1,
        ]);

        // mostani orai megfigyeles, hogy az ablakban legyen epitendo sor
        $this->feedWithDelays('T1', [10]);
        app(FeedParser::class)->parsePending();

        app(MetricsBuilder::class)->buildMissingTrips($this->nap, hours: 2);

        // az ora=1 sor megmaradt (az ablakon kivul esik)
        $this->assertNotNull(DB::table('kfg_agg_missing')->where('route_id', 'R46')->where('ora', 1)->first());
        // a mostani ora ujra lett epitve (a megfigyeles ide esik)
        $mostaniOra = (int) now('UTC')->setTimezone('Europe/Budapest')->format('H');
        $mostani = DB::table('kfg_agg_missing')->where('route_id', 'R46')->where('ora', $mostaniOra)->first();
        $this->assertNotNull($mostani);
        $this->assertSame(1, $mostani->observed_trips);
    }

    public function test_purge_stu_26h_and_raw_49h(): void
    {
        $mostaniOra = now('UTC');
        // STU: 30 oras torlodik, 20 oras megmarad
        $rawId = $this->insertRaw(BkkFetcher::FEED_TRIP_UPDATES, $this->feedTs, Pb::feed($this->feedTs, []));
        DB::table('kfg_rt_stop_time_update')->insert([
            ['raw_id' => $rawId, 'trip_id' => 'OLD30', 'observed_at' => $mostaniOra->copy()->subHours(30)->format('Y-m-d H:i:s')],
            ['raw_id' => $rawId, 'trip_id' => 'NEW20', 'observed_at' => $mostaniOra->copy()->subHours(20)->format('Y-m-d H:i:s')],
        ]);

        // raw: 50 oras torlodik, de a kfg_gtfs_load-ban szereplo megmarad
        $rawRegi = $this->insertRaw(BkkFetcher::FEED_TRIP_UPDATES, $this->feedTs + 2, Pb::feed($this->feedTs + 2, []));
        $rawNaplos = $this->insertRaw(BkkFetcher::FEED_TRIP_UPDATES, $this->feedTs + 3, Pb::feed($this->feedTs + 3, []));
        DB::table('kfg_rt_raw')->where('raw_id', $rawRegi)->update(['fetched_at' => $mostaniOra->copy()->subHours(50)->format('Y-m-d H:i:s')]);
        DB::table('kfg_rt_raw')->where('raw_id', $rawNaplos)->update(['fetched_at' => $mostaniOra->copy()->subHours(50)->format('Y-m-d H:i:s')]);
        DB::table('kfg_gtfs_load')->insert(['raw_id' => $rawNaplos, 'loaded_at' => $mostaniOra->format('Y-m-d H:i:s')]);

        app(MetricsBuilder::class)->purgeOldData();

        $this->assertSame(['NEW20'], DB::table('kfg_rt_stop_time_update')->pluck('trip_id')->all());
        $rawMegvan = DB::table('kfg_rt_raw')->pluck('raw_id')->all();
        $this->assertNotContains($rawRegi, $rawMegvan);
        $this->assertContains($rawNaplos, $rawMegvan);
    }
}
