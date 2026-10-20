<?php

namespace Tests\Feature;

use App\Mail\DigestMail;
use App\Services\Kfg\ConfigService;
use App\Services\Kfg\MetricsBuilder;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/**
 * A napi digest e-mail-es kuldesenek tesztjei (DIGEST_MAIL_TO beallitas).
 */
class DigestMailTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();

        DB::table('kfg_st_route')->insert(['route_id' => 'R46', 'route_short_name' => '4-6', 'route_type' => 0]);
        DB::table('kfg_chosen_route')->where('route_short_name', '4-6')->update(['route_id' => 'R46']);

        // A digest a TEGNAPI napot foglalja ossze - oda kell az agg sor
        $tegnap = Carbon::parse(MetricsBuilder::todayBp())->subDay()->toDateString();
        DB::table('kfg_agg_route_day')->insert([
            ['route_id' => 'R46', 'nap' => $tegnap, 'obs_count' => 100,
                'median_delay_s' => 60, 'p90_delay_s' => 120, 'pct_gt5' => 2.0, 'score' => 95.0],
        ]);
    }

    public function test_digest_email_sent_when_recipient_configured(): void
    {
        Mail::fake();
        config(['mail.default' => 'log']);

        app(ConfigService::class)->set('DIGEST_MAIL_TO', 'digest@example.com');

        app(MetricsBuilder::class)->buildDigest();

        Mail::assertSent(DigestMail::class, fn ($mail) => $mail->hasTo('digest@example.com'));
        Mail::assertSent(DigestMail::class, fn ($mail) => str_contains($mail->render(), '4-6'));
    }

    public function test_digest_email_skipped_without_recipient(): void
    {
        Mail::fake();
        config(['mail.default' => 'log']);

        app(MetricsBuilder::class)->buildDigest();

        Mail::assertNothingSent();
    }
}
