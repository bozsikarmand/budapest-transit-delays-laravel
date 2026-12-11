<?php

namespace Tests\Feature;

use App\Services\Kfg\MetricsBuilder;
use App\Services\Kfg\ReportQueries;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Az uj bovitesek tesztjei: headway-elorejelzes (CV-trend), megalloszintu
 * elorejelzes (intervallum a FUTAR-hibabol), zavarok ok-elemzese.
 */
class PredictionAndImpactTest extends TestCase
{
    use RefreshDatabase;

    private string $nap;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();

        DB::table('kfg_st_route')->insert(['route_id' => 'R46', 'route_short_name' => '4-6', 'route_type' => 0]);
        DB::table('kfg_chosen_route')->where('route_short_name', '4-6')->update(['route_id' => 'R46']);

        // rogzitett napkozbeni ido: ejfel koruli futasnal az "elozo ora" mas napra esne
        Carbon::setTestNow(Carbon::now('Europe/Budapest')->setTime(12, 0)->utc());
        $this->nap = now('UTC')->setTimezone('Europe/Budapest')->toDateString();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function insertHeadwaySlot(string $slotUtc, float $cv, float $avgH = 120): void
    {
        DB::table('kfg_agg_headway')->insertOrIgnore([
            'route_id' => 'R46',
            'nap' => $this->nap,
            'slot' => $slotUtc,
            'direction_id' => 0,
            'headway_avg_s' => $avgH,
            'headway_stddev_s' => $cv * $avgH,
            'cv' => $cv,
            'extra_wait_s' => $avgH / 2 * $cv ** 2,
            'events_count' => 10,
        ]);
    }

    public function test_lin_fit(): void
    {
        // pontos egyenes: y = 2x + 1
        [$slope, $intercept] = MetricsBuilder::linFit([0, 1, 2, 3], [1, 3, 5, 7]);
        $this->assertEqualsWithDelta(2.0, $slope, 1e-9);
        $this->assertEqualsWithDelta(1.0, $intercept, 1e-9);

        // fuggoleges (minden x azonos) -> meredekseg 0, atlag metszes
        [$slope, $intercept] = MetricsBuilder::linFit([5, 5, 5], [2, 4, 6]);
        $this->assertEqualsWithDelta(0.0, $slope, 1e-9);
        $this->assertEqualsWithDelta(4.0, $intercept, 1e-9);
    }

    public function test_headway_prediction_extrapolates_cv_trend(): void
    {
        $now = now('UTC');
        // emelkedo CV-trend az utolso 4 ablakban: 0.10, 0.20, 0.30, 0.40
        foreach ([0.10, 0.20, 0.30, 0.40] as $i => $cv) {
            $this->insertHeadwaySlot($now->copy()->subMinutes(15 * (4 - $i))->format('Y-m-d H:i:s'), $cv);
        }

        app(MetricsBuilder::class)->buildHeadwayPrediction($this->nap);

        $rows = DB::table('kfg_pred_headway')->orderBy('pred_slot')->get();
        $this->assertCount(2, $rows);
        // a trend folytatasa: 0.50, 0.60 (x = 4, 5)
        $this->assertEqualsWithDelta(0.5, (float) $rows[0]->vart_cv, 0.01);
        $this->assertEqualsWithDelta(0.6, (float) $rows[1]->vart_cv, 0.01);
        // plusz varakozas = (H/2)*cv^2, H = 120 mp
        $this->assertEqualsWithDelta(60 * 0.25, (float) $rows[0]->vart_extra_wait_s, 0.5);
        $this->assertSame(4, $rows[0]->slots_used);

        // a pred_slot az utolso meglevo ablak + 15 perc (a valos build
        // 15 perchez igazitott ablakokkal dolgozik)
        $lastSlot = $now->copy()->subMinutes(15);
        $this->assertSame(
            $lastSlot->copy()->addMinutes(15)->format('Y-m-d H:i:s'),
            Carbon::parse($rows[0]->pred_slot, 'UTC')->format('Y-m-d H:i:s')
        );
    }

    public function test_headway_prediction_requires_min_three_slots(): void
    {
        $now = now('UTC');
        $this->insertHeadwaySlot($now->copy()->subMinutes(15)->format('Y-m-d H:i:s'), 0.3);
        $this->insertHeadwaySlot($now->copy()->subMinutes(30)->format('Y-m-d H:i:s'), 0.4);

        app(MetricsBuilder::class)->buildHeadwayPrediction($this->nap);
        $this->assertSame(0, DB::table('kfg_pred_headway')->count());
    }

