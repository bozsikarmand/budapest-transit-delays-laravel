<?php

namespace Database\Seeders;

use App\Services\Kfg\BkkFetcher;
use App\Services\Kfg\ConfigService;
use App\Services\Kfg\MetricsBuilder;
use Carbon\Carbon;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Kulcs nelkuli DEMO-adat: szintetikus, determinisztikus (fix seed) nehany
 * nap a 12+1 valasztott vonalra, hogy minden oldal diagramot/tablat mutasson
 * BKK API-kulcs nelkul is.
 *
 * - Az adat KITALALT: nem valodi BKK-meres, nincs benne valodi API-valasz.
 * - Az elsodleges aggregatumokat (ora, kovetes, hianyzo jarat, megallo,
 *   becsles, idojaras) a generator irja; a szarmaztatott tablakat (napi
 *   pontszam, riasztas, zavar-hatas, digest, elorejelzesek) a valodi
 *   MetricsBuilder epiti beloluk - ugyanaz a kod, mint eles futasban.
 * - A datumok a futtatas napjahoz igazodnak ("ma" + az elozo napok).
 * - A DEMO_MODE=1 jelzo (kfg_config) leallitja az utemezett gyujtest es az
 *   ertesiteseket. Inditas: php artisan kfg:demo
 */
class DemoSeeder extends Seeder
{
    public const SEED = 20260101;

    /** A torlendo adattablak (gyerek-tablak elol, az FK-k miatt). */
    public const TABLES = [
        'kfg_alert_impact', 'kfg_rt_alert_entity', 'kfg_rt_alert', 'kfg_rt_trip_update',
        'kfg_rt_stop_time_update', 'kfg_rt_vehicle_position', 'kfg_gtfs_load', 'kfg_rt_raw',
        'kfg_agg_route_hour', 'kfg_agg_route_day', 'kfg_agg_stop_hour', 'kfg_agg_stop_day',
        'kfg_agg_headway', 'kfg_agg_missing', 'kfg_agg_scheduled', 'kfg_agg_forecast',
        'kfg_alert_feed', 'kfg_trip_map', 'kfg_weather_hour', 'kfg_pred_next', 'kfg_pred_headway',
        'kfg_pred_stop', 'kfg_daily_digest', 'kfg_api_status',
        'kfg_st_stop_time', 'kfg_st_trip', 'kfg_st_calendar', 'kfg_st_calendar_dates',
        'kfg_st_stop', 'kfg_st_route',
    ];

