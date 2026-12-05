<?php

namespace Tests\Feature;

use App\Services\Kfg\ConfigService;
use App\Services\Kfg\MetricsBuilder;
use Carbon\Carbon;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * A kulcs nelkuli demo-mod: a kfg:demo minden oldalra adatot tolt,
 * determinisztikus, nem hiv kulso szolgaltatast, es leallitja az utemezest.
 */
class DemoSeederTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
        Carbon::setTestNow(Carbon::now('Europe/Budapest')->setTime(12, 0)->utc());
        Http::fake();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_demo_fills_every_table_the_pages_read(): void
    {
        $this->artisan('kfg:demo', ['--days' => 3])->assertSuccessful();

        $ma = MetricsBuilder::todayBp();
        foreach ([
            'kfg_agg_route_hour', 'kfg_agg_route_day', 'kfg_agg_headway', 'kfg_agg_missing',
            'kfg_agg_stop_day', 'kfg_agg_forecast', 'kfg_weather_hour', 'kfg_pred_next',
            'kfg_pred_headway', 'kfg_pred_stop',
        ] as $table) {
            $this->assertTrue(DB::table($table)->where($table === 'kfg_pred_next' ? 'pred_nap' : 'nap', $ma)->exists(), "Nincs mai sor: {$table}");
        }
        $this->assertSame(3, DB::table('kfg_agg_route_day')->distinct()->count('nap'));
        $this->assertSame(2, DB::table('kfg_daily_digest')->count());
        $this->assertTrue(DB::table('kfg_rt_alert')->exists());
        $this->assertSame(13, DB::table('kfg_chosen_route')->whereNotNull('route_id')->count());
        $this->assertTrue(app(ConfigService::class)->isDemo());

        Http::assertNothingSent();
    }

    public function test_pages_show_demo_data(): void
    {
        $this->artisan('kfg:demo', ['--days' => 3])->assertSuccessful();

        foreach (['/', '/vonal', '/terkep', '/osszehasonlitas', '/naptar', '/elemzes', '/adatminoseg', '/haromnap'] as $url) {
            $response = $this->get($url)->assertOk();
            $this->assertStringNotContainsString(__('Még nincs adat'), $response->getContent(), "Ures tabla: {$url}");
        }
        $this->get('/')->assertSee('4-6')->assertSee('Tegnap');
        $this->get('/export/vonalak.csv')->assertOk();
    }

    public function test_demo_is_deterministic(): void
    {
        $fingerprint = fn () => DB::table('kfg_agg_route_day')->orderBy('route_id')->orderBy('nap')
            ->get(['route_id', 'nap', 'score'])->map(fn ($r) => $r->route_id.$r->nap.round((float) $r->score, 3))->implode('|');

        $this->artisan('kfg:demo', ['--days' => 2])->assertSuccessful();
        $first = $fingerprint();
        $this->artisan('kfg:demo', ['--days' => 2])->assertSuccessful();

        $this->assertSame($first, $fingerprint());
    }

    public function test_scheduled_jobs_are_skipped_in_demo_mode(): void
    {
        $this->artisan('kfg:demo', ['--days' => 1])->assertSuccessful();

        $events = collect(app(Schedule::class)->events())
            ->filter(fn ($e) => str_contains((string) $e->command, 'kfg:'));
        $this->assertNotEmpty($events);
        foreach ($events as $event) {
            $this->assertFalse($event->filtersPass($this->app), "Demo-modban is futna: {$event->command}");
        }

        $this->artisan('kfg:demo', ['--clear' => true])->assertSuccessful();
        $this->assertFalse(app(ConfigService::class)->isDemo());
        $this->assertFalse(DB::table('kfg_agg_route_hour')->exists());
    }

    public function test_refuses_to_overwrite_real_data_without_force(): void
    {
        DB::table('kfg_st_trip')->insert(['trip_id' => 'T1', 'route_id' => 'R1', 'service_id' => 'S1']);

        $this->artisan('kfg:demo')->assertFailed();
        $this->assertTrue(DB::table('kfg_st_trip')->exists());
        $this->assertFalse(app(ConfigService::class)->isDemo());
    }
}
