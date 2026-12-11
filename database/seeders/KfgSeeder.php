<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Alapkonfiguracio + a vizsgalt (kivalasztott) vonalak
 * (Oracle: db/seed/config.sql + db/seed/chosen_routes.sql portja).
 *
 * Az API kulcs SOHA nem kerul ide - azt kulon kell beallitani:
 *   php artisan kfg:set-key  (vagy .env: BKK_API_KEY)
 */
class KfgSeeder extends Seeder
{
    public function run(): void
    {
        $now = now();

        $config = [
            'URL_TRIP_UPDATES' => 'https://go.bkk.hu/api/query/v1/ws/gtfs-rt/full/TripUpdates.pb',
            'URL_VEHICLE_POSITIONS' => 'https://go.bkk.hu/api/query/v1/ws/gtfs-rt/full/VehiclePositions.pb',
            'URL_ALERTS' => 'https://go.bkk.hu/api/query/v1/ws/gtfs-rt/full/Alerts.pb',
            'URL_GTFS_ZIP' => 'https://go.bkk.hu/api/static/v1/public-gtfs/budapest_gtfs.zip',
            'API_KEY_PARAM' => 'key',
            // ures = az ntfy-ertesites kikapcsolva (nincs alapertelmezett topic)
            'NTFY_TOPIC' => (string) env('NTFY_TOPIC', ''),
            'NTFY_BASE_URL' => env('NTFY_BASE_URL', 'https://ntfy.sh'),
            // Retencio (oraban) - a tarhely kordaban tartasahoz
            'RETENTION_RAW_HOURS' => '3',
            'RETENTION_STU_HOURS' => '4',
            'RETENTION_RT_HOURS' => '48',
        ];

        foreach ($config as $key => $value) {
            DB::table('kfg_config')->updateOrInsert(
                ['key' => $key],
                ['value' => $value, 'is_secret' => false, 'updated_at' => $now]
            );
        }

        // A BKK API kulcs a .env-bol (ha van) - titokkent (is_secret = true)
        if ($apiKey = env('BKK_API_KEY')) {
            DB::table('kfg_config')->updateOrInsert(
                ['key' => 'BKK_API_KEY'],
                ['value' => $apiKey, 'is_secret' => true, 'updated_at' => $now]
            );
        }
        if ($groqKey = env('GROQ_API_KEY')) {
            DB::table('kfg_config')->updateOrInsert(
                ['key' => 'GROQ_API_KEY'],
                ['value' => $groqKey, 'is_secret' => true, 'updated_at' => $now]
            );
        }

        // A kivalasztott vonalak (12+1) - indoklas: METHODOLOGY.md
        $routes = [
            ['1',   'villamos, Vizivaros - Belvaros, suru forgalom'],
            ['2',   'villamos, Jozsefvaros - Koebanya, hosszu varosi szakasz'],
            ['4-6', 'villamos, SURU kozos palya - a kovetesi ido vizsgalati vonala'],
            ['4',   'villamos (4-6 kozos palya), betetjarat'],
            ['6',   'villamos (4-6 kozos palya), betetjarat'],
            ['47',  'villamos, budai oldal, Deak ter - buda'],
            ['51',  'villamos, Csepel - Pesterzsebet, Duna-tuli szakasz'],
            ['7',   'busz, Nagykorut, a legforgalmasabb buszvonal'],
            ['8E',  'busz, Keleti - Kelenfold, E-jelzes (csucsidoben suru)'],
            ['105', 'busz, Belvaros - Apadhid, atos szakaszok'],
            ['70',  'trolibusz, Kossuth Lajos utca - Zuglo'],
            ['72',  'trolibusz, Zugloi korut'],
            ['79',  'trolibusz, Del-Pest osszekoto'],
        ];

        foreach ($routes as [$short, $note]) {
            DB::table('kfg_chosen_route')->updateOrInsert(
                ['route_short_name' => $short],
                ['note' => $note]
            );
        }
    }
}
