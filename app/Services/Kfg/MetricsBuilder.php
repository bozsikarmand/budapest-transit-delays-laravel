<?php

namespace App\Services\Kfg;

use App\Mail\DigestMail;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;

/**
 * Aggregalt elemzesi mutatok epitese (Oracle: kfg_metrics csomag portja).
 *
 * FONTOS port-javitas (dokumentalva a METHODOLOGY.md-ben): az eredeti
 * build_route_hourly/build_forecast/build_stop_day az EGESZ napot torli es
 * epiti ujra, mikozben az STU forrastabla 4 ora utan torlodik - igy a nap
 * vegen a kora reggeli orak elvesznek. A portban az orankenti build
 * INKREMENTALIS: csak az STU-ablak altal meg fedett orakat epitik ujra,
 * a korabbi orak megmaradnak. (A 48 oras TU/VP tablakra epulo headway es
 * missing tovabbra is teljes napi ujraepites - ott az adat megvan.)
 *
 * 2026-11-04 APEX-backport:
 *  - kfg_agg_scheduled: a statikus tervezett-jaratszam naponta egyszer epul,
 *    az orankenti missing-tripsz ebbol dolgozik (APEX: a korlatozott CPU-n
 *    a statikus ujraszamolas volt az orankenti build fo koltsege).
 *  - buildAll(true) / kfg:build-full: teljes napi ujraepites (ejszakai job
 *    03:30 BP); az orankenti futas inkrementalis marad.
 *  - retencio: STU 4 ora helyett 26 ora (a teljes napi ujraepites igy latja
 *    az egesz szolgaltatasi napot), a nyers sorok metadataja 49 ora utan
 *    torlodik batch-elve (a 48 oras TU/VP child-sorok FK-ja miatt 49 az
 *    also korlat; a kfg_gtfs_load naploban marado raw_id-k vedelmeben a
 *    torles whereNotExists guardot kap).
 */
class MetricsBuilder
{
    /** >5 perc keses = 300 mp */
    public const GT5_THRESHOLD_S = 300;

    /** Riasztas: az orai >5 perc arany +20 szazalekponttal rosszabb a napi atlagnal */
    public const ALERT_PCT_DELTA = 20.0;

    /** -5 perc es +3 ora kozott fogadunk el kesest; azon kivul hibas adat */
    public const MIN_DELAY_S = -300;

    public const MAX_DELAY_S = 3 * 3600;

    public function __construct(
        private NtfyNotifier $notify,
        private WebPushService $webPush,
    ) {}

    /**
     * Ertesites minden csatornan (ntfy + in-app Web Push).
     * Egyik sem kritikus: a hivasok sosem dobnak.
     */
    private function notifyAll(string $title, string $message): void
    {
        if (app(ConfigService::class)->isDemo()) {
            return; // demo-adatrol nem megy ki ertesites
        }
        try {
            $this->notify->send($title, $message);
        } catch (\Throwable) {
            // az ertesites nem viheti el a riasztast/digestet
        }
        try {
            $this->webPush->sendToAll($title, $message);
        } catch (\Throwable) {
            // az ertesites nem viheti el a riasztast/digestet
        }
    }

    // ------------------------------------------------------------------
    // Kozos segédek
    // ------------------------------------------------------------------

    /** Ma a budapesti naptar szerint (Y-m-d). */
    public static function todayBp(): string
    {
        return now()->setTimezone('Europe/Budapest')->toDateString();
    }

    /**
     * percentile_cont (folytonos percentilis, linearis interpolacioval).
     *
     * @param  array<int, float|int>  $values  rendezetlen ertekek
     */
    public static function percentile(array $values, float $p): ?float
    {
        $n = count($values);
        if ($n === 0) {
            return null;
        }
        sort($values);
        if ($n === 1) {
            return (float) $values[0];
        }
        $rank = $p * ($n - 1);
        $lo = (int) floor($rank);
        $hi = (int) ceil($rank);
        if ($lo === $hi) {
            return (float) $values[$lo];
        }

        return $values[$lo] + ($values[$hi] - $values[$lo]) * ($rank - $lo);
    }

    /** Oracle STDDEV = minta szoras (n-1 nevezo). */
    public static function stddevSample(array $values): ?float
    {
        $n = count($values);
        if ($n < 2) {
            return null;
        }
        $mean = array_sum($values) / $n;
        $sum = 0.0;
        foreach ($values as $v) {
            $sum += ($v - $mean) ** 2;
        }

        return sqrt($sum / ($n - 1));
    }

    /**
     * Megbizhatosagi pontszam 0..100 (kfg_metrics.reliability_score portja):
     *   100 - min(atlag_keses, 600)/600*50 - (>5perc_arany%)*50/100
     * Null, ha nincs adat.
     */
    public function reliabilityScore(string $routeId, string $nap): ?float
    {
        $row = DB::table('kfg_agg_route_hour')
            ->where('route_id', $routeId)
            ->where('nap', $nap)
            ->selectRaw('avg(avg_dep_delay) as a, avg(pct_dep_gt5) as p')
            ->first();

        if (! $row || $row->a === null) {
            return null;
        }

        return round(100 - min($row->a, 600) / 600 * 50 - ($row->p ?? 0) / 100 * 50, 1);
    }

    /** A kivalasztott vonalak route_id halmaza. */
    public static function chosenRouteIds(): array
    {
        return DB::table('kfg_chosen_route')
            ->whereNotNull('route_id')
            ->pluck('route_id')
            ->all();
    }

    /**
     * Az STU-ablak altal fedett legkorabbi BP-ora az adott napon
     * (inkrementalis ujraepiteshez). Ha az ablak nem eri bele a napba: 0.
     */
    private function coveredFromHour(string $nap): int
    {
        $min = DB::table('kfg_rt_stop_time_update')->min('observed_at');
        if ($min === null) {
            $min = now()->utc()->subHours(26)->format('Y-m-d H:i:s');
        }
        $bp = Carbon::parse($min, 'UTC')->setTimezone('Europe/Budapest');
        if ($bp->toDateString() !== $nap) {
            return 0; // az ablak a nap elott kezdodik - a teljes nap fedezett
        }

        return (int) $bp->format('H');
    }

    /** BP nap -> [nap kezdete, vege) UTC timestamp-stringek. */
    private static function dayWindowUtc(string $nap): array
    {
        $start = Carbon::parse($nap.' 00:00:00', 'Europe/Budapest');
        $end = $start->copy()->addDay(); // budapesti ejfel: oraatallitaskor 23/25 ora

        return [$start->utc()->format('Y-m-d H:i:s'), $end->utc()->format('Y-m-d H:i:s')];
    }

    /**
     * BP nap egy oraja -> [kezdete, vege) UTC timestamp-stringek. Az oszi
     * oraatallitas ismetlodo oraja 2 ora hosszu, a tavaszi kimarado ora ures.
     */
    private static function hourWindowUtc(string $nap, int $ora): array
    {
        $at = static fn (int $h) => Carbon::parse($nap, 'Europe/Budapest')
            ->addDays(intdiv($h, 24))->setTime($h % 24, 0)->utc()->format('Y-m-d H:i:s');

        return [$at($ora), $at($ora + 1)];
    }