    public function test_headway_prediction_clamps_negative_cv(): void
    {
        $now = now('UTC');
        // csokkeno trend, amely negativba futna: 0.50, 0.20, 0.10 -> cv >= 0
        foreach ([0.50, 0.20, 0.10] as $i => $cv) {
            $this->insertHeadwaySlot($now->copy()->subMinutes(15 * (3 - $i))->format('Y-m-d H:i:s'), $cv);
        }

        app(MetricsBuilder::class)->buildHeadwayPrediction($this->nap);
        foreach (DB::table('kfg_pred_headway')->pluck('vart_cv') as $cv) {
            $this->assertGreaterThanOrEqual(0.0, (float) $cv);
        }
    }

    public function test_stop_prediction_uses_weighted_average_and_forecast_error(): void
    {
        // 10:00 ora, elorejelzes 11-re; ora 10 a "jelenlegi", ora 9 az elozo
        $ora = (int) now('UTC')->setTimezone('Europe/Budapest')->format('H');

        DB::table('kfg_agg_stop_hour')->insert([
            ['route_id' => 'R46', 'nap' => $this->nap, 'ora' => $ora - 1, 'stop_id' => 'STOP_A',
                'obs_count' => 10, 'avg_keses_s' => 120, 'median_keses_s' => 120, 'p90_keses_s' => 200, 'pct_gt5' => 10],
            ['route_id' => 'R46', 'nap' => $this->nap, 'ora' => $ora, 'stop_id' => 'STOP_A',
                'obs_count' => 20, 'avg_keses_s' => 240, 'median_keses_s' => 240, 'p90_keses_s' => 400, 'pct_gt5' => 30],
        ]);

        // FUTAR-becslesi hiba: 60 mp -> az intervallum +-60 mp
        DB::table('kfg_agg_forecast')->insert([
            ['route_id' => 'R46', 'nap' => $this->nap, 'ora' => $ora,
                'med_abs_err_s' => 60, 'avg_abs_err_s' => 70, 'within_1min_pct' => 80, 'obs_count' => 50],
        ]);

        app(MetricsBuilder::class)->buildStopPrediction($this->nap, $ora);

        $row = DB::table('kfg_pred_stop')->where('stop_id', 'STOP_A')->first();
        $this->assertNotNull($row);
        $this->assertSame($ora + 1, (int) $row->pred_ora);
        // sulyozott atlag: (120*10 + 240*20) / 30 = 200 mp
        $this->assertEqualsWithDelta(200.0, (float) $row->vart_keses_s, 0.1);
        $this->assertEqualsWithDelta(140.0, (float) $row->also_s, 0.1);
        $this->assertEqualsWithDelta(260.0, (float) $row->felso_s, 0.1);
        $this->assertSame(30, (int) $row->obs_count);
    }

    public function test_stop_prediction_skips_low_observation_stops(): void
    {
        $ora = (int) now('UTC')->setTimezone('Europe/Budapest')->format('H');
        DB::table('kfg_agg_stop_hour')->insert([
            ['route_id' => 'R46', 'nap' => $this->nap, 'ora' => $ora, 'stop_id' => 'STOP_B',
                'obs_count' => 2, 'avg_keses_s' => 500, 'median_keses_s' => 500, 'p90_keses_s' => 900, 'pct_gt5' => 90],
        ]);

        app(MetricsBuilder::class)->buildStopPrediction($this->nap, $ora);
        $this->assertSame(0, DB::table('kfg_pred_stop')->count());
    }