    /** Megallok: id => [nev, lat, lon] (kozelito budapesti koordinatak). */
    private const STOPS = [
        'D01' => ['Kelenföld vasútállomás', 47.4646, 19.0201],
        'D02' => ['Etele út / Fehérvári út', 47.4636, 19.0430],
        'D03' => ['Infopark', 47.4700, 19.0560],
        'D04' => ['Népliget', 47.4777, 19.0948],
        'D05' => ['Puskás Ferenc Stadion', 47.5004, 19.1027],
        'D06' => ['Árpád híd', 47.5363, 19.0629],
        'D07' => ['Jászai Mari tér', 47.5129, 19.0480],
        'D08' => ['Kossuth Lajos tér', 47.5070, 19.0470],
        'D09' => ['Vigadó tér', 47.4960, 19.0480],
        'D10' => ['Fővám tér', 47.4870, 19.0580],
        'D11' => ['Zsil utca', 47.4810, 19.0630],
        'D12' => ['Közvágóhíd', 47.4720, 19.0731],
        'D13' => ['Széll Kálmán tér', 47.5075, 19.0236],
        'D14' => ['Margit híd, budai hídfő', 47.5115, 19.0390],
        'D15' => ['Oktogon', 47.5056, 19.0636],
        'D16' => ['Blaha Lujza tér', 47.4964, 19.0704],
        'D17' => ['Corvin-negyed', 47.4864, 19.0705],
        'D18' => ['Újbuda-központ', 47.4744, 19.0475],
        'D19' => ['Deák Ferenc tér', 47.4975, 19.0544],
        'D20' => ['Kálvin tér', 47.4895, 19.0615],
        'D21' => ['Szent Gellért tér', 47.4840, 19.0530],
        'D22' => ['Móricz Zsigmond körtér', 47.4778, 19.0464],
        'D23' => ['Budafok, Városház tér', 47.4310, 19.0350],
        'D24' => ['Csepel, Szent Imre tér', 47.4290, 19.0700],
        'D25' => ['Csepel, Karácsony Sándor utca', 47.4330, 19.0830],
        'D26' => ['Pesterzsébet, Határ út', 47.4450, 19.1050],
        'D27' => ['Pesterzsébet, Baross utca', 47.4360, 19.1120],
        'D28' => ['Bosnyák tér', 47.5130, 19.1160],
        'D29' => ['Keleti pályaudvar', 47.5005, 19.0838],
        'D30' => ['Astoria', 47.4935, 19.0605],
        'D31' => ['Albertfalva', 47.4470, 19.0370],
        'D32' => ['Kosztolányi Dezső tér', 47.4736, 19.0390],
        'D33' => ['Clark Ádám tér', 47.4985, 19.0402],
        'D34' => ['Apor Vilmos tér', 47.4970, 19.0130],
        'D35' => ['Gyöngyvirág út', 47.4990, 18.9800],
        'D36' => ['Szondi utca', 47.5110, 19.0650],
        'D37' => ['Thököly út', 47.5070, 19.0900],
        'D38' => ['Erzsébet királyné útja', 47.5200, 19.1000],
        'D39' => ['Zugló vasútállomás', 47.5160, 19.1050],
        'D40' => ['Arany János utca', 47.5030, 19.0560],
        'D41' => ['Hungária körút', 47.4950, 19.1030],
        'D42' => ['Ferencváros vasútállomás', 47.4690, 19.0880],
    ];

    /**
     * Vonalak: rovid nev => [route_type, hosszu nev, alap medián kesés (mp),
     * kovetesi ido (mp), megallok]. 0 = villamos, 3 = busz, 11 = troli.
     */
    private const ROUTES = [
        '1' => [0, 'Kelenföld vasútállomás – Árpád híd', 110, 360, ['D01', 'D02', 'D03', 'D04', 'D05', 'D06']],
        '2' => [0, 'Jászai Mari tér – Közvágóhíd', 60, 480, ['D07', 'D08', 'D09', 'D10', 'D11', 'D12']],
        '4-6' => [0, 'Széll Kálmán tér – Újbuda-központ (közös pálya)', 95, 150, ['D13', 'D14', 'D15', 'D16', 'D17', 'D18']],
        '4' => [0, 'Széll Kálmán tér – Újbuda-központ', 115, 600, ['D13', 'D14', 'D15', 'D16', 'D17', 'D18']],
        '6' => [0, 'Széll Kálmán tér – Móricz Zsigmond körtér', 100, 300, ['D13', 'D14', 'D15', 'D16', 'D17', 'D22']],
        '47' => [0, 'Deák Ferenc tér – Budafok, Városház tér', 140, 480, ['D19', 'D20', 'D21', 'D22', 'D23']],
        '51' => [0, 'Csepel – Pesterzsébet', 80, 900, ['D24', 'D25', 'D26', 'D27']],
        '7' => [3, 'Bosnyák tér – Albertfalva', 230, 240, ['D28', 'D29', 'D16', 'D30', 'D21', 'D18', 'D31']],
        '8E' => [3, 'Keleti pályaudvar – Kelenföld vasútállomás', 190, 420, ['D29', 'D30', 'D21', 'D32', 'D01']],
        '105' => [3, 'Deák Ferenc tér – Gyöngyvirág út', 260, 600, ['D19', 'D33', 'D34', 'D35']],
        '70' => [11, 'Kossuth Lajos tér – Erzsébet királyné útja', 150, 540, ['D08', 'D36', 'D37', 'D38']],
        '72' => [11, 'Arany János utca – Zugló vasútállomás', 130, 600, ['D40', 'D36', 'D37', 'D39']],
        '79' => [11, 'Keleti pályaudvar – Ferencváros vasútállomás', 170, 600, ['D29', 'D41', 'D04', 'D42']],
    ];