    /**
     * Megfigyelesek oras csoportositasban: kulcs -> kesesek (mp). Orankent
     * olvasunk, mert egy teljes nap (~3 millio sor) nem fer a memoriaba.
     *
     * @param  callable(array): ?string  $key
     * @return array<string, float[]>
     */
    private function delaysByKey(string $nap, int $ora, callable $key): array
    {
        $groups = [];
        foreach ($this->readDepDelays(...self::hourWindowUtc($nap, $ora)) as $o) {
            $k = $key($o);
            if ($k !== null) {
                $groups[$k][] = $o['keses_mp'];
            }
        }

        return $groups;
    }

    /**
     * Indulasi keses-megfigyelesek (kfg_vw_dep_delay_obs nezet portja).
     *
     * A keses NEM a feed delay mezeje (a BKK nem tolti): keses_mp =
     * becsult indulas - menetrendi indulas; a menetrendi horgony forrasa
     * soronkent: (1) realcity kiterjesztes sched_departure_time,
     * (2) statikus GTFS a kfg_trip_map parositason at.
     *
     * @return array<int, array{route_id:string, ora:int, keses_mp:float, trip_id:string, stop_id:?string}>
     */
    public function depDelayObservations(string $nap): array
    {
        return iterator_to_array($this->readDepDelays(...self::dayWindowUtc($nap)), false);
    }

    /** A [from, to) UTC-ablak megfigyelesei, soronkent. */
    private function readDepDelays(string $from, string $to): \Generator
    {
        $chosen = self::chosenRouteIds();
        if ($chosen === []) {
            return;
        }

        $oraCache = []; // observed_at -> budapesti ora
        $dayStartCache = []; // trip_start_date (YYYYMMDD) -> a szolgaltatasi nap kezdete, epoch (UTC)

        $rows = DB::table('kfg_rt_stop_time_update as s')
            ->join('kfg_rt_trip_update as t', function ($j) {
                $j->on('t.raw_id', '=', 's.raw_id')->on('t.trip_id', '=', 's.trip_id');
            })
            ->leftJoin('kfg_trip_map as m', 'm.rt_trip_id', '=', 's.trip_id')
            ->leftJoin('kfg_st_stop_time as st2', function ($j) {
                $j->on('st2.trip_id', '=', 'm.static_trip_id')
                    ->on('st2.stop_sequence', '=', 's.stop_sequence');
            })
            ->whereNotNull('s.departure_time')
            ->where(function ($q) {
                $q->whereNull('s.schedule_relationship')->orWhere('s.schedule_relationship', 0);
            })
            ->whereIn('t.route_id', $chosen)
            ->where('s.observed_at', '>=', $from)
            ->where('s.observed_at', '<', $to)
            ->select([
                's.trip_id', 't.route_id', 's.stop_id', 't.trip_start_date',
                's.departure_time', 's.sched_departure_time', 'st2.departure_secs',
                's.observed_at',
            ])
            ->orderBy('s.stu_id')
            ->cursor();

        foreach ($rows as $r) {
            $menetrendi = $r->sched_departure_time;
            if ($menetrendi === null && $r->departure_secs !== null && $r->trip_start_date !== null) {
                if (! array_key_exists($r->trip_start_date, $dayStartCache)) {
                    try {
                        // GTFS: del minusz 12 ora; oraatallitaskor ez nem ejfel
                        $dayStartCache[$r->trip_start_date] = Carbon::createFromFormat(
                            'Ymd', $r->trip_start_date, 'Europe/Budapest'
                        )->setTime(12, 0)->getTimestamp() - 12 * 3600;
                    } catch (\Throwable) {
                        $dayStartCache[$r->trip_start_date] = null;
                    }
                }
                $serviceDayStart = $dayStartCache[$r->trip_start_date];
                if ($serviceDayStart !== null) {
                    $menetrendi = $serviceDayStart + $r->departure_secs;
                }
            }
            if ($menetrendi === null) {
                continue;
            }

            $keses = (float) $r->departure_time - (float) $menetrendi;
            if ($keses < self::MIN_DELAY_S || $keses > self::MAX_DELAY_S) {
                continue;
            }

            // egy feed sorai azonos observed_at-et viselnek
            $oraCache[$r->observed_at] ??= (int) Carbon::parse($r->observed_at, 'UTC')
                ->setTimezone('Europe/Budapest')->format('H');

            yield [
                'route_id' => $r->route_id,
                'ora' => $oraCache[$r->observed_at],
                'keses_mp' => $keses,
                'trip_id' => $r->trip_id,
                'stop_id' => $r->stop_id,
            ];
        }
    }

    // ------------------------------------------------------------------
    // 1. Vonali pontossag orankent (inkrementalis)
    // ------------------------------------------------------------------
    public function buildRouteHourly(?string $nap = null, ?int $fromHour = null): void
    {
        $nap ??= self::todayBp();
        $fromHour ??= $this->coveredFromHour($nap);

        for ($ora = $fromHour; $ora < 24; $ora++) {
            $this->buildRouteHour($nap, $ora);
        }
    }

    private function buildRouteHour(string $nap, int $ora): void
    {
        // tu_count: kulonbozo TU trip_id-k vonalankent
        $tuCounts = $this->tuCounts($nap, $ora);

        $rows = [];
        foreach ($this->delaysByKey($nap, $ora, fn ($o) => $o['route_id']) as $routeId => $kesesek) {
            $s = self::delayStats($kesesek);
            $rows[] = [
                'route_id' => (string) $routeId,
                'nap' => $nap,
                'ora' => $ora,
                'obs_count' => $s['n'],
                'tu_count' => $tuCounts[$routeId] ?? 0,
                'median_dep_delay' => $s['median'],
                'p90_dep_delay' => $s['p90'],
                'avg_dep_delay' => $s['avg'],
                'pct_dep_gt5' => $s['pct_gt5'],
            ];
        }

        // Torles es beszuras egyutt: egy felbeszakadt futas nem hagyhat lyukat
        DB::transaction(function () use ($nap, $ora, $rows) {
            DB::table('kfg_agg_route_hour')->where('nap', $nap)->where('ora', $ora)->delete();
            DB::table('kfg_agg_route_hour')->insert($rows);
        });
    }

    /** @param  float[]  $kesesek */
    private static function delayStats(array $kesesek): array
    {
        $n = count($kesesek);
        $gt5 = count(array_filter($kesesek, fn ($k) => $k > self::GT5_THRESHOLD_S));

        return [
            'n' => $n,
            'median' => round(self::percentile($kesesek, 0.5), 1),
            'p90' => round(self::percentile($kesesek, 0.9), 1),
            'avg' => round(array_sum($kesesek) / $n, 1),
            'pct_gt5' => round($gt5 / $n * 100, 1),
        ];
    }

    /** TU sorokbol: kulonbozo jaratok szama vonalankent a nap egy orajaban. */
    private function tuCounts(string $nap, int $ora): array
    {
        [$from, $to] = self::hourWindowUtc($nap, $ora);

        return DB::table('kfg_rt_trip_update')
            ->whereIn('route_id', self::chosenRouteIds())
            ->where('observed_at', '>=', $from)
            ->where('observed_at', '<', $to)
            ->groupBy('route_id')
            ->selectRaw('route_id, count(distinct trip_id) as n')
            ->pluck('n', 'route_id')
            ->all();
    }

