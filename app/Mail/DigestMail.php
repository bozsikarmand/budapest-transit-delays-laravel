<?php

namespace App\Mail;

use Illuminate\Mail\Mailable;

/**
 * A napi osszefoglalo e-mailje (a kfg_daily_digest sorbol).
 * Tartalma szoveges, egyszeru - a reszletek az oldalon vannak.
 */
class DigestMail extends Mailable
{
    public function __construct(
        public string $nap,
        public ?float $atlagMedianPerc,
        public string $legjobbVonal,
        public float $legjobbPerc,
        public string $legrosszabbVonal,
        public float $legrosszabbPerc,
        public int $hianyzoJaratok,
        public int $riasztasok,
        public string $szoveg,
    ) {}

    public function build(): static
    {
        return $this->subject(__('Késésfigyelő – napi összefoglaló (:nap)', ['nap' => $this->nap]))
            ->text('mail.digest');
    }
}
