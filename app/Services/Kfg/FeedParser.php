<?php

namespace App\Services\Kfg;

use App\Jobs\ParseRawJob;
use Illuminate\Support\Facades\DB;

/**
 * RAW -> feldolgozott atiranyito (Oracle: kfg_parse csomag portja).
 *
 * Szabalyok:
 *  - entitas-szintu hibatur'es: egy serult entitas nem allitja le a kotaget;
 *  - idempotens: a (raw_id, ...) unique kulcsok miatt az ujrafuttatas nem
 *    keletkeztet duplikatumot;
 *  - STU-szures: csak a [feed_ts - 300 mp, feed_ts + 1800 mp] ablakba eso
 *    megalloidoket taroljuk (a feed a teljes hatralevo utvonalat kuldi);
 *  - vonalszures: a kivalasztott vonalakhoz tartozo jaratok + az ismeretlen
 *    (statikus GTFS-ben nem szereplo, pl. extra) jaratok maradnak.
 */
class FeedParser
{
    /** Ablak a feed timestampjehez kepest: -5 perc .. +30 perc */
    private const STU_WINDOW_BEFORE = 300;

    private const STU_WINDOW_AFTER = 1800;

    public function __construct(
        private GtfsRealtimeDecoder $decoder,
        private GtfsStaticLoader $staticLoader,
    ) {}

    /**
     * Feldolgozatlan (NEW) nyers sorok parse-olasa, legfeljebb $limit darab.
     * A GTFS_ZIP-et kihagyja (azt a statikus betolto kezeli).
     */
    public function parsePending(int $limit = 100): int
    {
        $ids = DB::table('kfg_rt_raw')
            ->where('parse_status', 'NEW')
            ->where('feed_type', '<>', BkkFetcher::FEED_GTFS_ZIP)
            ->orderBy('raw_id')
            ->limit($limit)
            ->pluck('raw_id');

        foreach ($ids as $id) {
            $this->parseOne($id);
        }

        return $ids->count();
    }

    /**
     * A feldolgozatlan sorok queue-ba dobja (egy sor = egy job).
     * A QUEUE_CONNECTION=sync alapertelmezesnel azonnal, sorban fut -
     * a parhuzamos feldolgozashoz database/redis connection + queue:work kell.
     */
    public function dispatchPending(int $limit = 100): int
    {
        $ids = DB::table('kfg_rt_raw')
            ->where('parse_status', 'NEW')
            ->where('feed_type', '<>', BkkFetcher::FEED_GTFS_ZIP)
            ->orderBy('raw_id')
            ->limit($limit)
            ->pluck('raw_id');

        foreach ($ids as $id) {
            ParseRawJob::dispatch($id)->onQueue('kfg');
        }

        return $ids->count();
    }