    // ------------------------------------------------------------------
    // 2. Suru vonali kovetesi ido (headway) - 15 perces slotok
    //    Esemeny: jarmu elso STOPPED_AT perce egy megalloban (irany szerint).
    //    (VP 48 oras, igy a teljes nap biztonsagosan ujraepitheto.)
    // ------------------------------------------------------------------
    public function buildHeadway(?string $nap = null, ?int $hours = null): void
    {
        $nap ??= self::todayBp();
        [$dayStart, $dayEnd] = self::dayWindowUtc($nap);
        $chosen = self::chosenRouteIds();

        // APEX-backport: orankent csak az utolso p_hours slotjai epulnek ujra
        // (a teljes napi VP-stream igy is lefut a helyes lag-parokhoz, de az
        // agg-irast a szelesiti). A slotok UTC 15 perces dobozok.
        $cutSlot = $hours !== null
            ? gmdate('Y-m-d H:i:s', (now()->utc()->getTimestamp() - ($hours - 1) * 3600) - ((now()->utc()->getTimestamp() - ($hours - 1) * 3600) % 900))
            : null;

        DB::table('kfg_agg_headway')
            ->where('nap', $nap)
            ->when($cutSlot !== null, fn ($q) => $q->where('slot', '>=', $cutSlot))
            ->delete();
        if ($chosen === []) {
            return;
        }

        // 1. fazis: STOPPED_AT sorok streamelve jarmuvenkent; esemeny = megallovaltas
        $arrivals = []; // route|dir|stop|vehicle -> elso erkezes (ts)
        $lastStop = []; // vehicle|route|dir -> utolso stop

        $rows = DB::table('kfg_rt_vehicle_position')
            ->whereIn('route_id', $chosen)
            ->where('current_status', 1)
            ->whereNotNull('stop_id')
            ->where('observed_at', '>=', $dayStart)
            ->where('observed_at', '<', $dayEnd)
            ->select(['vehicle_id', 'route_id', 'direction_id', 'stop_id', 'observed_at'])
            ->orderBy('vehicle_id')->orderBy('route_id')->orderBy('direction_id')->orderBy('observed_at')
            ->cursor();

        foreach ($rows as $r) {
            $vkey = $r->vehicle_id.'|'.$r->route_id.'|'.($r->direction_id ?? -1);
            if (($lastStop[$vkey] ?? null) !== $r->stop_id) {
                $lastStop[$vkey] = $r->stop_id;
                // elso erkezes a megalloba ezen a napon (jarmuvenkent egyszer)
                $akey = $r->route_id.'|'.($r->direction_id ?? -1).'|'.$r->stop_id.'|'.$r->vehicle_id;
                $ts = Carbon::parse($r->observed_at, 'UTC')->getTimestamp();
                if (! isset($arrivals[$akey]) || $ts < $arrivals[$akey]) {
                    $arrivals[$akey] = $ts;
                }
            }
        }

        // 2. fazis: megallonkent + iranyonkent idorendi parok -> headway sorok
        $byStop = []; // route|dir|stop -> [ts...]
        foreach ($arrivals as $akey => $ts) {
            [$routeId, $dir, $stopId] = explode('|', $akey);
            $byStop[$routeId.'|'.$dir.'|'.$stopId][] = $ts;
        }

        $slots = []; // route|dir|slotStart -> headway-k
        foreach ($byStop as $key => $times) {
            [$routeId, $dir] = explode('|', $key);
            sort($times);
            for ($i = 1, $n = count($times); $i < $n; $i++) {
                $h = $times[$i] - $times[$i - 1];
                if ($h < 60 || $h > 1800) {
                    continue; // csak az 1-30 perces kovetesek ertekelhetok
                }
                // 15 perces slot (UTC-nezohaz igazitva) - a megjelenites atvaltja
                $slotTs = $times[$i] - ($times[$i] % 900);
                $slots[$routeId.'|'.$dir.'|'.gmdate('Y-m-d H:i:s', $slotTs)][] = $h;
            }
        }

        $insertRows = [];
        foreach ($slots as $key => $headways) {
            [$routeId, $dir, $slotStart] = explode('|', $key);
            if ($cutSlot !== null && $slotStart < $cutSlot) {
                continue;
            }
            $avg = array_sum($headways) / count($headways);
            $std = self::stddevSample($headways) ?? 0.0;
            $cv = $avg != 0.0 ? $std / $avg : null;
            $insertRows[] = [
                'route_id' => $routeId,
                'nap' => $nap,
                'slot' => $slotStart,
                'direction_id' => (int) $dir,
                'headway_avg_s' => round($avg, 1),
                'headway_stddev_s' => round($std, 1),
                'cv' => $cv !== null ? round($cv, 3) : null,
                'extra_wait_s' => $cv !== null ? round($avg / 2 * $cv ** 2, 1) : null,
                'events_count' => count($headways),
            ];
        }

        foreach (array_chunk($insertRows, 200) as $chunk) {
            DB::table('kfg_agg_headway')->insertOrIgnore($chunk);
        }
    }

    // ------------------------------------------------------------------
    // Tervezett jaratszam (vonal+ora) a statikus GTFS-bol: NAPONTA egyszer
    // kell (kfg:build-full + a statikus frissites utan). APEX-backport: az
    // orankenti statikus ujraszamolas a korlatozott CPU-n a missing-tripsz
    // 20-40 perces futasanak fo oka volt.
    // ------------------------------------------------------------------
    public function buildScheduled(?string $nap = null): void
    {
        $nap ??= self::todayBp();
        $dateStr = Carbon::parse($nap)->format('Ymd');
        $chosen = self::chosenRouteIds();

        DB::table('kfg_agg_scheduled')->where('nap', $nap)->delete();
        if ($chosen === []) {
            return;
        }

        $counts = [];
        $trips = DB::table('kfg_st_trip as t')
            ->join('kfg_st_calendar_dates as cd', 'cd.service_id', '=', 't.service_id')
            ->join('kfg_st_stop_time as st', function ($j) {
                $j->on('st.trip_id', '=', 't.trip_id')->where('st.stop_sequence', 1);
            })
            ->whereIn('t.route_id', $chosen)
            ->where('cd.date_str', $dateStr)
            ->where('cd.exception_type', 1)
            ->select(['t.route_id', 'st.departure_secs'])
            ->cursor();

        foreach ($trips as $t) {
            if ($t->departure_secs === null) {
                continue;
            }
            // Az eredeti viselkedes hiven: a >24h GTFS-idok (ejszakai jaratok,
            // pl. "25:30") a 24+ orakba kerulnek - ismert korlat, lasd METHODOLOGY.md
            $ora = intdiv($t->departure_secs, 3600);
            $counts[$t->route_id][$ora] = ($counts[$t->route_id][$ora] ?? 0) + 1;
        }

        $rows = [];
        foreach ($counts as $rid => $hours) {
            foreach ($hours as $ora => $n) {
                $rows[] = [
                    'route_id' => $rid,
                    'nap' => $nap,
                    'ora' => (int) $ora,
                    'scheduled_trips' => $n,
                ];
            }
        }

        foreach (array_chunk($rows, 200) as $chunk) {
            DB::table('kfg_agg_scheduled')->insertOrIgnore($chunk);
        }
    }