    private const ALERT_TEXTS = [
        'Forgalmi akadály miatt késések a(z) :v vonalon',
        'Járműhiba miatt ritkábban járnak a(z) :v járatai',
        'Pályakarbantartás: lassújel a(z) :v vonalán',
        'Rendezvény miatt terelés a(z) :v vonalon',
    ];

    /** Napok szama (ma + az elozo napok). */
    public int $days = 7;

    /** @var array<string, string> rovid nev => route_id */
    private array $routeIds = [];

    public function run(): void
    {
        mt_srand(self::SEED);

        if (! DB::table('kfg_chosen_route')->exists()) {
            $this->call(KfgSeeder::class);
        }

        // A jelzo elobb kell, mint a MetricsBuilder: demo-modban nincs ertesites
        app(ConfigService::class)->set('DEMO_MODE', '1');

        DB::transaction(function () {
            self::wipe();
            $this->loadStatic();

            $today = MetricsBuilder::todayBp();
            $nowHour = (int) now()->setTimezone('Europe/Budapest')->format('H');
            $alertRows = [];

            for ($i = $this->days - 1; $i >= 0; $i--) {
                $nap = Carbon::parse($today)->subDays($i)->toDateString();
                // ma: a mostani oraig, de legalabb delig (ejjel is legyen mit mutatni)
                $lastHour = $i === 0 ? min(23, max($nowHour, 12)) : 23;
                $this->generateDay($nap, $i, $lastHour, $i === 0, $alertRows);
            }

            $this->generateRawAndLive();
            $this->insertAlerts($alertRows);
            $this->generateApiStatus();
            $this->buildDerived($today);
        });
    }

    /** Minden adattabla uritese (a konfiguracio es a valasztott vonalak maradnak). */
    public static function wipe(): void
    {
        foreach (self::TABLES as $table) {
            DB::table($table)->delete();
        }
        DB::table('kfg_chosen_route')->update(['route_id' => null]);
    }

    // ------------------------------------------------------------------

    private function loadStatic(): void
    {
        $stops = [];
        foreach (self::STOPS as $id => [$name, $lat, $lon]) {
            $stops[] = ['stop_id' => $id, 'stop_name' => $name, 'stop_lat' => $lat, 'stop_lon' => $lon];
        }
        $this->insert('kfg_st_stop', $stops);

        foreach (self::ROUTES as $short => [$type, $long]) {
            $routeId = 'DEMO-'.$short;
            $this->routeIds[$short] = $routeId;
            DB::table('kfg_st_route')->insert([
                'route_id' => $routeId, 'agency_id' => 'DEMO',
                'route_short_name' => $short, 'route_long_name' => $long, 'route_type' => $type,
            ]);
            DB::table('kfg_chosen_route')->where('route_short_name', $short)->update(['route_id' => $routeId]);
        }
    }

    /** Napszak-profil: reggeli es delutani csucs. */
    private static function profile(int $ora): float
    {
        return 1 + 0.6 * exp(-(($ora - 8) ** 2) / 3) + 0.7 * exp(-(($ora - 17) ** 2) / 4) - ($ora >= 21 ? 0.2 : 0);
    }

    private static function rnd(float $min = 0.0, float $max = 1.0): float
    {
        return $min + mt_rand() / mt_getrandmax() * ($max - $min);
    }

    private static function bpToUtc(string $nap, int $ora, int $perc = 0): string
    {
        return Carbon::parse(sprintf('%s %02d:%02d:00', $nap, $ora, $perc), 'Europe/Budapest')
            ->utc()->format('Y-m-d H:i:s');
    }