    /** Egy nyers sor feldolgozasa. */
    public function parseOne(int $rawId): void
    {
        $raw = DB::table('kfg_rt_raw')->where('raw_id', $rawId)->first();
        if (! $raw || $raw->parse_status !== 'NEW') {
            return;
        }

        if ($raw->feed_type === BkkFetcher::FEED_GTFS_ZIP) {
            $this->staticLoader->loadFromRaw($rawId);

            return;
        }

        try {
            // Tranzakcio: hiba eseten az egesz parse visszagurul (nincs reszleges betoltes),
            // mint az Oracle-verzioban (rollback + ERROR statusz)
            DB::transaction(function () use ($raw, $rawId) {
                // PostgreSQL bytea eroforras-streamkent jon vissza (pgsql driver)
                $payload = is_resource($raw->payload) ? stream_get_contents($raw->payload) : $raw->payload;
                $feed = $this->decoder->decodeFeed($payload);
                $nowEpoch = $feed['header']['timestamp'] ?? time();

                // A feedben szereplo osszes trip_id osszegyujtese a lookup betoltesehez
                $tripIds = [];
                foreach ($feed['entities'] as $entity) {
                    if ($tid = $entity['trip_update']['trip']['trip_id'] ?? null) {
                        $tripIds[$tid] = true;
                    }
                    if ($tid = $entity['vehicle']['trip']['trip_id'] ?? null) {
                        $tripIds[$tid] = true;
                    }
                }
                $lookup = $this->loadLookup(array_keys($tripIds));

                $entities = 0;
                $skipped = 0;
                $corrupt = 0;
                $firstCorruptNote = null;

                foreach ($feed['entities'] as $entity) {
                    try {
                        $result = $this->parseEntity($raw, $entity, $lookup, $nowEpoch);
                        $entities += $result['parsed'];
                        $skipped += $result['skipped'];
                    } catch (\Throwable $e) {
                        // Entitas-szintu hiba: naplozzuk, a tobbi entitas megmarad
                        $corrupt++;
                        if ($firstCorruptNote === null) {
                            $firstCorruptNote = ($entity['entity_id'] ?? '?').' - '.$e->getMessage();
                        }
                    }
                }

                $note = $corrupt > 0
                    ? "{$corrupt} entitas serult (kihagyva). elso serult entitas: {$firstCorruptNote}"
                    : null;

                DB::table('kfg_rt_raw')->where('raw_id', $rawId)->update([
                    'parse_status' => 'OK',
                    'parsed_at' => now()->utc(),
                    'entities_count' => $entities,
                    'skipped_count' => $skipped,
                    'error_msg' => $note ? substr($note, 0, 4000) : null,
                ]);
            });
        } catch (\Throwable $e) {
            DB::table('kfg_rt_raw')
                ->where('raw_id', $rawId)
                ->where('parse_status', 'NEW')
                ->update([
                    'parse_status' => 'ERROR',
                    'parsed_at' => now()->utc(),
                    'error_msg' => substr('Parse hiba: '.$e->getMessage(), 0, 4000),
                ]);
        }
    }

    /** ERROR -> NEW visszaallitas es ujraparse-olas (hibas feldolgozas javitasa). */
    public function reparse(int $rawId): void
    {
        DB::table('kfg_rt_raw')
            ->where('raw_id', $rawId)
            ->where('parse_status', 'ERROR')
            ->update(['parse_status' => 'NEW', 'parsed_at' => null, 'error_msg' => null]);

        $this->parseOne($rawId);
    }

    /**
     * Lookup-tabla: kivalasztott route_id-k halmaza + trip -> route terkep.
     *
     * @return array{static_loaded: bool, chosen: array<string,bool>, trip_route: array<string,string>}
     */
    private function loadLookup(array $tripIds): array
    {
        $chosen = DB::table('kfg_chosen_route')
            ->whereNotNull('route_id')
            ->pluck('route_id')
            ->flip()
            ->map(fn () => true)
            ->all();

        $staticLoaded = DB::table('kfg_st_trip')->exists();

        $tripRoute = [];
        if ($staticLoaded && $tripIds !== []) {
            foreach (array_chunk($tripIds, 500) as $chunk) {
                $rows = DB::table('kfg_st_trip')
                    ->whereIn('trip_id', $chunk)
                    ->pluck('route_id', 'trip_id');
                foreach ($rows as $tid => $rid) {
                    $tripRoute[$tid] = $rid;
                }
            }
        }

        return ['static_loaded' => $staticLoaded, 'chosen' => $chosen, 'trip_route' => $tripRoute];
    }

    /**
     * Megtartando-e az entitas? (kfg_parse.keep_entity portja)
     * Megtartjuk, ha: meg nincs statikus betoltes / nincs trip_id / a jarat
     * nem szerepel a statikus GTFS-ben (pl. extra jarat). Kulonben csak a
     * kivalasztott vonalakhoz tartozokat.
     */
    private function keepEntity(?string $tripId, array $lookup): bool
    {
        if (! $lookup['static_loaded'] || $tripId === null) {
            return true;
        }
        $routeId = $lookup['trip_route'][$tripId] ?? null;
        if ($routeId === null) {
            return true; // ismeretlen (extra) jarat - szandekosan megtartjuk
        }

        return isset($lookup['chosen'][$routeId]);
    }