    // ------------------------------------------------------------------
    // 3. Tervezett vs. megfigyelt jaratok (vonal+ora, darabszam)
    //    A tervezett oldal a kfg_agg_scheduled-bol jon (naponta epul);
    //    p_hours: csak az utolso p_hours ora ujraepitese (orankenti futas).
    // ------------------------------------------------------------------
    public function buildMissingTrips(?string $nap = null, ?int $hours = null): void
    {
        $nap ??= self::todayBp();
        [$dayStart, $dayEnd] = self::dayWindowUtc($nap);
        $chosen = self::chosenRouteIds();
        // utolso N ora szele (BP); null = teljes nap
        $cut = $hours !== null
            ? max((int) now()->setTimezone('Europe/Budapest')->format('H') - $hours + 1, 0)
            : null;

        DB::table('kfg_agg_missing')
            ->where('nap', $nap)
            ->when($cut !== null, fn ($q) => $q->where('ora', '>=', $cut))
            ->delete();
        if ($chosen === []) {
            return;
        }

        // Vedekezes friss telepites / hianyzo nap ellen: ha aznapra nincs
        // scheduled, most epitjuk (a statikus osszevetes csak ilyenkor fut)
        if (! DB::table('kfg_agg_scheduled')->where('nap', $nap)->exists()) {
            $this->buildScheduled($nap);
        }

        $planned = [];
        $scheduledRows = DB::table('kfg_agg_scheduled')
            ->where('nap', $nap)
            ->when($cut !== null, fn ($q) => $q->where('ora', '>=', $cut))
            ->select(['route_id', 'ora', 'scheduled_trips'])
            ->cursor();
        foreach ($scheduledRows as $s) {
            $planned[$s->route_id][$s->ora] = $s->scheduled_trips;
        }

        // Megfigyelt: kulonbozo trip_id-k + TU sorok vonalankent + orankent
        $observed = [];
        $obsCount = [];
        $tuRows = DB::table('kfg_rt_trip_update')
            ->whereIn('route_id', $chosen)
            ->where('observed_at', '>=', $dayStart)
            ->where('observed_at', '<', $dayEnd)
            ->select(['route_id', 'trip_id', 'observed_at'])
            ->cursor();

        foreach ($tuRows as $r) {
            $ora = (int) Carbon::parse($r->observed_at, 'UTC')->setTimezone('Europe/Budapest')->format('H');
            if ($cut !== null && $ora < $cut) {
                continue;
            }
            $observed[$r->route_id][$ora][$r->trip_id] = true;
            $obsCount[$r->route_id][$ora] = ($obsCount[$r->route_id][$ora] ?? 0) + 1;
        }

        $keys = [];
        foreach ($planned as $rid => $hours) {
            foreach ($hours as $ora => $v) {
                $keys[$rid.'|'.$ora] = true;
            }
        }
        foreach ($observed as $rid => $hours) {
            foreach ($hours as $ora => $v) {
                $keys[$rid.'|'.$ora] = true;
            }
        }

        $rows = [];
        foreach ($keys as $key => $_) {
            [$rid, $ora] = explode('|', $key);
            $s = $planned[$rid][$ora] ?? 0;
            $o = isset($observed[$rid][$ora]) ? count($observed[$rid][$ora]) : 0;
            $rows[] = [
                'route_id' => $rid,
                'nap' => $nap,
                'ora' => (int) $ora,
                'scheduled_trips' => $s,
                'observed_trips' => $o,
                'missing_trips' => max($s - $o, 0), // a tobbletjárat nem "hianyzik"
                'obs_count' => $obsCount[$rid][$ora] ?? 0,
            ];
        }

        foreach (array_chunk($rows, 200) as $chunk) {
            DB::table('kfg_agg_missing')->insertOrIgnore($chunk);
        }
    }

    // ------------------------------------------------------------------
    // 4. Megalloszintu aggregatum (oras staging + napi) - port-javitas:
    //    az eredeti stop_day kozvetlenul az STU-bol epult (4 oras ablak!),
    //    itt az oras staging orzi meg a korai orakat.
    // ------------------------------------------------------------------
    public function buildStopDay(?string $nap = null, ?int $fromHour = null): void
    {
        $nap ??= self::todayBp();
        $fromHour ??= $this->coveredFromHour($nap);

        for ($ora = $fromHour; $ora < 24; $ora++) {
            $this->buildStopHour($nap, $ora);
        }

        // Napi szint az oras stagingbol (a route_day-hez hasonloan: oras medianok medianja)
        $hourly = DB::table('kfg_agg_stop_hour')->where('nap', $nap)
            ->select(['route_id', 'stop_id', 'obs_count', 'avg_keses_s', 'median_keses_s', 'p90_keses_s', 'pct_gt5'])
            ->get()
            ->groupBy(fn ($r) => $r->route_id.'|'.$r->stop_id);

        $dayRows = [];
        foreach ($hourly as $key => $hours) {
            [$routeId, $stopId] = explode('|', $key);
            $obs = $hours->sum('obs_count');
            $avgWeighted = $obs > 0
                ? $hours->sum(fn ($h) => $h->avg_keses_s * $h->obs_count) / $obs
                : null;
            $dayRows[] = [
                'route_id' => $routeId,
                'nap' => $nap,
                'stop_id' => $stopId,
                'obs_count' => $obs,
                'avg_keses_s' => $avgWeighted !== null ? round($avgWeighted, 1) : null,
                'median_keses_s' => round(self::percentile($hours->pluck('median_keses_s')->filter()->all(), 0.5) ?? 0, 1),
                'p90_keses_s' => round(self::percentile($hours->pluck('p90_keses_s')->filter()->all(), 0.5) ?? 0, 1),
                'pct_gt5' => round($hours->avg('pct_gt5'), 1),
            ];
        }

        DB::transaction(function () use ($nap, $dayRows) {
            DB::table('kfg_agg_stop_day')->where('nap', $nap)->delete();
            foreach (array_chunk($dayRows, 200) as $chunk) {
                DB::table('kfg_agg_stop_day')->insertOrIgnore($chunk);
            }
        });
    }

    private function buildStopHour(string $nap, int $ora): void
    {
        $groups = $this->delaysByKey($nap, $ora, fn ($o) => $o['stop_id'] === null
            ? null
            : $o['route_id'].'|'.$o['stop_id']);

        $rows = [];
        foreach ($groups as $key => $kesesek) {
            [$routeId, $stopId] = explode('|', $key);
            $s = self::delayStats($kesesek);
            $rows[] = [
                'route_id' => $routeId,
                'nap' => $nap,
                'ora' => $ora,
                'stop_id' => $stopId,
                'obs_count' => $s['n'],
                'avg_keses_s' => $s['avg'],
                'median_keses_s' => $s['median'],
                'p90_keses_s' => $s['p90'],
                'pct_gt5' => $s['pct_gt5'],
            ];
        }

        DB::transaction(function () use ($nap, $ora, $rows) {
            DB::table('kfg_agg_stop_hour')->where('nap', $nap)->where('ora', $ora)->delete();
            foreach (array_chunk($rows, 200) as $chunk) {
                DB::table('kfg_agg_stop_hour')->insert($chunk);
            }
        });
    }

