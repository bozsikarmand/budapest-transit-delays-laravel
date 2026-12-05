<?php

namespace App\Services\Kfg;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use PDO;

/**
 * BKK FUTAR feed-letolto (Oracle: kfg_fetch csomag portja).
 *
 * Szabalyok:
 *  - egy kiesett lekerdezes SOSEM allitja le a gyujtot: minden hiba naplozva,
 *    a metodus nem dob kivetelt kifele;
 *  - a payload valtozatlanul tarolodik (nyers reteg);
 *  - ket szintu dedup: fetch elotti (feed_type, feed_timestamp) ellenorzes +
 *    reszleges unique index a kfg_rt_raw-on;
 *  - az API kulcs sosem kerul hibauzenetbe / naploba.
 */
class BkkFetcher
{
    public const FEED_TRIP_UPDATES = 'TRIP_UPDATES';

    public const FEED_VEHICLE_POSITIONS = 'VEHICLE_POSITIONS';

    public const FEED_ALERTS = 'ALERTS';

    public const FEED_GTFS_ZIP = 'GTFS_ZIP';

    public const FEED_WEATHER = 'WEATHER';

    public function __construct(private ConfigService $config) {}

    public function apiKeyConfigured(): bool
    {
        return ! empty($this->config->bkkApiKey());
    }

    /**
     * Egy RT feed letoltese es nyers tarolasa. Visszater: 'NEW' | 'DUPLICATE' | 'ERROR'.
     */
    public function fetchRtFeed(string $feedType): string
    {
        try {
            $url = $this->config->feedUrl($feedType);
            if (! $url) {
                return $this->logRaw($feedType, null, null, null, 'KFG config hianyzik: URL_'.$feedType);
            }

            $keyParam = $this->config->get('API_KEY_PARAM', 'key');
            $fullUrl = $url.'?'.$keyParam.'='.$this->config->bkkApiKey();

            try {
                $response = Http::timeout(20)->withHeaders(['Accept' => '*/*'])->get($fullUrl);
                $status = $response->status();
                $payload = $status === 200 ? $response->body() : null;
                $error = $status === 200 ? null : 'HTTP '.$status;
            } catch (\Throwable $e) {
                $status = null;
                $payload = null;
                $error = 'HTTP/SSL hiba: '.$e->getMessage(); // URL/kulcs nelkul!
            }

            $feedTs = null;
            if ($payload !== null && $payload !== '') {
                $feedTs = GtfsRealtimeDecoder::extractFeedTimestamp($payload);
            }

            // Fetch-szintu dedup: ismert feed_timestamp ujboli letoltese
            if ($error === null && $feedTs !== null) {
                $exists = DB::table('kfg_rt_raw')
                    ->where('feed_type', $feedType)
                    ->where('feed_timestamp', $feedTs)
                    ->where('parse_status', '<>', 'DUPLICATE')
                    ->exists();

                if ($exists) {
                    $this->insertRaw($feedType, $status, $feedTs, null, null, 'DUPLICATE');

                    return 'DUPLICATE';
                }
            }

            if ($error !== null || $feedTs === null) {
                $this->insertRaw($feedType, $status, $feedTs, null, null, 'ERROR',
                    $error ?? 'A feed_timestamp nem dekodolhato');

                return 'ERROR';
            }

            $this->insertRaw($feedType, $status, $feedTs, $payload, strlen($payload), 'NEW');

            return 'NEW';
        } catch (\Throwable $e) {
            // Vegso menedek: a fetch sosem dob kivetelt az utemezo fele
            try {
                $this->insertRaw($feedType, null, null, null, null, 'ERROR',
                    'Varatlan fetch hiba: '.$e->getMessage());
            } catch (\Throwable) {
                // meg a naplozas is elhasalt - nincs mit tenni
            }

            return 'ERROR';
        }
    }

    /** Statikus GTFS zip letoltese (kulcs nelkul, nyilvanos). */
    public function fetchStaticGtfs(): string
    {
        try {
            $url = $this->config->get('URL_GTFS_ZIP');
            if (! $url) {
                return $this->logRaw(self::FEED_GTFS_ZIP, null, null, null, 'KFG config hianyzik: URL_GTFS_ZIP');
            }

            try {
                $response = Http::timeout(120)->withHeaders(['Accept' => '*/*'])->get($url);
                $status = $response->status();
                $payload = $status === 200 ? $response->body() : null;
                $error = $status === 200 ? null : 'HTTP '.$status;
            } catch (\Throwable $e) {
                $status = null;
                $payload = null;
                $error = 'HTTP/SSL hiba: '.$e->getMessage();
            }

            if ($error !== null || $payload === null) {
                $this->insertRaw(self::FEED_GTFS_ZIP, $status, null, null, null, 'ERROR', $error ?? 'ures valasz');

                return 'ERROR';
            }

            $this->insertRaw(self::FEED_GTFS_ZIP, $status, null, $payload, strlen($payload), 'NEW');

            return 'NEW';
        } catch (\Throwable $e) {
            try {
                $this->insertRaw(self::FEED_GTFS_ZIP, null, null, null, null, 'ERROR',
                    'Varatlan fetch hiba: '.$e->getMessage());
            } catch (\Throwable) {
            }

            return 'ERROR';
        }
    }

