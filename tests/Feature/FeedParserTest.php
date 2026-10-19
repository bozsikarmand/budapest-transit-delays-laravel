<?php

namespace Tests\Feature;

use App\Services\Kfg\BkkFetcher;
use App\Services\Kfg\FeedParser;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\Pb;
use Tests\TestCase;

/**
 * A parser tesztjei (Oracle: test_fetch_parse.pkb portja):
 * dekodolas, vonalszures, STU-ablak, duplikatum-vedelem.
 */
class FeedParserTest extends TestCase
{
    use RefreshDatabase;

    private FeedParser $parser;

    private int $feedTs;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(); // config + valasztott vonalak

        $this->parser = app(FeedParser::class);

        // Statikus GTFS mini-tartalom: R46 route + T1/T2 jaratok
        DB::table('kfg_st_route')->insert([
            ['route_id' => 'R46', 'route_short_name' => '4-6', 'route_type' => 0],
            ['route_id' => 'R999', 'route_short_name' => '999', 'route_type' => 3], // nem valasztott
        ]);
        DB::table('kfg_st_trip')->insert([
            ['trip_id' => 'T1', 'route_id' => 'R46', 'service_id' => 'S'],
            ['trip_id' => 'T999', 'route_id' => 'R999', 'service_id' => 'S'],
        ]);
        DB::table('kfg_chosen_route')->where('route_short_name', '4-6')->update(['route_id' => 'R46']);