    // ------------------------------------------------------------------
    // 5. Napi vonali osszefoglalo (az orai ertekek medianja)
    // ------------------------------------------------------------------
    public function buildRouteDay(?string $nap = null): void
    {
        $nap ??= self::todayBp();

        DB::table('kfg_agg_route_day')->where('nap', $nap)->delete();

        $hours = DB::table('kfg_agg_route_hour')
            ->where('nap', $nap)
            ->get()
            ->groupBy('route_id');

        $rows = [];
        foreach ($hours as $routeId => $dayHours) {
            $rows[] = [
                'route_id' => $routeId,
                'nap' => $nap,
                'obs_count' => $dayHours->sum('obs_count'),
                'median_delay_s' => self::percentile($dayHours->pluck('median_dep_delay')->filter()->all(), 0.5),
                'p90_delay_s' => self::percentile($dayHours->pluck('p90_dep_delay')->filter()->all(), 0.5),
                'pct_gt5' => round($dayHours->avg('pct_dep_gt5') ?? 0, 1),
                'score' => $this->reliabilityScore($routeId, $nap),
            ];
        }

        foreach (array_chunk($rows, 100) as $chunk) {
            DB::table('kfg_agg_route_day')->insertOrIgnore($chunk);
        }
    }

    // ------------------------------------------------------------------
    // 6. SAJAT KERDES: a FUTAR kesesbecslesenek pontossaga
    //    Esemeny: jarmu elso STOPPED_AT perce egy megalloban (VP).
    //    Becsles: az esemeny ELOTT legalabb 5 perccel keszult legfrissebb TU.
    //    |hiba| > 30 perc = hibas parositas, eldobva. (Inkrementalis ora-szinten.)
    // ------------------------------------------------------------------
    public function buildForecast(?string $nap = null, ?int $fromHour = null): void
    {
        $nap ??= self::todayBp();
        $fromHour ??= $this->coveredFromHour($nap);
        [$dayStart, $dayEnd] = self::dayWindowUtc($nap);
        $chosen = self::chosenRouteIds();

        DB::table('kfg_agg_forecast')
            ->where('nap', $nap)
            ->where('ora', '>=', $fromHour)
            ->delete();
        if ($chosen === []) {
            return;
        }

        $events = DB::table('kfg_rt_vehicle_position')
            ->where('current_status', 1)
            ->whereNotNull('stop_id')
            ->whereNotNull('trip_id')
            ->whereIn('route_id', $chosen)
            ->where('observed_at', '>=', $dayStart)
            ->where('observed_at', '<', $dayEnd)
            ->select(['trip_id', 'stop_id', 'route_id', DB::raw('min(observed_at) as tenyleges')])
            ->groupBy(['trip_id', 'stop_id', 'route_id'])
            ->get();

        $pairs = []; // route|ora -> |hiba| ertekek
        foreach ($events as $e) {
            $tenylegesTs = Carbon::parse($e->tenyleges, 'UTC');
            $bp = $tenylegesTs->copy()->setTimezone('Europe/Budapest');
            if ((int) $bp->format('H') < $fromHour) {
                continue;
            }

            $becsult = DB::table('kfg_rt_stop_time_update')
                ->where('trip_id', $e->trip_id)
                ->where('stop_id', $e->stop_id)
                ->whereNotNull('departure_time')
                ->where('observed_at', '<=', $tenylegesTs->copy()->subMinutes(5)->format('Y-m-d H:i:s'))
                ->orderByDesc('observed_at')
                ->value('departure_time');

            if ($becsult === null) {
                continue;
            }
            $err = abs($tenylegesTs->getTimestamp() - $becsult);
            if ($err > 1800) {
                continue; // hibas parositas
            }
            $pairs[$e->route_id.'|'.(int) $bp->format('H')][] = $err;
        }

        $rows = [];
        foreach ($pairs as $key => $errors) {
            [$routeId, $ora] = explode('|', $key);
            $n = count($errors);
            $within = 0;
            foreach ($errors as $err) {
                if ($err <= 60) {
                    $within++;
                }
            }
            $rows[] = [
                'route_id' => $routeId,
                'nap' => $nap,
                'ora' => (int) $ora,
                'med_abs_err_s' => round(self::percentile($errors, 0.5), 1),
                'avg_abs_err_s' => round(array_sum($errors) / $n, 1),
                'within_1min_pct' => round($within / $n * 100, 1),
                'obs_count' => $n,
            ];
        }

        DB::table('kfg_agg_forecast')->upsert($rows, ['route_id', 'nap', 'ora']);
    }

    // ------------------------------------------------------------------
    // 7. RT trip -> statikus GTFS trip parositas (kozvetlen id-egyezessel)
    // ------------------------------------------------------------------
    public function buildTripMap(): void
    {
        $now = now()->utc();

        $recent = DB::table('kfg_rt_trip_update')
            ->where('observed_at', '>', $now->copy()->subHours(48)->format('Y-m-d H:i:s'))
            ->whereNotNull('route_id')
            ->select(['trip_id', 'route_id'])
            ->distinct()
            ->get();

        foreach ($recent as $r) {
            if (DB::table('kfg_trip_map')->where('rt_trip_id', $r->trip_id)->exists()) {
                continue;
            }
            $staticId = DB::table('kfg_st_trip')->where('trip_id', $r->trip_id)->value('trip_id');
            DB::table('kfg_trip_map')->insert([
                'rt_trip_id' => $r->trip_id,
                'route_id' => $r->route_id,
                'static_trip_id' => $staticId, // null = nem parosithato (extra jarat)
                'mapped_at' => $now,
            ]);
        }
    }

    // ------------------------------------------------------------------
    // 8. Riasztasok: orankent osszevetjuk az >5 perc kesesek aranyat a vonal
    //    sajat napi atlagaval; +20 pontnal rosszabb = riasztas (+ push az ujakra)
    // ------------------------------------------------------------------
    public function buildAlerts(?string $nap = null): void
    {
        $nap ??= self::todayBp();

        $elott = DB::table('kfg_alert_feed')
            ->where('nap', $nap)
            ->get()
            ->mapWithKeys(fn ($r) => [$r->route_id.'-'.$r->ora => true])
            ->all();

        DB::table('kfg_alert_feed')->where('nap', $nap)->delete();

        $chosen = self::chosenRouteIds();
        $rows = DB::table('kfg_agg_route_hour as a')
            ->join('kfg_agg_route_day as d', function ($j) {
                $j->on('d.route_id', '=', 'a.route_id')->on('d.nap', '=', 'a.nap');
            })
            ->where('a.nap', $nap)
            ->whereIn('a.route_id', $chosen)
            ->groupBy('a.route_id', 'a.nap', 'a.ora', 'd.pct_gt5')
            ->havingRaw('avg(a.pct_dep_gt5) > d.pct_gt5 + ?', [self::ALERT_PCT_DELTA])
            ->select([
                'a.route_id', 'a.nap', 'a.ora',
                DB::raw('round(avg(a.pct_dep_gt5), 1) as hourly_pct_gt5'),
                'd.pct_gt5 as daily_pct_gt5',
            ])
            ->get();

        foreach ($rows as $r) {
            DB::table('kfg_alert_feed')->insertOrIgnore([
                'route_id' => $r->route_id,
                'nap' => $r->nap,
                'ora' => $r->ora,
                'hourly_pct_gt5' => $r->hourly_pct_gt5,
                'daily_pct_gt5' => $r->daily_pct_gt5,
                'created_at' => now()->utc(),
            ]);

            $kulcs = $r->route_id.'-'.$r->ora;
            if (! isset($elott[$kulcs])) {
                $short = DB::table('kfg_st_route')->where('route_id', $r->route_id)->value('route_short_name') ?? $r->route_id;
                $this->notifyAll(
                    __('Késésfigyelő: riasztás'),
                    __(':vonal vonal, :ora. óra: >5 perc késés :szazalek% (átlag :atlag%)', [
                        'vonal' => $short,
                        'ora' => $r->ora,
                        'szazalek' => round($r->hourly_pct_gt5),
                        'atlag' => round($r->daily_pct_gt5),
                    ])
                );
            }
        }
    }

