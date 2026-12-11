<?php

namespace Tests\Feature;

use App\Services\Kfg\UptimeService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Nyelvvaltas (APEX 10. oldal paritasa): alapertelmezett magyar,
 * a /nyelv/{locale} atallitja a sessiont, a UI azonnal valt.
 */
class LocaleTest extends TestCase
{
    use RefreshDatabase;

    public function test_alapertelmezett_magyar(): void
    {
        $response = $this->get('/');

        $response->assertOk();
        $response->assertSee('Késésfigyelő');
        $response->assertDontSee('Budapest Transit Delay Monitor');
    }

    public function test_angolra_valtas_megmarad(): void
    {
        $this->get('/nyelv/en')->assertRedirect();

        $response = $this->get('/');
        $response->assertOk();
        $response->assertSee('Budapest Transit Delay Monitor');
        $response->assertSee('lang="en"', escape: false);
        // a nyelvvalto gombok elerhetok angolul is
        $response->assertSee('/nyelv/hu', escape: false);
    }

    public function test_visszavaltas_magyarra(): void
    {
        $this->get('/nyelv/en');
        $this->get('/nyelv/hu');

        $response = $this->get('/');
        $response->assertSee('Késésfigyelő');
        $response->assertSee('lang="hu"', escape: false);
    }

    public function test_ismeretlen_nyelv_404(): void
    {
        $this->get('/nyelv/de')->assertNotFound();
    }

    public function test_ai_hiba_uzenet_angolul(): void
    {
        // Groq-kulcs nelkul az AI-visszates angolul is azonnali (hiba-JSON)
        $this->get('/nyelv/en');

        $response = $this->postJson('/api/ai/chat', ['message' => 'test']);

        $response->assertOk();
        $this->assertStringContainsString(
            'Groq API key',
            $response->json('reply'),
        );
    }

    /**
     * Regresszio: a locale valodi kulon keresben is megmarad. File session
     * driverrel szimulaljuk az elest (a tesztkornyezet in-memory sessionje
     * elretene, ha a SetLocale a StartSession elott futna: olvasaskor meg
     * ures a session - ezt a file-driveres eles mutatta).
     */
    public function test_a_locale_megmarad_kulon_keresben(): void
    {
        // file driver + manager-reset: valodi perzisztencia ket keres kozott
        // (a tesztkornyezet array-driver singletonja elretene a hibat)
        config(['session.driver' => 'file']);
        $this->app->forgetInstance('session');
        $this->app->forgetInstance('session.store');

        $valtas = $this->get('/nyelv/en');
        $sessionCookie = collect($valtas->headers->getCookies())
            ->first(fn ($c) => str_starts_with($c->getName(), 'kesesfigyelo-session'));
        $this->assertNotNull($sessionCookie);

        // uj "bongeszo-keres": csak a mentett (titkosított) session-cookievel
        $response = $this->withUnencryptedCookie($sessionCookie->getName(), $sessionCookie->getValue())
            ->get('/');

        $response->assertOk();
        $response->assertSee('Budapest Transit Delay Monitor');
        $response->assertSee('lang="en"', escape: false);
    }

    /**
     * Angol nyelven egyik oldalon sem maradhat magyar feluleti szoveg.
     * Demo-adattal fut; a megalloneveket, a BKK-zavarok (adat) szoveget es a
     * tulajdonneveket kiszurjuk, a tobbi ekezetes szo magyar UI-szoveg lenne.
     */
    public function test_angol_oldalakon_nincs_magyar_szoveg(): void
    {
        $this->seed();
        Carbon::setTestNow(Carbon::now('Europe/Budapest')->setTime(12, 0)->utc());
        Http::fake();
        $this->artisan('kfg:demo', ['--days' => 3])->assertSuccessful();

        $adat = DB::table('kfg_st_stop')->pluck('stop_name')
            ->merge(DB::table('kfg_rt_alert')->pluck('header_text'))
            ->filter()->all();
        $tulajdonnevek = ['Késésfigyelő', 'FUTÁR'];

        $this->get('/nyelv/en');
        foreach (['/', '/vonal', '/terkep', '/osszehasonlitas', '/naptar', '/elemzes', '/adatminoseg', '/haromnap', '/funkciok'] as $url) {
            $html = $this->get($url)->assertOk()->getContent();
            $szoveg = html_entity_decode(strip_tags(preg_replace('#<(script|style)\b.*?</\1>#s', '', $html)));
            $szoveg = str_replace(array_merge($adat, $tulajdonnevek), '', $szoveg);
            preg_match_all('/\S*[áéíóöőúüűÁÉÍÓÖŐÚÜŰ]\S*/u', $szoveg, $m);
            $this->assertSame([], array_values(array_unique($m[0])), "Magyar szoveg az angol oldalon: {$url}");
        }
        Carbon::setTestNow();
    }

    public function test_uptime_felirat_a_felulet_nyelven(): void
    {
        $upt = ['run_start' => '2026-01-01 00:00:00', 'nap' => 1, 'ora' => 2, 'perc' => 3, 'mp' => 4, 'ezredmp' => 5];

        $this->assertSame('1 nap 2 óra 3 perc 4 mp 5 ezredmp', UptimeService::label($upt));
        app()->setLocale('en');
        $this->assertSame('1 days 2 hours 3 minutes 4 s 5 ms', UptimeService::label($upt));
        $this->assertSame('No successful recording yet', UptimeService::label(['run_start' => null] + $upt));
    }
}