    /**
     * Idojaras (open-meteo, kulcs nelkul) - orankent Budapest.
     * A nap/ora a HELYI (Budapest) ido szerint (igy joinol a BP-i napokhoz).
     */
    public function fetchWeather(int $days = 3): bool
    {
        $url = 'https://api.open-meteo.com/v1/forecast?latitude=47.4979&longitude=19.0402'
            .'&hourly=precipitation,temperature_2m&timezone=Europe%2FBudapest'
            .'&past_days='.min($days, 90);

        try {
            $response = Http::timeout(30)->withHeaders(['Accept' => 'application/json'])->get($url);
            if (! $response->ok()) {
                $this->insertRaw(self::FEED_WEATHER, $response->status(), null, null, null, 'ERROR', 'HTTP '.$response->status());

                return false;
            }

            $hourly = $response->json('hourly') ?? [];
            $times = $hourly['time'] ?? [];
            $precip = $hourly['precipitation'] ?? [];
            $temps = $hourly['temperature_2m'] ?? [];

            foreach ($times as $i => $iso) {
                // $iso: "2026-10-19T14:00" (Budapest helyi ido)
                $nap = substr($iso, 0, 10);
                $ora = (int) substr($iso, 11, 2);
                DB::table('kfg_weather_hour')->updateOrInsert(
                    ['nap' => $nap, 'ora' => $ora],
                    ['precip_mm' => $precip[$i] ?? null, 'temp_c' => $temps[$i] ?? null]
                );
            }

            $this->insertRaw(self::FEED_WEATHER, 200, null, null, null, 'OK');

            return true;
        } catch (\Throwable $e) {
            try {
                $this->insertRaw(self::FEED_WEATHER, null, null, null, null, 'ERROR', 'HTTP/SSL hiba: '.$e->getMessage());
            } catch (\Throwable) {
            }

            return false;
        }
    }

    /**
     * Kulso API-k egeszsegugy probai (KFG_PROBE_APIS portja).
     * Egy kiesett szolgaltatas nem allitja le a tobbit.
     */
    public function probeApis(): void
    {
        $ntfyTopic = trim((string) $this->config->get('NTFY_TOPIC', ''));

        $probes = [
            'GROQ' => [
                'url' => 'https://api.groq.com/openai/v1/models',
                'accept_401' => true,
            ],
            'NTFY' => [
                'url' => rtrim($this->config->get('NTFY_BASE_URL', 'https://ntfy.sh'), '/')
                    .'/'.$ntfyTopic.'/json?poll=1',
                'accept_401' => false,
            ],
            'OPENMETEO' => [
                'url' => 'https://api.open-meteo.com/v1/forecast?latitude=47.4979&longitude=19.0402&current=temperature_2m',
                'accept_401' => false,
            ],
        ];

        // ntfy topic nelkul a csatorna ki van kapcsolva - nincs mit probalni
        if ($ntfyTopic === '') {
            unset($probes['NTFY']);
        }

        foreach ($probes as $service => $probe) {
            try {
                $start = microtime(true);
                $response = Http::timeout(20)->get($probe['url']);
                $latency = (int) round((microtime(true) - $start) * 1000);
                $status = $response->status();

                $ok = ($status >= 200 && $status < 300)
                    || ($probe['accept_401'] && $status === 401);

                $note = $probe['accept_401'] && $status === 401
                    ? 'elerheto (401: az auth az app oldalan ellenorzott)'
                    : null;

                $this->insertApiStatus($service, $status, $latency, $ok, $note);
            } catch (\Throwable $e) {
                try {
                    $this->insertApiStatus($service, null, null, false, 'hiba: '.$e->getMessage());
                } catch (\Throwable) {
                }
            }
        }
    }

    private function insertApiStatus(string $service, ?int $status, ?int $latency, bool $ok, ?string $note): void
    {
        DB::table('kfg_api_status')->insert([
            'service' => $service,
            'checked_at' => now()->utc(),
            'http_status' => $status,
            'latency_ms' => $latency,
            'ok_flag' => $ok,
            'note' => $note ? substr($note, 0, 400) : null,
        ]);
    }

    private function insertRaw(string $feedType, ?int $httpStatus, ?int $feedTs, ?string $payload, ?int $bytes, string $parseStatus, ?string $error = null): void
    {
        // A payload bytea: a pgsql driver a sima string-kotesnel szoveg-kent
        // kuldi, es a text->bytea konverzio az elso NUL-bajtnal elvagja
        // (a zip fejlec 5. bajta utan NUL -> 70 MB-bol 5 bajt lett). A
        // PDO::PARAM_LOB binaris formatumban kuldi - igy round-trip biztos.
        $pdo = DB::connection()->getPdo();
        $stmt = $pdo->prepare(
            'insert into kfg_rt_raw
               (feed_type, fetched_at, http_status, feed_timestamp, payload, payload_bytes, error_msg, parse_status)
             values (?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $stmt->bindValue(1, $feedType);
        $stmt->bindValue(2, now()->utc()->format('Y-m-d H:i:s'));
        $stmt->bindValue(3, $httpStatus, $httpStatus === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
        $stmt->bindValue(4, $feedTs, $feedTs === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
        $stmt->bindValue(5, $payload, $payload === null ? PDO::PARAM_NULL : PDO::PARAM_LOB);
        $stmt->bindValue(6, $bytes, $bytes === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
        $stmt->bindValue(7, $error === null ? null : substr($error, 0, 4000));
        $stmt->bindValue(8, $parseStatus);
        $stmt->execute();
    }

    private function logRaw(string $feedType, ?int $status, ?int $feedTs, ?string $payload, string $error): string
    {
        $this->insertRaw($feedType, $status, $feedTs, $payload, $payload ? strlen($payload) : null, 'ERROR', $error);

        return 'ERROR';
    }
}
