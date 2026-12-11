<?php

namespace Tests\Feature;

use App\Services\Kfg\ConfigService;
use App\Services\Kfg\MetricsBuilder;
use App\Services\Kfg\UptimeService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Az osszes oldal smoke-tesztje: seed + minimalis agg-adat mellett
 * minden oldal 200-as valaszt ad (az APEX oldalak listajat fedi le).
 */
class PageSmokeTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();

        // Minimalis tartalom: egy route + egy orai agg-sor
        DB::table('kfg_st_route')->insert(['route_id' => 'R46', 'route_short_name' => '4-6', 'route_type' => 0]);
        DB::table('kfg_chosen_route')->where('route_short_name', '4-6')->update(['route_id' => 'R46']);

        $nap = MetricsBuilder::todayBp();
        DB::table('kfg_agg_route_hour')->insert([
            'route_id' => 'R46', 'nap' => $nap, 'ora' => 8,
            'obs_count' => 100, 'tu_count' => 5, 'median_dep_delay' => 120,
            'p90_dep_delay' => 300, 'avg_dep_delay' => 130, 'pct_dep_gt5' => 5.0,
        ]);
        DB::table('kfg_agg_route_day')->insert([
            'route_id' => 'R46', 'nap' => $nap, 'obs_count' => 100,
            'median_delay_s' => 120, 'p90_delay_s' => 300, 'pct_gt5' => 5.0, 'score' => 85.0,
        ]);
        DB::table('kfg_rt_raw')->insert([
            'feed_type' => 'TRIP_UPDATES', 'fetched_at' => now()->utc()->format('Y-m-d H:i:s'),
            'http_status' => 200, 'feed_timestamp' => now()->getTimestamp(), 'parse_status' => 'OK',
        ]);
    }

    public function test_all_pages_return_200(): void
    {
        foreach (['/', '/route', '/map', '/compare', '/calendar', '/analysis', '/data-quality', '/three-days', '/features'] as $url) {
            $response = $this->get($url);
            $this->assertSame(200, $response->status(), "Az oldal nem 200: {$url}");
        }
    }

    public function test_csv_export(): void
    {
        $response = $this->get('/export/routes.csv');
        $response->assertStatus(200);
        $this->assertStringContainsString('text/csv', $response->headers->get('Content-Type'));
        $this->assertStringContainsString('4-6', $response->streamedContent());
    }

    public function test_old_hungarian_paths_redirect_permanently(): void
    {
        // Relative Location headers, so the browser keeps https behind the tunnel.
        foreach ([
            '/vonal?route=4-6&nap=2026-12-01' => '/route?route=4-6&nap=2026-12-01',
            '/adatminoseg' => '/data-quality',
            '/nyelv/en' => '/lang/en',
            '/export/vonalak.csv' => '/export/routes.csv',
        ] as $old => $new) {
            $response = $this->get($old);
            $response->assertStatus(301);
            $this->assertSame($new, $response->headers->get('Location'), $old);
        }
    }

    public function test_export_unknown_report_is_404(): void
    {
        $this->get('/export/nem_letezik.csv')->assertStatus(404);
    }

    public function test_ai_chat_without_key_is_friendly(): void
    {
        $response = $this->postJson('/api/ai/chat', ['message' => 'Melyik vonal a legpontosabb ma?']);
        $response->assertStatus(200);
        $this->assertStringContainsString('Groq', $response->json('reply'));
    }

    public function test_ai_chat_with_groq_happy_path(): void
    {
        app(ConfigService::class)->set('GROQ_API_KEY', 'teszt-groq-kulcs-1234567890', true);
        Http::fake([
            'api.groq.com/*' => Http::response([
                'choices' => [['message' => ['content' => 'A 4-6 a legpontosabb ma (1,2 perc medián).']]],
            ], 200),
        ]);

        $response = $this->postJson('/api/ai/chat', ['message' => 'Melyik vonal a legpontosabb ma?']);
        $response->assertStatus(200);
        $this->assertStringContainsString('4-6', $response->json('reply'));

        // a rendszerpromptba bekerültek az eszköz-adatok (augmentSystemPrompt minta)
        Http::assertSent(function ($request) {
            $body = json_decode($request->body(), true);

            return str_contains($body['messages'][0]['content'], 'keses_adatok')
                && $body['model'] === 'openai/gpt-oss-120b';
        });
    }

    public function test_uptime_service_with_gap(): void
    {
        DB::table('kfg_rt_raw')->delete();
        $now = Carbon::now('UTC');
        // 3 ora "jo" sorozat percenkent, majd 10 perces lyuk, majd ujra 30 perc
        foreach (range(180, 121) as $minAgo) {
            DB::table('kfg_rt_raw')->insert(['feed_type' => 'TRIP_UPDATES', 'fetched_at' => $now->copy()->subMinutes($minAgo)->format('Y-m-d H:i:s'), 'http_status' => 200, 'parse_status' => 'OK']);
        }
        foreach (range(30, 0) as $minAgo) {
            DB::table('kfg_rt_raw')->insert(['feed_type' => 'VEHICLE_POSITIONS', 'fetched_at' => $now->copy()->subMinutes($minAgo)->format('Y-m-d H:i:s'), 'http_status' => 200, 'parse_status' => 'OK']);
        }

        $uptime = app(UptimeService::class)->current();
        // a run a lyuk utani elso sikeres fechtnel kezdodik (30 perce)
        $this->assertEqualsWithDelta(30 * 60, $uptime['eltelt_mp'], 65);
        $this->assertSame(0, $uptime['nap']);
        $this->assertSame(0, $uptime['ora']);
    }

    public function test_config_secret_masking(): void
    {
        $config = app(ConfigService::class);
        $config->set('BKK_API_KEY', 'titkos-kulcs-1234567890', true);

        $safe = collect($config->configSafe())->keyBy('key');
        $this->assertSame('<titok>', $safe['BKK_API_KEY']->value);

        // a normal olvasas viszi (a gyujto hasznalja)
        $this->assertSame('titkos-kulcs-1234567890', $config->bkkApiKey());
    }
}