    // ------------------------------------------------------------------
    // 9. Elorejelzes a kovetkezo orara: az azonos oraval rendelkezo elozo
    //    napok pontszamainak atlaga; ha nincs elozmeny, a mai eddigi atlag.
    //    (Az Oracle-verzioban nem volt utemezve - itt a build_all hivja.)
    // ------------------------------------------------------------------
    public function buildPrediction(): void
    {
        $ma = self::todayBp();
        $kovOra = ((int) now()->setTimezone('Europe/Budapest')->format('H')) + 1;
        if ($kovOra > 23) {
            return; // holnap elso oraja - a napi hatar miatt nem joslunk
        }

        DB::table('kfg_pred_next')->where('pred_nap', $ma)->where('pred_ora', $kovOra)->delete();

        foreach (self::chosenRouteIds() as $routeId) {
            // mely napokon van adat a kovetkezo oraban
            $days = DB::table('kfg_agg_route_hour')
                ->where('route_id', $routeId)
                ->where('nap', '<', $ma)
                ->where('ora', $kovOra)
                ->select('nap')->distinct()->pluck('nap');

            $scores = [];
            foreach ($days as $day) {
                $s = $this->reliabilityScore($routeId, $day);
                if ($s !== null) {
                    $scores[] = $s;
                }
            }

            if ($scores === []) {
                $today = $this->reliabilityScore($routeId, $ma);
                $pred = $today;
            } else {
                $pred = array_sum($scores) / count($scores);
            }

            DB::table('kfg_pred_next')->insert([
                'route_id' => $routeId,
                'pred_nap' => $ma,
                'pred_ora' => $kovOra,
                'pred_score' => $pred !== null ? round(max(min($pred, 100), 0), 1) : null,
                'days_used' => $days->count(),
                'computed_at' => now()->utc(),
            ]);
        }
    }

    // ------------------------------------------------------------------
    // 9b. Kovetesi szabalytalansag ELFOREJELZESE (a kovetkezo 2x15 perc):
    //     az utolso 2 ora CV-ertekeinek linearis extrapolacioja iranyonkent.
    //     cv(t) = meredekseg * t + metszes; varhato extra varakozas =
    //     (H/2) * cv^2 az utolso atlag-kovetes H-val. Min. 3 ablak kell.
    // ------------------------------------------------------------------
    public function buildHeadwayPrediction(?string $nap = null): void
    {
        $nap ??= self::todayBp();
        $now = now()->utc();

        DB::table('kfg_pred_headway')->where('nap', $nap)->delete();
        $chosen = self::chosenRouteIds();
        if ($chosen === []) {
            return;
        }

        $from = $now->copy()->subHours(2)->format('Y-m-d H:i:s');
        $rows = DB::table('kfg_agg_headway')
            ->where('nap', $nap)
            ->whereIn('route_id', $chosen)
            ->whereNotNull('cv')
            ->where('slot', '>=', $from)
            ->where('slot', '<=', $now->format('Y-m-d H:i:s'))
            ->orderBy('slot')
            ->get(['route_id', 'direction_id', 'slot', 'cv', 'headway_avg_s']);

        $groups = [];
        foreach ($rows as $r) {
            $groups[$r->route_id.'|'.$r->direction_id][] = $r;
        }

        $insertRows = [];
        foreach ($groups as $group) {
            if (count($group) < 3) {
                continue; // trendhez keves pont
            }
            $x = [];
            $y = [];
            $avgH = 0.0;
            foreach ($group as $i => $r) {
                $x[] = $i;
                $y[] = (float) $r->cv;
                $avgH += (float) $r->headway_avg_s;
            }
            $avgH /= count($group);
            [$slope, $intercept] = self::linFit($x, $y);
            $lastSlot = Carbon::parse(end($group)->slot, 'UTC');

            // a kovetkezo ket 15 perces ablak
            foreach ([1, 2] as $step) {
                $cvVar = max($intercept + $slope * (count($group) - 1 + $step), 0.0);
                $insertRows[] = [
                    'route_id' => $group[0]->route_id,
                    'nap' => $nap,
                    'pred_slot' => $lastSlot->copy()->addMinutes(15 * $step)->format('Y-m-d H:i:s'),
                    'direction_id' => (int) $group[0]->direction_id,
                    'vart_cv' => round($cvVar, 3),
                    'vart_extra_wait_s' => round($avgH / 2 * $cvVar ** 2, 1),
                    'slots_used' => count($group),
                    'computed_at' => $now->format('Y-m-d H:i:s'),
                ];
            }
        }

        foreach (array_chunk($insertRows, 200) as $chunk) {
            DB::table('kfg_pred_headway')->insertOrIgnore($chunk);
        }
    }

    /**
     * Legkisebb negyzetek linearis illesztese.
     *
     * @return array{0: float, 1: float} (meredekseg, metszespont)
     */
    public static function linFit(array $x, array $y): array
    {
        $n = count($x);
        $sumX = array_sum($x);
        $sumY = array_sum($y);
        $sumXY = 0.0;
        $sumXX = 0.0;
        for ($i = 0; $i < $n; $i++) {
            $sumXY += $x[$i] * $y[$i];
            $sumXX += $x[$i] ** 2;
        }
        $denom = $n * $sumXX - $sumX ** 2;
        if ($denom == 0.0) {
            return [0.0, $sumY / $n];
        }
        $slope = ($n * $sumXY - $sumX * $sumY) / $denom;

        return [$slope, ($sumY - $slope * $sumX) / $n];
    }

