<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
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
}
