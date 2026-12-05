<?php

namespace App\Services\Kfg;

use Illuminate\Support\Facades\DB;

/**
 * Konfiguracio-kezeles (Oracle: kfg_conf csomag portja).
 *
 * A titkok (is_secret = 1) kifelé sosem mennek: a configSafe() maszkolja oket.
 */
class ConfigService
{
    public function get(string $key, ?string $default = null): ?string
    {
        $row = DB::table('kfg_config')->where('key', $key)->first();

        return $row?->value ?? $default;
    }

    public function set(string $key, string $value, bool $secret = false): void
    {
        DB::table('kfg_config')->updateOrInsert(
            ['key' => $key],
            ['value' => $value, 'is_secret' => $secret, 'updated_at' => now()]
        );
    }

    /**
     * Demo-mod (php artisan kfg:demo): szintetikus adat, az utemezett gyujtes
     * es az ertesitesek allnak. Migracio elott (nincs tabla) false.
     */
    public function isDemo(): bool
    {
        try {
            return $this->get('DEMO_MODE') === '1';
        } catch (\Throwable) {
            return false;
        }
    }

    /** BKK API kulcs (titok) */
    public function bkkApiKey(): ?string
    {
        return $this->get('BKK_API_KEY') ?: env('BKK_API_KEY');
    }

    /** Groq API kulcs (titok, AI-asszisztens) */
    public function groqApiKey(): ?string
    {
        return $this->get('GROQ_API_KEY') ?: env('GROQ_API_KEY');
    }

    public function feedUrl(string $feedType): ?string
    {
        return $this->get('URL_'.$feedType);
    }

    /**
     * Csak nem-titok ertekek (Oracle: kfg_vw_config_safe nezet portja).
     *
     * @return array<int, object>
     */
    public function configSafe(): array
    {
        return DB::table('kfg_config')
            ->orderBy('key')
            ->get()
            ->map(function ($row) {
                if ($row->is_secret) {
                    $row->value = '<titok>';
                }

                return $row;
            })
            ->all();
    }
}