    // ------------------------------------------------------------------
    // 9c. Megalloszintu ELFOREJELZESE a kovetkezo orara:
    //     az utolso ket ora sulyozott atlag-kesese + konfidencia-intervallum
    //     a FUTAR becslesi hibajabol (kfg_agg_forecast med_abs_err_s).
    // ------------------------------------------------------------------
    public function buildStopPrediction(?string $nap = null, ?int $aktOra = null): void
    {
        $nap ??= self::todayBp();
        $aktOra ??= (int) now()->setTimezone('Europe/Budapest')->format('H');
        $kovOra = $aktOra + 1;
        if ($kovOra > 23) {
            return;
        }

        DB::table('kfg_pred_stop')
            ->where('nap', $nap)->where('pred_ora', $kovOra)->delete();
        $chosen = self::chosenRouteIds();
        if ($chosen === []) {
            return;
        }

        // Vonali atlagos becslesi hiba (mai nap) - az intervallum fele
        $hiba = DB::table('kfg_agg_forecast')
            ->where('nap', $nap)
            ->whereIn('route_id', $chosen)
            ->avg('med_abs_err_s');
        $hiba = $hiba !== null ? (float) $hiba : 120.0; // nincs elozmeny: 2 perc
        $hiba = max($hiba, 30.0);

        $rows = DB::table('kfg_agg_stop_hour')
            ->where('nap', $nap)
            ->whereIn('route_id', $chosen)
            ->whereIn('ora', [$aktOra - 1, $aktOra])
            ->whereNotNull('avg_keses_s')
            ->get(['route_id', 'stop_id', 'ora', 'avg_keses_s', 'obs_count']);

        $groups = [];
        foreach ($rows as $r) {
            if ((int) $r->ora === $aktOra - 1 && $aktOra === 0) {
                continue; // 0 ora: tegnap esti sor nem ide tartozik
            }
            $g = $groups[$r->route_id.'|'.$r->stop_id] ??= ['sum' => 0.0, 'obs' => 0];
            $g['sum'] += (float) $r->avg_keses_s * $r->obs_count;
            $g['obs'] += $r->obs_count;
            $groups[$r->route_id.'|'.$r->stop_id] = $g;
        }

        $insertRows = [];
        foreach ($groups as $key => $g) {
            if ($g['obs'] < 5) {
                continue; // tul keves adat az elorejelzeshez
            }
            $vart = $g['sum'] / $g['obs'];
            [$routeId, $stopId] = explode('|', $key);
            $insertRows[] = [
                'route_id' => $routeId,
                'stop_id' => $stopId,
                'nap' => $nap,
                'pred_ora' => $kovOra,
                'vart_keses_s' => round($vart, 1),
                'also_s' => round($vart - $hiba, 1),
                'felso_s' => round($vart + $hiba, 1),
                'obs_count' => $g['obs'],
                'computed_at' => now()->utc()->format('Y-m-d H:i:s'),
            ];
        }

        foreach (array_chunk($insertRows, 200) as $chunk) {
            DB::table('kfg_pred_stop')->insertOrIgnore($chunk);
        }
    }

    // ------------------------------------------------------------------
    // 9d. Alerts OK-ELEMZESE: a kivalasztott vonalainkat erinto BKK zavarok
    //     orai >5 perc aranya vs. az adott ora eddigi napokbeli atlaga.
    //     (A riasztas-push-hoz kepest ez a visszamero, ok-elemzo nezet.)
    // ------------------------------------------------------------------
    public function buildAlertImpact(?string $nap = null): void
    {
        $nap ??= self::todayBp();
        [$dayStart, $dayEnd] = self::dayWindowUtc($nap);

        // Az adott ora eddigi atlagai (vonal+ora, mas napokon)
        $atlagok = DB::table('kfg_agg_route_hour')
            ->whereIn('route_id', self::chosenRouteIds())
            ->where('nap', '<', $nap)
            ->selectRaw('route_id, ora, avg(pct_dep_gt5) as atlag')
            ->groupBy('route_id', 'ora')
            ->get()
            ->mapWithKeys(fn ($r) => [$r->route_id.'|'.$r->ora => (float) $r->atlag])
            ->all();

        $alerts = DB::table('kfg_rt_alert as al')
            ->join('kfg_rt_alert_entity as ae', 'ae.alert_row_id', '=', 'al.alert_row_id')
            ->where('ae.affects_chosen', true)
            ->whereNotNull('ae.route_id')
            ->where('al.observed_at', '>=', $dayStart)
            ->where('al.observed_at', '<', $dayEnd)
            ->select(['al.alert_row_id', 'ae.route_id', 'al.observed_at'])
            ->cursor();

        foreach ($alerts as $a) {
            $bp = Carbon::parse($a->observed_at, 'UTC')->setTimezone('Europe/Budapest');
            if ($bp->toDateString() !== $nap) {
                continue;
            }
            $ora = (int) $bp->format('H');

            $zavaros = DB::table('kfg_agg_route_hour')
                ->where('route_id', $a->route_id)
                ->where('nap', $nap)
                ->where('ora', $ora)
                ->value('pct_dep_gt5');

            $atlag = $atlagok[$a->route_id.'|'.$ora] ?? null;

            DB::table('kfg_alert_impact')->updateOrInsert(
                ['alert_row_id' => $a->alert_row_id, 'route_id' => $a->route_id],
                [
                    'nap' => $nap,
                    'ora' => $ora,
                    'pct_gt5_zavaros_ora' => $zavaros,
                    'pct_gt5_atlag' => $atlag !== null ? round($atlag, 1) : null,
                    'kulonbseg_pct' => $zavaros !== null && $atlag !== null
                        ? round((float) $zavaros - $atlag, 1)
                        : null,
                    'computed_at' => now()->utc()->format('Y-m-d H:i:s'),
                ]
            );
        }
    }

    // ------------------------------------------------------------------
    // 10. Napi osszefoglalo (tegnap) + ntfy push
    // ------------------------------------------------------------------
    public function buildDigest(?string $nap = null): void
    {
        $nap ??= Carbon::parse(self::todayBp())->subDay()->toDateString();
        $chosen = self::chosenRouteIds();

        $atlag = DB::table('kfg_agg_route_day')
            ->where('nap', $nap)
            ->whereIn('route_id', $chosen)
            ->avg('median_delay_s');
        $atlag = $atlag !== null ? round($atlag / 60, 1) : null;

        $legjobb = DB::table('kfg_agg_route_day as d')
            ->join('kfg_st_route as r', 'r.route_id', '=', 'd.route_id')
            ->where('d.nap', $nap)->whereIn('d.route_id', $chosen)
            ->orderByDesc('d.score')
            ->select(['r.route_short_name', 'd.median_delay_s'])
            ->first();

        $legrosszabb = DB::table('kfg_agg_route_day as d')
            ->join('kfg_st_route as r', 'r.route_id', '=', 'd.route_id')
            ->where('d.nap', $nap)->whereIn('d.route_id', $chosen)
            ->orderBy('d.score')
            ->select(['r.route_short_name', 'd.median_delay_s'])
            ->first();

        if (! $legjobb || ! $legrosszabb) {
            return; // meg nincs meg a teljes nap (no_data_found portja)
        }

        $hianyzo = (int) DB::table('kfg_agg_missing')->where('nap', $nap)->sum('missing_trips');

        [$dayStart, $dayEnd] = self::dayWindowUtc($nap);
        $riasztas = DB::table('kfg_rt_alert')
            ->where('observed_at', '>=', $dayStart)
            ->where('observed_at', '<', $dayEnd)
            ->distinct()->count('alert_id');

        $legjobbPerc = round($legjobb->median_delay_s / 60, 1);
        $legrosszabbPerc = round($legrosszabb->median_delay_s / 60, 1);

        // az utemezett futas a config('app.locale') nyelven fut (alapbol hu)
        $szoveg = __('Tegnap (:nap): atlagos median keses :atlag perc. Legpontosabb: :legjobb (:legjobb_perc perc), legrosszabb: :legrosszabb (:legrosszabb_perc perc). Hianyzo jaratok: :hianyzo, riasztasok: :riasztas.', [
            'nap' => $nap,
            'atlag' => $atlag,
            'legjobb' => $legjobb->route_short_name,
            'legjobb_perc' => $legjobbPerc,
            'legrosszabb' => $legrosszabb->route_short_name,
            'legrosszabb_perc' => $legrosszabbPerc,
            'hianyzo' => $hianyzo,
            'riasztas' => $riasztas,
        ]);

        DB::table('kfg_daily_digest')->insert([
            'nap' => $nap,
            'created_at' => now()->utc(),
            'atlag_median_perc' => $atlag,
            'legjobb_vonal' => $legjobb->route_short_name,
            'legjobb_perc' => $legjobbPerc,
            'legrosszabb_vonal' => $legrosszabb->route_short_name,
            'legrosszabb_perc' => $legrosszabbPerc,
            'hianyzo_jaratok' => $hianyzo,
            'riasztasok' => $riasztas,
            'szoveg' => $szoveg,
        ]);

        $this->notifyAll(__('Késésfigyelő: napi összefoglaló'), $szoveg);

        // E-mail (opcionalis: DIGEST_MAIL_TO beallitas mellett kuldjuk)
        $emailTo = env('DIGEST_MAIL_TO')
            ?: DB::table('kfg_config')->where('key', 'DIGEST_MAIL_TO')->value('value');
        if ($emailTo && ! app(ConfigService::class)->isDemo()) {
            try {
                Mail::to($emailTo)->send(new DigestMail(
                    $nap,
                    $atlag,
                    $legjobb->route_short_name,
                    $legjobbPerc,
                    $legrosszabb->route_short_name,
                    $legrosszabbPerc,
                    $hianyzo,
                    $riasztas,
                    $szoveg
                ));
            } catch (\Throwable) {
                // az e-mail hiba nem viheti el a digestet
            }
        }
    }

