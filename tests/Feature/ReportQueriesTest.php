<?php

namespace Tests\Feature;

use App\Services\Kfg\BkkFetcher;
use App\Services\Kfg\ReportQueries;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ReportQueriesTest extends TestCase
{
    use RefreshDatabase;

    /**
     * A megfigyelesek budapesti orankent: kulonbozo jarmuvek, kulonbozo jaratok es
     * TU-sorok. Oraatallitaskor ket UTC-ora (00 es 01) ugyanaz a budapesti 02 ora.
     */
    public function test_quality_obs_hourly_counts_by_budapest_hour(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-10-25 12:00:00', 'UTC'));
        $sorok = [
            ['2026-10-23 11:59:59', 'REGI'], // 48 oran tul
            ['2026-10-25 00:10:00', 'A'],
            ['2026-10-25 00:20:00', 'A'],
            ['2026-10-25 01:10:00', 'A'],
            ['2026-10-25 01:20:00', 'B'],
            ['2026-10-25 02:00:00', 'A'],
        ];
        foreach ($sorok as $i => [$mikor, $id]) {
            $rawId = DB::table('kfg_rt_raw')->insertGetId([
                'feed_type' => BkkFetcher::FEED_TRIP_UPDATES, 'feed_timestamp' => $i, 'fetched_at' => $mikor,
            ], 'raw_id');
            DB::table('kfg_rt_vehicle_position')->insert([
                'raw_id' => $rawId, 'entity_id' => "v$i", 'vehicle_id' => $id, 'observed_at' => $mikor,
            ]);
            DB::table('kfg_rt_trip_update')->insert([
                'raw_id' => $rawId, 'entity_id' => "t$i", 'trip_id' => $id, 'route_id' => 'R', 'observed_at' => $mikor,
            ]);
        }

        $kapott = array_map(
            fn ($r) => [$r->ora, $r->tipus, $r->darab],
            app(ReportQueries::class)->qualityObsHourly(),
        );

        $this->assertSame([
            ['2026-10-25 03:00', 'JARAT', 1],
            ['2026-10-25 03:00', 'JARMU', 1],
            ['2026-10-25 03:00', 'TU_SOR', 1],
            ['2026-10-25 02:00', 'JARAT', 2],
            ['2026-10-25 02:00', 'JARMU', 2],
            ['2026-10-25 02:00', 'TU_SOR', 4],
        ], $kapott);
    }
}
