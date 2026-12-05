<?php

namespace Tests\Feature;

use App\Services\Kfg\BkkFetcher;
use App\Services\Kfg\ConfigService;
use App\Services\Kfg\NtfyNotifier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Support\Pb;
use Tests\TestCase;

/**
 * A fetcher tesztjei (Oracle: test_fetch_parse.pkb fetch-resze):
 * HTTP-hiba turhetosege, duplikatum-vedelem, titok-higiene.
 */
class BkkFetcherTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
        app(ConfigService::class)->set('BKK_API_KEY', 'teszt-kulcs-1234567890', true);
    }

    public function test_successful_fetch_stores_raw_row(): void
    {
        $ts = 1760000000;
        Http::fake(['*' => Http::response(Pb::feed($ts, []), 200)]);

        $result = app(BkkFetcher::class)->fetchRtFeed(BkkFetcher::FEED_TRIP_UPDATES);

        $this->assertSame('NEW', $result);
        $raw = DB::table('kfg_rt_raw')->sole();
        $this->assertSame(200, $raw->http_status);
        $this->assertSame($ts, (int) $raw->feed_timestamp);
        $this->assertNotNull($raw->payload);
    }

    public function test_duplicate_feed_timestamp_is_marked_without_payload(): void
    {
        $ts = 1760000000;
        Http::fake(['*' => Http::response(Pb::feed($ts, []), 200)]);

        $fetcher = app(BkkFetcher::class);
        $fetcher->fetchRtFeed(BkkFetcher::FEED_TRIP_UPDATES);
        $result = $fetcher->fetchRtFeed(BkkFetcher::FEED_TRIP_UPDATES); // ugyanaz a feed ujra

        $this->assertSame('DUPLICATE', $result);
        $rows = DB::table('kfg_rt_raw')->orderBy('raw_id')->get();
        $this->assertCount(2, $rows);
        $this->assertSame('NEW', $rows[0]->parse_status);
        $this->assertSame('DUPLICATE', $rows[1]->parse_status);
        $this->assertNull($rows[1]->payload); // a duplikatum nem tarol payloadot
    }

    public function test_http_error_is_logged_and_fetch_continues(): void
    {
        Http::fake(['*' => Http::response('Szerverhiba', 500)]);

        $result = app(BkkFetcher::class)->fetchRtFeed(BkkFetcher::FEED_TRIP_UPDATES);

        $this->assertSame('ERROR', $result);
        $raw = DB::table('kfg_rt_raw')->sole();
        $this->assertSame('ERROR', $raw->parse_status);
        $this->assertSame(500, $raw->http_status);
        $this->assertSame('HTTP 500', $raw->error_msg);
    }

    public function test_network_failure_never_throws(): void
    {
        Http::fake(['*' => fn () => throw new \RuntimeException('DNS hiba')]);

        $result = app(BkkFetcher::class)->fetchRtFeed(BkkFetcher::FEED_TRIP_UPDATES);

        $this->assertSame('ERROR', $result);
        $raw = DB::table('kfg_rt_raw')->sole();
        $this->assertStringContainsString('HTTP/SSL hiba', $raw->error_msg);
    }

    public function test_api_key_never_lands_in_error_message(): void
    {
        Http::fake(['*' => fn () => throw new \RuntimeException('hiba a https://go.bkk.hu/x?key=titkos123456789 cimnel')]);

        // A fake kivetele tartalmazza a kulcsot - a fetcher csak az uzenetet tarolja,
        // de a GYAKORLATBAN az uzenet sem tartalmazhatja. A Http kivetel itt
        // szimulalja, hogy a kivetel-szovegbe kerulhet - az a fontos, hogy a
        // fetcher a konkret URL-t/kulcsot nem fuzi hozza.
        app(BkkFetcher::class)->fetchRtFeed(BkkFetcher::FEED_TRIP_UPDATES);

        $raw = DB::table('kfg_rt_raw')->sole();
        $this->assertStringNotContainsString('teszt-kulcs-1234567890', $raw->error_msg ?? '');
    }

    public function test_probe_apis_isolates_failures(): void
    {
        app(ConfigService::class)->set('NTFY_TOPIC', 'teszt-topic');
        Http::fake([
            'api.groq.com/*' => Http::response('', 401),           // 401 = elerheto (auth az app oldalan)
            'ntfy.sh/*' => Http::response('{}', 200),
            'api.open-meteo.com/*' => fn () => throw new \RuntimeException('timeout'),
        ]);

        app(BkkFetcher::class)->probeApis();

        $statuses = DB::table('kfg_api_status')->pluck('ok_flag', 'service');
        $this->assertEquals(1, $statuses['GROQ']);       // a 401 "fel" allapot
        $this->assertEquals(1, $statuses['NTFY']);
        $this->assertEquals(0, $statuses['OPENMETEO']);  // kiesett, de a tobbi lefutott
    }

    public function test_ntfy_is_disabled_without_topic(): void
    {
        app(ConfigService::class)->set('NTFY_TOPIC', '');
        Http::fake(['*' => Http::response('{}', 200)]);

        $this->assertFalse(app(NtfyNotifier::class)->send('cim', 'uzenet'));
        app(BkkFetcher::class)->probeApis();

        Http::assertNotSent(fn ($request) => str_contains($request->url(), 'ntfy.sh'));
        $this->assertFalse(DB::table('kfg_api_status')->where('service', 'NTFY')->exists());
    }

    public function test_ntfy_sends_to_configured_topic(): void
    {
        app(ConfigService::class)->set('NTFY_TOPIC', 'teszt-topic');
        Http::fake(['ntfy.sh/*' => Http::response('{}', 200)]);

        $this->assertTrue(app(NtfyNotifier::class)->send('cim', 'uzenet'));
        Http::assertSent(fn ($request) => $request->url() === 'https://ntfy.sh/teszt-topic');
    }

    public function test_weather_upserts_budapest_hours(): void
    {
        Http::fake([
            'api.open-meteo.com/*' => Http::response([
                'hourly' => [
                    'time' => ['2026-10-19T00:00', '2026-10-19T01:00'],
                    'precipitation' => [0.0, 0.4],
                    'temperature_2m' => [11.2, 10.8],
                ],
            ], 200),
        ]);

        $ok = app(BkkFetcher::class)->fetchWeather(3);

        $this->assertTrue($ok);
        $this->assertSame(2, DB::table('kfg_weather_hour')->count());
        $row = DB::table('kfg_weather_hour')->where('nap', '2026-10-19')->where('ora', 1)->first();
        $this->assertEquals(0.4, $row->precip_mm);
    }
}