    public function test_alert_impact_compares_alert_hour_with_baseline(): void
    {
        $ora = (int) now('UTC')->setTimezone('Europe/Budapest')->format('H');

        // A zavaros ora ma: >5 perc arany 40%
        DB::table('kfg_agg_route_hour')->insert([
            ['route_id' => 'R46', 'nap' => $this->nap, 'ora' => $ora,
                'obs_count' => 100, 'tu_count' => 5, 'median_dep_delay' => 400,
                'p90_dep_delay' => 700, 'avg_dep_delay' => 420, 'pct_dep_gt5' => 40.0],
        ]);
        // Az adott ora atlaga tegnap: 10% -> az elteres 30 pont
        $tegnap = Carbon::parse($this->nap)->subDay()->toDateString();
        DB::table('kfg_agg_route_hour')->insert([
            ['route_id' => 'R46', 'nap' => $tegnap, 'ora' => $ora,
                'obs_count' => 100, 'tu_count' => 5, 'median_dep_delay' => 100,
                'p90_dep_delay' => 200, 'avg_dep_delay' => 110, 'pct_dep_gt5' => 10.0],
        ]);

        // Egy ma elo BKK zavar, ami erinti a R46-ost
        DB::table('kfg_rt_raw')->insert([
            'feed_type' => 'ALERTS', 'fetched_at' => now('UTC')->format('Y-m-d H:i:s'),
            'feed_timestamp' => now('UTC')->getTimestamp(), 'http_status' => 200,
            'payload_bytes' => 100, 'payload' => null, 'parse_status' => 'OK',
            'entities_count' => 1, 'skipped_count' => 0, 'parsed_at' => now('UTC'),
        ]);
        $rawId = DB::table('kfg_rt_raw')->value('raw_id');
        $alertRowId = DB::table('kfg_rt_alert')->insertGetId([
            'raw_id' => $rawId, 'alert_id' => 'alert-1', 'cause' => 1, 'effect' => 5,
            'header_text' => 'Forgalmi zavar a 4-6 vonalon', 'description_text' => null,
            'observed_at' => now('UTC')->format('Y-m-d H:i:s'),
        ]);
        DB::table('kfg_rt_alert_entity')->insert([
            'raw_id' => $rawId, 'alert_row_id' => $alertRowId,
            'route_id' => 'R46', 'affects_chosen' => true,
        ]);

        app(MetricsBuilder::class)->buildAlertImpact($this->nap);

        $row = DB::table('kfg_alert_impact')->first();
        $this->assertNotNull($row);
        $this->assertSame('R46', $row->route_id);
        $this->assertEqualsWithDelta(40.0, (float) $row->pct_gt5_zavaros_ora, 0.1);
        $this->assertEqualsWithDelta(10.0, (float) $row->pct_gt5_atlag, 0.1);
        $this->assertEqualsWithDelta(30.0, (float) $row->kulonbseg_pct, 0.1);

        // idempotens: ujrafuttatas nem duplikal
        app(MetricsBuilder::class)->buildAlertImpact($this->nap);
        $this->assertSame(1, DB::table('kfg_alert_impact')->count());
    }

    public function test_report_queries_read_the_new_tables(): void
    {
        $q = app(ReportQueries::class);
        $now = now('UTC');

        $this->insertHeadwaySlot($now->copy()->subMinutes(45)->format('Y-m-d H:i:s'), 0.2);
        $this->insertHeadwaySlot($now->copy()->subMinutes(30)->format('Y-m-d H:i:s'), 0.3);
        $this->insertHeadwaySlot($now->copy()->subMinutes(15)->format('Y-m-d H:i:s'), 0.4);
        app(MetricsBuilder::class)->buildHeadwayPrediction($this->nap);

        DB::table('kfg_st_stop')->insert(['stop_id' => 'STOP_A', 'stop_name' => 'Fő utca']);
        $ora = (int) now('UTC')->setTimezone('Europe/Budapest')->format('H');
        DB::table('kfg_agg_stop_hour')->insert([
            ['route_id' => 'R46', 'nap' => $this->nap, 'ora' => $ora, 'stop_id' => 'STOP_A',
                'obs_count' => 10, 'avg_keses_s' => 180, 'median_keses_s' => 180, 'p90_keses_s' => 300, 'pct_gt5' => 20],
        ]);
        app(MetricsBuilder::class)->buildStopPrediction($this->nap, $ora);

        $headwayPred = $q->routeHeadwayPrediction('R46');
        $this->assertCount(2, $headwayPred);
        $this->assertMatchesRegularExpression('/^\d{2}:\d{2}$/', $headwayPred[0]->ablak);
        $this->assertNotNull($headwayPred[0]->vart_cv);

        $stopPred = $q->routeStopPrediction('R46');
        $this->assertCount(1, $stopPred);
        $this->assertSame('Fő utca', $stopPred[0]->megallo);
        $this->assertEqualsWithDelta(3.0, (float) $stopPred[0]->vart_keses_perc, 0.1);
        $this->assertLessThan((float) $stopPred[0]->felso_perc, (float) $stopPred[0]->vart_keses_perc);
    }

    public function test_predictions_show_only_the_newest_forecast(): void
    {
        DB::table('kfg_pred_next')->delete();
        $tegnap = Carbon::parse($this->nap)->subDay()->toDateString();
        $row = fn (string $nap, int $ora, float $score) => [
            'route_id' => 'R46', 'pred_nap' => $nap, 'pred_ora' => $ora,
            'pred_score' => $score, 'days_used' => 1, 'computed_at' => now()->utc(),
        ];
        DB::table('kfg_pred_next')->insert([
            $row($tegnap, 13, 50.0),
            $row($this->nap, 12, 60.0),
            $row($this->nap, 13, 70.0),
        ]);

        $rows = app(ReportQueries::class)->predictions();

        $this->assertCount(1, $rows);
        $this->assertEquals(70.0, $rows[0]->vart_pontszam);
    }
}