    private function routeOf(?string $tripId, array $lookup): ?string
    {
        return $tripId !== null ? ($lookup['trip_route'][$tripId] ?? null) : null;
    }

    /**
     * @return array{parsed: int, skipped: int}
     */
    private function parseEntity(object $raw, array $entity, array $lookup, int $nowEpoch): array
    {
        $parsed = 0;
        $skipped = 0;

        if ($tu = $entity['trip_update']) {
            [$p, $s] = $this->parseTripUpdate($raw, $entity, $tu, $lookup, $nowEpoch);
            $parsed += $p;
            $skipped += $s;
        }

        if ($vp = $entity['vehicle']) {
            [$p, $s] = $this->parseVehicle($raw, $entity, $vp, $lookup);
            $parsed += $p;
            $skipped += $s;
        }

        if ($alert = $entity['alert']) {
            $this->parseAlert($raw, $entity, $alert, $lookup);
            $parsed++;
        }

        return ['parsed' => $parsed, 'skipped' => $skipped];
    }

    /**
     * @return array{0: int, 1: int} [parsed, skipped]
     */
    private function parseTripUpdate(object $raw, array $entity, array $tu, array $lookup, int $nowEpoch): array
    {
        $trip = $tu['trip'] ?? [];
        $tripId = $trip['trip_id'] ?? null;

        if ($tripId === null || ! $this->keepEntity($tripId, $lookup)) {
            return [0, 1];
        }

        $routeId = $trip['route_id'] ?? $this->routeOf($tripId, $lookup);

        DB::table('kfg_rt_trip_update')->insertOrIgnore([
            'raw_id' => $raw->raw_id,
            'entity_id' => $entity['entity_id'],
            'trip_id' => $tripId,
            'route_id' => $routeId,
            'direction_id' => $trip['direction_id'] ?? null,
            'trip_start_date' => $trip['start_date'] ?? null,
            'trip_start_time' => $trip['start_time'] ?? null,
            'trip_schedule_rel' => $trip['schedule_relationship'] ?? null,
            'vehicle_id' => $tu['vehicle']['id'] ?? null,
            'vehicle_label' => $tu['vehicle']['label'] ?? null,
            'tu_timestamp' => $tu['timestamp'] ?? null,
            'tu_delay' => $tu['delay'] ?? null,
            'observed_at' => $raw->fetched_at,
        ]);

        $stuRows = [];
        $skipped = 0;
        foreach ($tu['stop_time_updates'] as $stu) {
            $eventEpoch = $stu['departure']['time'] ?? $stu['arrival']['time'] ?? null;

            // Csak a kozeli (es nem regi) megalloidoket taroljuk
            if ($eventEpoch === null
                || $eventEpoch < $nowEpoch - self::STU_WINDOW_BEFORE
                || $eventEpoch > $nowEpoch + self::STU_WINDOW_AFTER) {
                $skipped++;

                continue;
            }

            $stuRows[] = [
                'raw_id' => $raw->raw_id,
                'trip_id' => $tripId,
                'stop_sequence' => $stu['stop_sequence'],
                'stop_id' => $stu['stop_id'],
                'arrival_delay' => $stu['arrival']['delay'] ?? null,
                'arrival_time' => $stu['arrival']['time'] ?? null,
                'arrival_uncertainty' => $stu['arrival']['uncertainty'] ?? null,
                'departure_delay' => $stu['departure']['delay'] ?? null,
                'departure_time' => $stu['departure']['time'] ?? null,
                'departure_uncertainty' => $stu['departure']['uncertainty'] ?? null,
                'schedule_relationship' => $stu['schedule_relationship'],
                'sched_arrival_time' => $stu['sched_arrival_time'],
                'sched_departure_time' => $stu['sched_departure_time'],
                'observed_at' => $raw->fetched_at,
            ];
        }

        foreach (array_chunk($stuRows, 200) as $chunk) {
            DB::table('kfg_rt_stop_time_update')->insertOrIgnore($chunk);
        }

        return [1, $skipped];
    }

