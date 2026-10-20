<?php

namespace Tests\Feature;

use App\Jobs\ParseRawJob;
use App\Services\Kfg\BkkFetcher;
use App\Services\Kfg\FeedParser;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * A queue-s feldolgozas tesztjei: kfg:parse --queue a pending sorokat a
 * `kfg` queue-ba dobja; a ParseRawJob a FeedParser::parseOne-t futtatja
 * (idempotens - unique kulcsok).
 */
class ParseQueueTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();

        Carbon::setTestNow(Carbon::now('UTC')->startOfMinute());
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function insertNewRaw(string $feedType): int
    {
        return DB::table('kfg_rt_raw')->insertGetId([
            'feed_type' => $feedType,
            'fetched_at' => now('UTC')->format('Y-m-d H:i:s'),
            'feed_timestamp' => now('UTC')->getTimestamp(),
            'http_status' => 200,
            'payload_bytes' => 3,
            'payload' => null,
            'parse_status' => 'NEW',
        ]);
    }

    public function test_parse_queue_dispatches_jobs_to_kfg_queue(): void
    {
        Bus::fake();

        $this->insertNewRaw(BkkFetcher::FEED_TRIP_UPDATES);
        $this->insertNewRaw(BkkFetcher::FEED_VEHICLE_POSITIONS);
        $this->insertNewRaw(BkkFetcher::FEED_GTFS_ZIP); // ezt kihagyja

        $this->artisan('kfg:parse --queue')->assertSuccessful();

        Bus::assertDispatchedTimes(ParseRawJob::class, 2);
        Bus::assertDispatched(ParseRawJob::class, fn ($job) => $job->queue === 'kfg');
    }

    public function test_parse_job_handles_raw_row(): void
    {
        // serult (payload = null) sor: a parseOne ERROR statuszt allit be,
        // de nem dob - az entitas-szintu hibatureles ervenyesuleset ellenorizzuk
        $rawId = $this->insertNewRaw(BkkFetcher::FEED_TRIP_UPDATES);

        (new ParseRawJob($rawId))->handle(app(FeedParser::class));

        $this->assertSame('ERROR', DB::table('kfg_rt_raw')->where('raw_id', $rawId)->value('parse_status'));
    }
}