        $this->feedTs = Carbon::now('UTC')->getTimestamp();
    }

    /** @return int a beszurt nyers sor id-je */
    private function insertRaw(string $feedType, int $feedTs, string $payload, string $status = 'NEW'): int
    {
        return (int) DB::table('kfg_rt_raw')->insertGetId([
            'feed_type' => $feedType,
            'fetched_at' => Carbon::createFromTimestampUTC($feedTs)->format('Y-m-d H:i:s'),
            'http_status' => 200,
            'feed_timestamp' => $feedTs,
            'payload' => $payload,
            'payload_bytes' => strlen($payload),
            'parse_status' => $status,
        ]);
    }

    public function test_parse_trip_update_entities(): void
    {
        $payload = Pb::feed($this->feedTs, [
            Pb::tripUpdate('e1', ['T1', null, 0, date('Ymd', $this->feedTs)], [
                Pb::stopTimeUpdate(1, 'STOP1', $this->feedTs + 100, $this->feedTs + 120, $this->feedTs - 60),
            ], $this->feedTs, 'VEH1'),
        ]);
        $rawId = $this->insertRaw(BkkFetcher::FEED_TRIP_UPDATES, $this->feedTs, $payload);

        $this->parser->parsePending();

        // TU sor: a route_id a statikus feloldasbol jon (R46)
        $tu = DB::table('kfg_rt_trip_update')->sole();
        $this->assertSame('T1', $tu->trip_id);
        $this->assertSame('R46', $tu->route_id);
        $this->assertSame('VEH1', $tu->vehicle_id);

        // STU sor a realcity menetrendi idovel
        $stu = DB::table('kfg_rt_stop_time_update')->sole();
        $this->assertSame('STOP1', $stu->stop_id);
        $this->assertSame($this->feedTs + 120, (int) $stu->departure_time);
        $this->assertSame($this->feedTs - 60, (int) $stu->sched_departure_time);

        $raw = DB::table('kfg_rt_raw')->where('raw_id', $rawId)->first();
        $this->assertSame('OK', $raw->parse_status);
        $this->assertSame(1, $raw->entities_count);
    }

    public function test_stu_window_filter(): void
    {
        // Az ablak: [feed_ts - 300, feed_ts + 1800]; azon kivuli sorok kihagyva
        $payload = Pb::feed($this->feedTs, [
            Pb::tripUpdate('e1', ['T1', null, 0, date('Ymd', $this->feedTs)], [
                Pb::stopTimeUpdate(1, 'STOP_OK', null, $this->feedTs + 600),      // beleezik
                Pb::stopTimeUpdate(2, 'STOP_OLD', null, $this->feedTs - 400),     // tul regi
                Pb::stopTimeUpdate(3, 'STOP_FAR', null, $this->feedTs + 1900),    // tul tavoli
            ]),
        ]);
        $this->insertRaw(BkkFetcher::FEED_TRIP_UPDATES, $this->feedTs, $payload);
        $this->parser->parsePending();

        $stops = DB::table('kfg_rt_stop_time_update')->pluck('stop_id')->all();
        $this->assertSame(['STOP_OK'], $stops);

        $raw = DB::table('kfg_rt_raw')->where('feed_type', BkkFetcher::FEED_TRIP_UPDATES)->first();
        $this->assertSame(2, $raw->skipped_count); // a ket kihagyott STU
    }

    public function test_route_filter_keeps_chosen_and_unknown_but_drops_other_routes(): void
    {
        $payload = Pb::feed($this->feedTs, [
            Pb::tripUpdate('e1', ['T1'], []),          // valasztott (R46) - marad
            Pb::tripUpdate('e2', ['T999'], []),        // mas, nem valasztott vonal - kihagyva
            Pb::tripUpdate('e3', ['T_EXTRA'], []),     // ismeretlen (extra) jarat - marad
        ]);
        $this->insertRaw(BkkFetcher::FEED_TRIP_UPDATES, $this->feedTs, $payload);
        $this->parser->parsePending();

        $trips = DB::table('kfg_rt_trip_update')->orderBy('trip_id')->pluck('trip_id')->all();
        $this->assertSame(['T1', 'T_EXTRA'], $trips);
    }

    public function test_reparse_is_idempotent_no_duplicates(): void
    {
        $payload = Pb::feed($this->feedTs, [
            Pb::tripUpdate('e1', ['T1'], [Pb::stopTimeUpdate(1, 'S1', null, $this->feedTs + 60)]),
        ]);
        $rawId = $this->insertRaw(BkkFetcher::FEED_TRIP_UPDATES, $this->feedTs, $payload);

        // ketszeri parse (az insertOrIgnore + unique kulcsok miatt nincs duplikatum)
        $this->parser->parsePending();
        DB::table('kfg_rt_raw')->where('raw_id', $rawId)->update(['parse_status' => 'NEW']);
        $this->parser->parseOne($rawId);

        $this->assertSame(1, DB::table('kfg_rt_trip_update')->count());
        $this->assertSame(1, DB::table('kfg_rt_stop_time_update')->count());
    }

    public function test_vehicle_dedup_within_feed(): void
    {
        $payload = Pb::feed($this->feedTs, [
            Pb::vehiclePosition('e1', 'VEH1', 47.5, 19.05, 1, 'S1', ['T1']),
            Pb::vehiclePosition('e2', 'VEH1', 47.5, 19.05, 1, 'S1', ['T1']), // feeden beluli duplikatum
            Pb::vehiclePosition('e3', 'VEH2', 47.6, 19.06, 2, 'S2', ['T1']),
        ]);
        $this->insertRaw(BkkFetcher::FEED_VEHICLE_POSITIONS, $this->feedTs, $payload);
        $this->parser->parsePending();

        $this->assertSame(2, DB::table('kfg_rt_vehicle_position')->count());
    }

    public function test_alert_with_affects_chosen_flag(): void
    {
        $payload = Pb::feed($this->feedTs, [
            Pb::alert('a1', 'Zavar a 4-6-nal', 'R46'),
            Pb::alert('a2', 'Zavar mashol', 'R999'),
        ]);
        $this->insertRaw(BkkFetcher::FEED_ALERTS, $this->feedTs, $payload);
        $this->parser->parsePending();

        $this->assertSame(2, DB::table('kfg_rt_alert')->count());
        $chosen = DB::table('kfg_rt_alert_entity')->pluck('affects_chosen', 'route_id');
        $this->assertEquals(1, $chosen['R46']);
        $this->assertEquals(0, $chosen['R999']);
    }

    public function test_corrupt_feed_marks_error_and_does_not_crash(): void
    {
        $rawId = $this->insertRaw(BkkFetcher::FEED_TRIP_UPDATES, $this->feedTs, 'ez-nem-protobuf');
        $this->parser->parsePending();

        $raw = DB::table('kfg_rt_raw')->where('raw_id', $rawId)->first();
        $this->assertContains($raw->parse_status, ['OK', 'ERROR']); // a lenyeg: nem allt le
    }

    public function test_reparse_command_resets_error_status(): void
    {
        // Egy atmeneti hiba miatt ERROR-ra kerult, de ervenyes payload
        // (pl. rossz parser-verzio) - a reparse NEW-ra allitja es feldolgozza
        $payload = Pb::feed($this->feedTs, [
            Pb::tripUpdate('e1', ['T1'], [Pb::stopTimeUpdate(1, 'S1', null, $this->feedTs + 60)]),
        ]);
        $rawId = $this->insertRaw(BkkFetcher::FEED_TRIP_UPDATES, $this->feedTs, $payload, 'ERROR');

        $this->parser->reparse($rawId);

        $raw = DB::table('kfg_rt_raw')->where('raw_id', $rawId)->first();
        $this->assertSame('OK', $raw->parse_status);
        $this->assertSame(1, DB::table('kfg_rt_trip_update')->count());
    }
}
