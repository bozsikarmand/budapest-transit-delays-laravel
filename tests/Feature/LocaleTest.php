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
}