    /**
     * Egy nap elsodleges aggregatumai.
     *
     * @param  array<int, array{route: string, nap: string, ora: int, text: string}>  $alertRows
     */
    private function generateDay(string $nap, int $dayIndex, int $lastHour, bool $isToday, array &$alertRows): void
    {
        $hours = range(4, $lastHour);

        // Idojaras: decemberi homerseklet, nehany napon delutani eso
        $rain = [];
        if (self::rnd() < 0.45) {
            $start = mt_rand(11, 17);
            foreach (range($start, $start + mt_rand(1, 3)) as $h) {
                $rain[$h] = round(self::rnd(0.2, 2.8), 1);
            }
        }
        $weather = [];
        foreach (range(0, $isToday ? $lastHour : 23) as $h) {
            $weather[] = [
                'nap' => $nap, 'ora' => $h,
                'precip_mm' => $rain[$h] ?? 0,
                'temp_c' => round(1.5 + 3.5 * sin(($h - 9) / 24 * 2 * M_PI) + self::rnd(-1, 1), 1),
            ];
        }
        $this->insert('kfg_weather_hour', $weather);

        // Zavarok: naponta 1-2 a valasztott vonalakon (az ora rosszabb lesz)
        $zavarok = [];
        $shorts = array_keys(self::ROUTES);
        foreach (range(1, mt_rand(1, 2)) as $_) {
            $short = $shorts[mt_rand(0, count($shorts) - 1)];
            $ora = mt_rand(7, min(19, $lastHour));
            $zavarok[$short.'|'.$ora] = true;
            $alertRows[] = [
                'route' => $short, 'nap' => $nap, 'ora' => $ora,
                'text' => str_replace(':v', $short, self::ALERT_TEXTS[mt_rand(0, count(self::ALERT_TEXTS) - 1)]),
            ];
        }

        $dayFactor = self::rnd(0.85, 1.2) * ($dayIndex === 2 ? 1.3 : 1.0); // egy rosszabb nap a sorban
        $routeHour = $missing = $forecast = $headway = $stopDay = $stopHour = [];

        foreach (self::ROUTES as $short => [$type, $long, $base, $hw, $stops]) {
            $routeId = $this->routeIds[$short];
            $routeDayFactor = self::rnd(0.8, 1.25);
            $medians = [];

            foreach ($hours as $h) {
                $p = self::profile($h);
                $median = $base * 0.75 * $p * $dayFactor * $routeDayFactor
                    * (1 + 0.15 * ($rain[$h] ?? 0)) * self::rnd(0.85, 1.15);
                if (isset($zavarok[$short.'|'.$h]) || self::rnd() < 0.02) {
                    $median *= self::rnd(2.0, 2.6); // kiugro ora (zavar vagy veletlen)
                }
                $medians[$h] = $median;
                $trips = max(1, (int) round(3600 / $hw * min($p, 1.4)));

                $routeHour[] = [
                    'route_id' => $routeId, 'nap' => $nap, 'ora' => $h,
                    'obs_count' => $trips * count($stops) * mt_rand(4, 7),
                    'tu_count' => $trips * 2,
                    'median_dep_delay' => round($median, 1),
                    'p90_dep_delay' => round($median * 2.1 + self::rnd(60, 150), 1),
                    'avg_dep_delay' => round($median * 1.15 + 15, 1),
                    // zavaros oraban a >5 perces arany ugrik meg (ebbol lesz riasztas)
                    'pct_dep_gt5' => round(max(0.5, min(85, ($median - 30) / 9 + self::rnd(-2, 2)
                        + (isset($zavarok[$short.'|'.$h]) ? 30 : 0))), 1),
                ];

                $tervezett = $trips * 2;
                $r = self::rnd();
                $hiany = $r < 0.7 ? 0 : ($r < 0.92 ? 1 : mt_rand(2, 3));
                $hiany = min($hiany, $tervezett);
                $missing[] = [
                    'route_id' => $routeId, 'nap' => $nap, 'ora' => $h,
                    'scheduled_trips' => $tervezett, 'observed_trips' => $tervezett - $hiany,
                    'missing_trips' => $hiany, 'obs_count' => $trips * 2 * mt_rand(8, 15),
                ];

                $err = 35 + $median * 0.22 + self::rnd(0, 30);
                $forecast[] = [
                    'route_id' => $routeId, 'nap' => $nap, 'ora' => $h,
                    'med_abs_err_s' => round($err, 1), 'avg_abs_err_s' => round($err * 1.3, 1),
                    'within_1min_pct' => round(max(15, min(95, 100 - $err * 0.55 + self::rnd(-5, 5))), 1),
                    'obs_count' => mt_rand(20, 120),
                ];

                foreach ([0, 15, 30, 45] as $perc) {
                    foreach ([0, 1] as $dir) {
                        $avg = $hw * self::rnd(0.9, 1.15);
                        $cv = max(0.05, min(1.2, 0.15 + 0.3 * ($p - 1) + self::rnd(0, 0.25)
                            + ($short === '4-6' ? 0.1 : 0) + (isset($zavarok[$short.'|'.$h]) ? 0.4 : 0)));
                        $headway[] = [
                            'route_id' => $routeId, 'nap' => $nap,
                            'slot' => self::bpToUtc($nap, $h, $perc), 'direction_id' => $dir,
                            'headway_avg_s' => round($avg, 1), 'headway_stddev_s' => round($avg * $cv, 1),
                            'cv' => round($cv, 3), 'extra_wait_s' => round($avg / 2 * $cv ** 2, 1),
                            'events_count' => max(2, (int) round(900 / $avg) + mt_rand(0, 2)),
                        ];
                    }
                }
            }

            // Megallok: a keses a vonal menten halmozodik
            $napiMedian = array_sum($medians) / count($medians);
            $n = count($stops);
            foreach ($stops as $k => $stopId) {
                $f = 0.5 + $k / max(1, $n - 1);
                $avg = $napiMedian * $f * self::rnd(0.9, 1.1);
                $stopDay[] = [
                    'route_id' => $routeId, 'nap' => $nap, 'stop_id' => $stopId,
                    'obs_count' => mt_rand(60, 320),
                    'avg_keses_s' => round($avg, 1), 'median_keses_s' => round($avg * 0.9, 1),
                    'p90_keses_s' => round($avg * 2.2 + 60, 1),
                    'pct_gt5' => round(max(0.5, min(85, ($avg - 30) / 9)), 1),
                ];
                if ($isToday) {
                    foreach ($hours as $h) {
                        $ah = $medians[$h] * $f * self::rnd(0.9, 1.1);
                        $stopHour[] = [
                            'route_id' => $routeId, 'nap' => $nap, 'ora' => $h, 'stop_id' => $stopId,
                            'obs_count' => mt_rand(8, 30),
                            'avg_keses_s' => round($ah, 1), 'median_keses_s' => round($ah * 0.9, 1),
                            'p90_keses_s' => round($ah * 2.2 + 60, 1),
                            'pct_gt5' => round(max(0.5, min(85, ($ah - 30) / 9)), 1),
                        ];
                    }
                }
            }
        }

        $this->insert('kfg_agg_route_hour', $routeHour);
        $this->insert('kfg_agg_missing', $missing);
        $this->insert('kfg_agg_forecast', $forecast);
        $this->insert('kfg_agg_headway', $headway);
        $this->insert('kfg_agg_stop_day', $stopDay);
        $this->insert('kfg_agg_stop_hour', $stopHour);
    }