    /**
     * Batch-elt torles: 50e sor/tranzakcio. A nagy egyben-torles MVCC-bloatingot
     * (es kis undo/naplomeret mellett hibat) okoz - az APEX-porton (ORA-30036)
     * es a PostgreSQLen egyarant igy biztonsagos. A LIMIT a kulcs-oszlopos
     * alkerdesben van (a PostgreSQL nem tamogatja a DELETE ... LIMIT-et).
     */
    private function chunkedDelete(string $table, string $keyColumn, callable $constrain): int
    {
        $total = 0;
        do {
            $affected = DB::table($table)
                ->whereIn($keyColumn, function ($q) use ($table, $keyColumn, $constrain) {
                    $q->select($keyColumn)->from($table);
                    $constrain($q);
                    $q->limit(50000);
                })
                ->delete();
            $total += $affected;
        } while ($affected > 0);

        return $total;
    }

    // ------------------------------------------------------------------
    // Retencio (kfg_metrics.purge_old_data portja)
    // ------------------------------------------------------------------
    public function purgeOldData(): void
    {
        $now = now()->utc();

        // STU 26 ora (APEX-backport): a teljes napi ujraepites (build-full)
        // igy latja az egesz budapesti szolgaltatasi napot.
        $this->chunkedDelete('kfg_rt_stop_time_update', 'stu_id', fn ($q) => $q
            ->where('observed_at', '<', $now->copy()->subHours(26)->format('Y-m-d H:i:s')));

        $this->chunkedDelete('kfg_rt_trip_update', 'trip_update_id', fn ($q) => $q
            ->where('observed_at', '<', $now->copy()->subHours(48)->format('Y-m-d H:i:s')));

        $this->chunkedDelete('kfg_rt_vehicle_position', 'vehicle_pos_id', fn ($q) => $q
            ->where('observed_at', '<', $now->copy()->subHours(48)->format('Y-m-d H:i:s')));

        $this->chunkedDelete('kfg_rt_alert_entity', 'alert_entity_id', fn ($q) => $q
            ->whereIn('alert_row_id', function ($q2) use ($now) {
                $q2->select('alert_row_id')->from('kfg_rt_alert')
                    ->where('observed_at', '<', $now->copy()->subHours(48)->format('Y-m-d H:i:s'));
            }));

        $this->chunkedDelete('kfg_rt_alert', 'alert_row_id', fn ($q) => $q
            ->where('observed_at', '<', $now->copy()->subHours(48)->format('Y-m-d H:i:s')));

        // DUPLICATE payload sosem kell
        DB::table('kfg_rt_raw')->whereNotNull('payload')->where('parse_status', 'DUPLICATE')
            ->update(['payload' => null]);

        // A nyers payload 3 ora utan torlodik (a metadata megmarad)
        DB::table('kfg_rt_raw')->whereNotNull('payload')
            ->where('fetched_at', '<', $now->copy()->subHours(3)->format('Y-m-d H:i:s'))
            ->update(['payload' => null]);

        // A nyers sorok TELJES torlese 49 ora utan (APEX-backport): a payload
        // addigra mar null, itt a metadata megy. A kfg_gtfs_load naplo raw_id-ja
        // vedelmeben a naploban szereplo sorok nem torlodnek; a statikus
        // betoltes naponta 1 sor, a novekedes elhanyagolhato.
        $this->chunkedDelete('kfg_rt_raw', 'raw_id', fn ($q) => $q
            ->where('fetched_at', '<', $now->copy()->subHours(49)->format('Y-m-d H:i:s'))
            ->whereNotExists(function ($q2) {
                $q2->select(DB::raw(1))->from('kfg_gtfs_load')
                    ->whereColumn('kfg_gtfs_load.raw_id', 'kfg_rt_raw.raw_id');
            }));

        $this->chunkedDelete('kfg_rt_raw', 'raw_id', fn ($q) => $q
            ->where('fetched_at', '<', $now->copy()->subDays(7)->format('Y-m-d H:i:s'))
            ->whereIn('parse_status', ['DUPLICATE', 'ERROR']));
    }

    // ------------------------------------------------------------------
    // Minden aggregacio. Alapertelmezett (orankenti job): inkrementalis -
    // az obs-alapu builder az STU-ablakot, a headway/missing az utolso
    // 2 orat epitik ujra. p_full: TELJES napi ujraepites (ejszakai
    // kfg:build-full; a 26 oras STU-retencio igy mar latja a teljes napot).
    // ------------------------------------------------------------------
    public function buildAll(bool $full = false): void
    {
        if ($full) {
            $this->buildScheduled();
        }
        $this->buildRouteHourly(null, $full ? 0 : null);
        $this->buildHeadway(null, $full ? null : 2);
        $this->buildTripMap();
        $this->buildMissingTrips(null, $full ? null : 2);
        $this->buildStopDay(null, $full ? 0 : null);
        $this->buildRouteDay();
        $this->buildForecast(null, $full ? 0 : null);
        $this->buildAlerts();
        $this->buildPrediction(); // az eredetiben nem volt utemezve - itt bekotve
        $this->buildAlertImpact();   // a BKK zavarok ok-elemzese
        $this->buildHeadwayPrediction(); // kovetesi szabalytalansag elorejelzese
        $this->buildStopPrediction();    // megalloszintu elorejelzes intervallummal
        $this->purgeOldData();
    }
}