    /** Feeden beluli jarmu-duplikatum szures (az Oracle l_seen asszoc. tomb portja). */
    private array $seenVehicles = [];

    /**
     * @return array{0: int, 1: int} [parsed, skipped]
     */
    private function parseVehicle(object $raw, array $entity, array $vp, array $lookup): array
    {
        $vehicleId = trim((string) ($vp['vehicle']['id'] ?? $vp['vehicle']['label'] ?? ''));
        if ($vehicleId === '' || isset($this->seenVehicles[$raw->raw_id][$vehicleId])) {
            return [0, 1];
        }
        $this->seenVehicles[$raw->raw_id][$vehicleId] = true;

        $trip = $vp['trip'] ?? [];
        $tripId = $trip['trip_id'] ?? null;
        if (! $this->keepEntity($tripId, $lookup)) {
            return [0, 1];
        }

        $routeId = $trip['route_id'] ?? $this->routeOf($tripId, $lookup);

        DB::table('kfg_rt_vehicle_position')->insertOrIgnore([
            'raw_id' => $raw->raw_id,
            'entity_id' => $entity['entity_id'],
            'trip_id' => $tripId,
            'route_id' => $routeId,
            'direction_id' => $trip['direction_id'] ?? null,
            'trip_start_date' => $trip['start_date'] ?? null,
            'trip_schedule_rel' => $trip['schedule_relationship'] ?? null,
            'vehicle_id' => substr($vehicleId, 0, 64),
            'vehicle_label' => $vp['vehicle']['label'] ?? null,
            'latitude' => $vp['position']['latitude'] ?? null,
            'longitude' => $vp['position']['longitude'] ?? null,
            'bearing' => $vp['position']['bearing'] ?? null,
            'speed' => $vp['position']['speed'] ?? null,
            'current_stop_sequence' => $vp['current_stop_sequence'],
            'stop_id' => $vp['stop_id'],
            'current_status' => $vp['current_status'],
            'vp_timestamp' => $vp['timestamp'],
            'congestion_level' => $vp['congestion_level'],
            'occupancy_status' => $vp['occupancy_status'],
            'observed_at' => $raw->fetched_at,
        ]);

        return [1, 0];
    }

    private function parseAlert(object $raw, array $entity, array $alert, array $lookup): void
    {
        $alertRowId = DB::table('kfg_rt_alert')->insertGetId([
            'raw_id' => $raw->raw_id,
            'alert_id' => $entity['entity_id'],
            'cause' => $alert['cause'],
            'effect' => $alert['effect'],
            'header_text' => $alert['header_text'] ? substr($alert['header_text'], 0, 4000) : null,
            'description_text' => $alert['description_text'] ? substr($alert['description_text'], 0, 4000) : null,
            'observed_at' => $raw->fetched_at,
        ]);

        foreach ($alert['informed_entities'] as $ie) {
            try {
                DB::table('kfg_rt_alert_entity')->insert([
                    'raw_id' => $raw->raw_id,
                    'alert_row_id' => $alertRowId,
                    'agency_id' => $ie['agency_id'],
                    'route_id' => $ie['route_id'],
                    'route_type' => $ie['route_type'],
                    'trip_id' => $ie['trip_id'],
                    'stop_id' => $ie['stop_id'],
                    'affects_chosen' => isset($lookup['chosen'][$ie['route_id'] ?? '']),
                ]);
            } catch (\Throwable) {
                // serult informed entity kihagyva, az alert megmarad
            }
        }
    }
}