    /**
     * Nyers fetch-naplo (payload nelkul) az utolso 6 orara egy 9 perces
     * lyukkal, plusz az utolso 20 perc jarmupoziciok es TU-sorai.
     */
    private function generateRawAndLive(): void
    {
        $now = now()->utc()->startOfMinute();
        $gapFrom = 200;
        $gapTo = 191; // 9 perc kiesett (adatminoseg + folyamatossag demo)
        $rows = [];

        for ($m = 360; $m >= 21; $m--) {
            if ($m <= $gapFrom && $m >= $gapTo) {
                continue;
            }
            $t = $now->copy()->subMinutes($m)->addSeconds(mt_rand(1, 20))->format('Y-m-d H:i:s');
            foreach ([BkkFetcher::FEED_TRIP_UPDATES, BkkFetcher::FEED_VEHICLE_POSITIONS] as $feed) {
                $rows[] = $this->rawRow($feed, $t, self::rnd() < 0.006 ? 503 : 200);
            }
            if ($m % 5 === 0) {
                $rows[] = $this->rawRow(BkkFetcher::FEED_ALERTS, $t, 200);
            }
        }
        $this->insert('kfg_rt_raw', $rows);

        // Statikus GTFS zip: a legutobbi 03:40-es letoltes
        $zip = Carbon::parse(MetricsBuilder::todayBp().' 03:40:00', 'Europe/Budapest')->utc();
        if ($zip->greaterThan($now)) {
            $zip->subDay();
        }
        $this->insert('kfg_rt_raw', [$this->rawRow(BkkFetcher::FEED_GTFS_ZIP, $zip->format('Y-m-d H:i:s'), 200, 74_000_000)]);

        // Az utolso 20 perc: percenkent TU + VP sor, jarmuvekkel a vonalak menten
        for ($m = 20; $m >= 0; $m--) {
            $t = $now->copy()->subMinutes($m)->addSeconds(5)->format('Y-m-d H:i:s');
            $tuRaw = DB::table('kfg_rt_raw')->insertGetId($this->rawRow(BkkFetcher::FEED_TRIP_UPDATES, $t, 200), 'raw_id');
            $vpRaw = DB::table('kfg_rt_raw')->insertGetId($this->rawRow(BkkFetcher::FEED_VEHICLE_POSITIONS, $t, 200), 'raw_id');

            $vp = $tu = [];
            foreach (self::ROUTES as $short => [$type, $long, $base, $hw, $stops]) {
                foreach ([0, 1, 2] as $v) {
                    $tripId = 'DEMO-'.$short.'-T'.$v;
                    $vehicleId = 'DEMO-'.$short.'-V'.$v;
                    [$lat, $lon, $stopId] = self::along($stops, fmod($v / 3 + (20 - $m) * 0.012, 1.0));
                    $vp[] = [
                        'raw_id' => $vpRaw, 'entity_id' => $vehicleId, 'trip_id' => $tripId,
                        'route_id' => $this->routeIds[$short], 'direction_id' => $v % 2,
                        'vehicle_id' => $vehicleId, 'vehicle_label' => 'D'.(100 + $v),
                        'latitude' => round($lat, 6), 'longitude' => round($lon, 6),
                        'stop_id' => $stopId, 'current_status' => 2, 'observed_at' => $t,
                    ];
                    $tu[] = [
                        'raw_id' => $tuRaw, 'entity_id' => $tripId, 'trip_id' => $tripId,
                        'route_id' => $this->routeIds[$short], 'direction_id' => $v % 2,
                        'vehicle_id' => $vehicleId, 'tu_delay' => (int) round($base * self::rnd(0.5, 1.6)),
                        'observed_at' => $t,
                    ];
                }
            }
            $this->insert('kfg_rt_vehicle_position', $vp);
            $this->insert('kfg_rt_trip_update', $tu);
        }
    }

