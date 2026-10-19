<?php

namespace Tests\Feature;

use App\Services\Kfg\BkkFetcher;
use App\Services\Kfg\GtfsStaticLoader;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;
use ZipArchive;

/**
 * A statikus GTFS betolto tesztjei (Oracle: kfg_gtfs_static + kfg_zip):
 * zip-kinyeres, CSV-sorrend, szurt stop_times, valasztott-vonal feloldas,
 * "csendes nulla tilott" szabaly.
 */
class GtfsStaticLoaderTest extends TestCase
{
    use RefreshDatabase;

    private function makeZip(array $files): string
    {
        $path = tempnam(sys_get_temp_dir(), 'kfg_test_zip_');
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        foreach ($files as $name => $content) {
            $zip->addFromString($name, $content);
        }
        $zip->close();
        $content = file_get_contents($path);
        unlink($path);

        return $content;
    }

    private function insertRawZip(string $payload): int
    {
        return (int) DB::table('kfg_rt_raw')->insertGetId([
            'feed_type' => BkkFetcher::FEED_GTFS_ZIP,
            'fetched_at' => now()->utc()->format('Y-m-d H:i:s'),
            'http_status' => 200,
            'payload' => $payload,
            'payload_bytes' => strlen($payload),
            'parse_status' => 'NEW',
        ]);
    }

    private function miniGtfsFiles(string $stopTimes): array
    {
        return [
            // BKK sorrend: agency_id, route_id, short, long, type
            'routes.txt' => "agency_id,route_id,route_short_name,route_long_name,route_type\n"
                ."BKK,R46,4-6,Szell Kalman - Moricz,0\n"
                ."BKK,R1,1,Becsi ut - Etele,0\n"
                ."BKK,R999,999,Nem valasztott,3\n",
            // BKK sorrend: route_id, trip_id, service_id, headsign, direction, block, shape
            'trips.txt' => "route_id,trip_id,service_id,trip_headsign,direction_id,block_id,shape_id\n"
                ."R46,T1,S1,Moricz,0,B1,SH1\n"
                ."R46,T2,S1,Ujbuda,1,B1,SH1\n"
                ."R1,T3,S1,Becsi,0,B2,SH2\n"
                ."R999,T999,S1,Kulso,0,B9,SH9\n",
            'stops.txt' => "stop_id,stop_name,stop_lat,stop_lon\n"
                ."S1,Szell Kalman ter,47.5077,19.0239\n"
                ."S2,Margit hid,47.5147,19.0361\n",
            'calendar_dates.txt' => "service_id,date,exception_type\nS1,20261019,1\n",
            'feed_info.txt' => "feed_publisher_name,feed_publisher_url,feed_lang,feed_start_date,feed_end_date,feed_contact_email,feed_version\nBKK,https://bkk.hu,hu,20261001,20261231,,v2026.10\n",
            'stop_times.txt' => $stopTimes,
        ];
    }

    public function test_full_load_with_filtered_stop_times(): void
    {
        $this->seed();

        // BKK sorrend: trip_id, stop_id, arrival, departure, stop_sequence
        $stopTimes = "trip_id,stop_id,arrival_time,departure_time,stop_sequence\n"
            ."T1,S1,08:00:00,08:00:30,1\n"
            ."T1,S2,08:02:00,08:02:30,2\n"
            ."T1,S1,25:30:00,25:30:30,3\n"      // >24h GTFS-ido (91800 mp)
            ."T3,S1,09:00:00,09:00:30,1\n"        // az 1-es vonal (valasztott)
            ."T999,S1,10:00:00,10:00:30,1\n"      // a 999-es (NEM valasztott) - kihagyva
            ."T2,S1,08:10:00,08:10:30,1\n";

        $rawId = $this->insertRawZip($this->makeZip($this->miniGtfsFiles($stopTimes)));
        app(GtfsStaticLoader::class)->loadFromRaw($rawId);

        // a valasztott vonalak route_id-je feloldodott
        $this->assertSame('R46', DB::table('kfg_chosen_route')->where('route_short_name', '4-6')->value('route_id'));
        $this->assertSame('R1', DB::table('kfg_chosen_route')->where('route_short_name', '1')->value('route_id'));

        // stop_times: csak a valasztott vonalak jaratai (T1: 3 + T2: 1 + T3: 1)
        $this->assertSame(5, DB::table('kfg_st_stop_time')->count());
        $this->assertSame(0, DB::table('kfg_st_stop_time')->where('trip_id', 'T999')->count());

        // a >24h ido masodpercben is jo
        $row = DB::table('kfg_st_stop_time')->where('trip_id', 'T1')->where('stop_sequence', 3)->first();
        $this->assertSame(25 * 3600 + 30 * 60, $row->arrival_secs);

        // gtfs_load naplo + raw statusz
        $this->assertSame('v2026.10', DB::table('kfg_gtfs_load')->value('feed_version'));
        $this->assertSame('OK', DB::table('kfg_rt_raw')->where('raw_id', $rawId)->value('parse_status'));
    }

    public function test_gtfs_time_to_secs_edge_cases(): void
    {
        $this->assertSame(91800, GtfsStaticLoader::gtfsTimeToSecs('25:30:00'));
        $this->assertSame(0, GtfsStaticLoader::gtfsTimeToSecs('00:00:00'));
        $this->assertSame(86399, GtfsStaticLoader::gtfsTimeToSecs('23:59:59'));
        $this->assertNull(GtfsStaticLoader::gtfsTimeToSecs('nem-ido'));
        $this->assertNull(GtfsStaticLoader::gtfsTimeToSecs(null));
    }

    public function test_csv_parser_handles_quotes_and_accents(): void
    {
        $f = GtfsStaticLoader::parseCsvLine('a,"idezojel, belul","dupla ""idezet""",Széll Kálmán tér');
        $this->assertSame(['a', 'idezojel, belul', 'dupla "idezet"', 'Széll Kálmán tér'], $f);
    }

    public function test_silent_zero_is_an_error(): void
    {
        $this->seed();

        // egyaltalan nem illeszkedo stop_times (ures a szurt halmaz)
        $stopTimes = "trip_id,stop_id,arrival_time,departure_time,stop_sequence\n"
            ."TX,S1,08:00:00,08:00:30,1\n";

        $rawId = $this->insertRawZip($this->makeZip($this->miniGtfsFiles($stopTimes)));
        app(GtfsStaticLoader::class)->loadFromRaw($rawId);

        // a csendes nulla tilott: a raw sor ERROR (nem OK)
        $raw = DB::table('kfg_rt_raw')->where('raw_id', $rawId)->first();
        $this->assertSame('ERROR', $raw->parse_status);
        $this->assertStringContainsString('stop_times', $raw->error_msg);
    }

    public function test_reload_replaces_old_data(): void
    {
        $this->seed();
        $stopTimes = "trip_id,stop_id,arrival_time,departure_time,stop_sequence\nT1,S1,08:00:00,08:00:30,1\n";

        $this->insertRawZip($this->makeZip($this->miniGtfsFiles($stopTimes)));
        app(GtfsStaticLoader::class)->loadFromRaw(DB::table('kfg_rt_raw')->max('raw_id'));

        // masodik betoltes ugyanazzal: a regi adat torlodik (nincs duplikacio)
        $this->insertRawZip($this->makeZip($this->miniGtfsFiles($stopTimes)));
        app(GtfsStaticLoader::class)->loadFromRaw(DB::table('kfg_rt_raw')->max('raw_id'));

        $this->assertSame(3, DB::table('kfg_st_route')->count());
        $this->assertSame(1, DB::table('kfg_st_stop_time')->count());
    }
}
