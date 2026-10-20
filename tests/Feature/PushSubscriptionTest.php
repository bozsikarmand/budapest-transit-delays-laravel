<?php

namespace Tests\Feature;

use App\Services\Kfg\ConfigService;
use App\Services\Kfg\WebPushService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Push feliratkozas-kezeles vegpontjainak tesztjei + a kfg:push-keys parancs.
 */
class PushSubscriptionTest extends TestCase
{
    use RefreshDatabase;

    private function setVapidKeys(): void
    {
        $keys = WebPushService::generateKeys();
        $config = app(ConfigService::class);
        $config->set('VAPID_PUBLIC_KEY', $keys['public']);
        $config->set('VAPID_PRIVATE_KEY', $keys['private_pem'], true);
    }

    public function test_push_keys_command_stores_secret(): void
    {
        $this->artisan('kfg:push-keys')->assertSuccessful();

        $config = app(ConfigService::class);
        $public = $config->get('VAPID_PUBLIC_KEY');
        $private = $config->get('VAPID_PRIVATE_KEY');
        $this->assertNotNull($public);
        $this->assertNotNull($private);
        $this->assertMatchesRegularExpression('/^-----BEGIN (EC )?PRIVATE KEY-----/', $private);

        // a configSafe MASZKOLJA a privat kulcsot (titok-higienia)
        $safe = collect($config->configSafe())->keyBy('key');
        $this->assertSame('<titok>', $safe['VAPID_PRIVATE_KEY']->value);
        $this->assertSame($public, $safe['VAPID_PUBLIC_KEY']->value);

        // masodik futas nelkulul --force elutasitva
        $this->artisan('kfg:push-keys')->assertFailed();
        $this->artisan('kfg:push-keys --force')->assertSuccessful();
    }

    public function test_key_endpoint_reports_unconfigured_without_keys(): void
    {
        $this->get('/api/push/key')
            ->assertOk()
            ->assertJson(['configured' => false]);
    }

    public function test_subscribe_and_unsubscribe_flow(): void
    {
        $this->setVapidKeys();

        $this->get('/api/push/key')->assertOk()->assertJson(['configured' => true]);

        $sub = [
            'endpoint' => 'https://push.example.com/send/abc123',
            'keys' => [
                'p256dh' => WebPushService::b64url(random_bytes(65)),
                'auth' => WebPushService::b64url(random_bytes(16)),
            ],
        ];

        $this->postJson('/api/push/subscribe', $sub)->assertOk()->assertJson(['ok' => true]);
        $this->assertDatabaseHas('kfg_push_subscription', ['endpoint' => $sub['endpoint']]);

        // ugyanaz az endpoint: updateOrInsert, nem duplikalt sor
        $this->postJson('/api/push/subscribe', $sub)->assertOk();
        $this->assertSame(1, DB::table('kfg_push_subscription')->count());

        // ervenytelen adat: 422
        $this->postJson('/api/push/subscribe', ['endpoint' => 'nem-url'])->assertStatus(422);

        $this->postJson('/api/push/unsubscribe', ['endpoint' => $sub['endpoint']])->assertOk();
        $this->assertDatabaseMissing('kfg_push_subscription', ['endpoint' => $sub['endpoint']]);
    }

    public function test_subscribe_returns_503_without_vapid(): void
    {
        $sub = [
            'endpoint' => 'https://push.example.com/send/abc123',
            'keys' => ['p256dh' => 'BMxxx', 'auth' => 'authsecret'],
        ];

        $this->postJson('/api/push/subscribe', $sub)->assertStatus(503);
    }

    public function test_send_to_all_removes_gone_subscriptions(): void
    {
        $this->setVapidKeys();

        // ervenyes EC kulcsparok a "bongeszohoz" (a DERIVE miatt kell valodi pont)
        $clientKeys = array_map(fn () => WebPushService::generateKeys(), [0, 1]);
        $insertSub = function (string $endpoint, string $public) {
            DB::table('kfg_push_subscription')->insert([
                'endpoint' => $endpoint,
                'p256dh' => $public,
                'auth' => WebPushService::b64url(random_bytes(16)),
                'created_at' => now()->utc(),
            ]);
        };
        $insertSub('https://push.example.com/gone', $clientKeys[0]['public']);
        $insertSub('https://push.example.com/error500', $clientKeys[1]['public']);

        Http::fake([
            'push.example.com/gone' => Http::response('', 410),
            'push.example.com/error500' => Http::response('', 500),
        ]);

        $service = app(WebPushService::class);
        $service->sendToAll('cim', 'szoveg');

        // 410 = a feliratkozas megszunt -> torolve; 500 = megmarad
        $this->assertDatabaseMissing('kfg_push_subscription', ['endpoint' => 'https://push.example.com/gone']);
        $this->assertDatabaseHas('kfg_push_subscription', ['endpoint' => 'https://push.example.com/error500']);
    }

    public function test_send_to_all_is_noop_without_keys(): void
    {
        Http::fake();

        $service = app(WebPushService::class);
        $service->sendToAll('cim', 'szoveg');

        Http::assertNothingSent();
    }
}