    /** @return array<string, mixed> */
    private function rawRow(string $feed, string $fetchedAt, int $status, ?int $bytes = null): array
    {
        $bytes ??= match ($feed) {
            BkkFetcher::FEED_TRIP_UPDATES => mt_rand(380_000, 460_000),
            BkkFetcher::FEED_VEHICLE_POSITIONS => mt_rand(95_000, 130_000),
            default => mt_rand(8_000, 15_000),
        };

        return [
            'feed_type' => $feed, 'fetched_at' => $fetchedAt,
            'http_status' => $status,
            'feed_timestamp' => $status === 200 ? Carbon::parse($fetchedAt, 'UTC')->getTimestamp() : null,
            'payload' => null, 'payload_bytes' => $status === 200 ? $bytes : null,
            'error_msg' => $status === 200 ? null : 'HTTP '.$status.' (demo)',
            'parse_status' => $status === 200 ? 'OK' : 'ERROR',
            'parsed_at' => $fetchedAt, 'entities_count' => null, 'skipped_count' => null,
        ];
    }

    /**
     * Pont a megallok kozti torottvonalon (0..1 aranynal).
     *
     * @return array{0: float, 1: float, 2: string}
     */
    private static function along(array $stops, float $t): array
    {
        $seg = $t * (count($stops) - 1);
        $i = min((int) floor($seg), count($stops) - 2);
        $f = $seg - $i;
        [, $lat1, $lon1] = self::STOPS[$stops[$i]];
        [, $lat2, $lon2] = self::STOPS[$stops[$i + 1]];

        return [$lat1 + ($lat2 - $lat1) * $f, $lon1 + ($lon2 - $lon1) * $f, $stops[$i + 1]];
    }

    /** @param  array<int, array{route: string, nap: string, ora: int, text: string}>  $alertRows */
    private function insertAlerts(array $alertRows): void
    {
        foreach ($alertRows as $k => $a) {
            // a masodperc kulonbozik a percenkenti soroketol (1-20 mp): egyedi feed_timestamp
            $t = Carbon::parse(self::bpToUtc($a['nap'], $a['ora'], 20), 'UTC')
                ->addSeconds(30 + $k % 30)->format('Y-m-d H:i:s');
            if ($t > now()->utc()->format('Y-m-d H:i:s')) {
                continue; // a jovobe eso zavart nem rogzitjuk
            }
            $rawId = DB::table('kfg_rt_raw')->insertGetId($this->rawRow(BkkFetcher::FEED_ALERTS, $t, 200), 'raw_id');
            $alertRowId = DB::table('kfg_rt_alert')->insertGetId([
                'raw_id' => $rawId, 'alert_id' => 'DEMO-ALERT-'.$k, 'cause' => 1, 'effect' => 8,
                'header_text' => $a['text'],
                'description_text' => 'Szintetikus demó-zavar (nem valódi BKK-közlemény).',
                'observed_at' => $t,
            ], 'alert_row_id');
            DB::table('kfg_rt_alert_entity')->insert([
                'raw_id' => $rawId, 'alert_row_id' => $alertRowId, 'agency_id' => 'DEMO',
                'route_id' => $this->routeIds[$a['route']], 'affects_chosen' => true,
            ]);
        }
    }

    /** Kulso API-probak az elmult 24 orara (Groq, open-meteo). */
    private function generateApiStatus(): void
    {
        $now = now()->utc()->startOfMinute();
        $rows = [];
        for ($m = 24 * 60; $m >= 0; $m -= 15) {
            $t = $now->copy()->subMinutes($m)->format('Y-m-d H:i:s');
            $rows[] = ['service' => 'GROQ', 'checked_at' => $t, 'http_status' => 401,
                'latency_ms' => mt_rand(120, 380), 'ok_flag' => true,
                'note' => 'elerheto (401: az auth az app oldalan ellenorzott)'];
            $ok = self::rnd() > 0.02;
            $rows[] = ['service' => 'OPENMETEO', 'checked_at' => $t, 'http_status' => $ok ? 200 : 503,
                'latency_ms' => mt_rand(70, 220), 'ok_flag' => $ok, 'note' => null];
        }
        $this->insert('kfg_api_status', $rows);
    }

    /** A szarmaztatott tablak a valodi MetricsBuilderrel. */
    private function buildDerived(string $today): void
    {
        $metrics = app(MetricsBuilder::class);
        for ($i = $this->days - 1; $i >= 0; $i--) {
            $nap = Carbon::parse($today)->subDays($i)->toDateString();
            $metrics->buildRouteDay($nap);
            $metrics->buildAlerts($nap);
            $metrics->buildAlertImpact($nap);
            if ($i > 0) {
                $metrics->buildDigest($nap);
            }
        }
        $metrics->buildPrediction();
        $metrics->buildHeadwayPrediction($today);
        // ejjel (nincs mai jaratora) a delelotti adatbol josolunk, hogy a tabla ne legyen ures
        $nowHour = (int) now()->setTimezone('Europe/Budapest')->format('H');
        $metrics->buildStopPrediction($today, $nowHour >= 5 ? $nowHour : 11);
    }

    /** Darabolt beszuras (SQLite valtozo-limit). */
    private function insert(string $table, array $rows): void
    {
        foreach (array_chunk($rows, 80) as $chunk) {
            DB::table($table)->insert($chunk);
        }
    }
}
