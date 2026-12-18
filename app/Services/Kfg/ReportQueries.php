<?php

namespace App\Services\Kfg;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * A weboldalak lekerdezesi (az APEX-oldalak region-SQL-jeinek portja).
 * Minden "ma" a budapesti naptar szerinti (a tarolt idok UTC-k).
 */
class ReportQueries
{
    public function __construct(
        private MetricsBuilder $metrics,
        private UptimeService $uptime,
    ) {}

    public static function bpNow(): Carbon
    {
        return now()->setTimezone('Europe/Budapest');
    }

    /** A vonal-LOV (shared lovs/vonalak.apx portja): short_name => route_id, szam-prefix szerint rendezve. */
    public static function routeLov(): array
    {
        $rows = DB::table('kfg_chosen_route as c')
            ->join('kfg_st_route as r', 'r.route_id', '=', 'c.route_id')
            ->pluck('c.route_id', 'r.route_short_name')
            ->all();

        // szam-prefix szerinti rendezes (regexp_substr portja)
        uksort($rows, function ($a, $b) {
            preg_match('/^\d+/', (string) $a, $ma);
            preg_match('/^\d+/', (string) $b, $mb);

            return ((int) ($ma[0] ?? 0)) <=> ((int) ($mb[0] ?? 0)) ?: strcmp((string) $a, (string) $b);
        });

        return $rows;
    }

    // ==================================================================
    // 1. oldal - Attekinto
    // ==================================================================

    /** KPI-kartyak (home "kpik" region, 6 kartya). */
    public function homeKpis(): array
    {
        $ma = MetricsBuilder::todayBp();
        $chosen = MetricsBuilder::chosenRouteIds();

        $ossz = DB::table('kfg_agg_route_hour')
            ->where('nap', $ma)->whereIn('route_id', $chosen)
            ->selectRaw('round(avg(median_dep_delay)/60, 1) as med_perc, sum(obs_count) as obs')
            ->first();

        $rang = DB::table('kfg_agg_route_hour as a')
            ->join('kfg_st_route as r', 'r.route_id', '=', 'a.route_id')
            ->where('a.nap', $ma)->whereIn('a.route_id', $chosen)
            ->groupBy('r.route_short_name')
            ->select([
                'r.route_short_name as vonal',
                DB::raw('round(avg(a.median_dep_delay)/60, 1) as med_perc'),
                DB::raw('round(avg(a.pct_dep_gt5), 0) as pct5'),
            ])
            ->get();

        $legrosszabb = $rang->sortByDesc('med_perc')->first();
        $legjobb = $rang->sortBy('med_perc')->first();

        // Fetchek az elmult oraban (a perc-lefedettséget PHP-ban számoljuk:
        // a substr(timestamp) SQLite-on és PG-n másképp viselkedik)
        $fetchPerc = DB::table('kfg_rt_raw')
            ->where('feed_type', '<>', BkkFetcher::FEED_GTFS_ZIP)
            ->where('feed_type', '<>', BkkFetcher::FEED_WEATHER)
            ->where('fetched_at', '>', now()->utc()->subHour()->format('Y-m-d H:i:s'))
            ->pluck('fetched_at')
            ->map(fn ($t) => substr((string) $t, 0, 16))
            ->unique()
            ->count();

        $aktivJarmuvek = DB::table('kfg_rt_vehicle_position')
            ->where('observed_at', '>', now()->utc()->subMinutes(5)->format('Y-m-d H:i:s'))
            ->distinct()->count('vehicle_id');

        $upt = $this->uptime->current();

        return [
            [
                'cim' => __('Átlagos medián késés ma'),
                'ertek' => ($ossz?->med_perc !== null ? __(':n perc', ['n' => $ossz->med_perc]) : '–'),
                'felirat' => __('Átlagos medián késés ma · :n megfigyelés', ['n' => $ossz?->obs ?? 0]),
            ],
            [
                'cim' => __('Legrosszabb vonal ma'),
                'ertek' => $legrosszabb ? __(':vonal · :n perc', ['vonal' => $legrosszabb->vonal, 'n' => $legrosszabb->med_perc]) : '–',
                'felirat' => $legrosszabb ? __('Legrosszabb vonal ma · :n% járat >5 perc késés', ['n' => $legrosszabb->pct5]) : __('Még nincs adat'),
            ],
            [
                'cim' => __('Legjobb vonal ma'),
                'ertek' => $legjobb ? __(':vonal · :n perc', ['vonal' => $legjobb->vonal, 'n' => $legjobb->med_perc]) : '–',
                'felirat' => $legjobb ? __('Legjobb vonal ma · :n% járat >5 perc késés', ['n' => $legjobb->pct5]) : __('Még nincs adat'),
            ],
            [
                'cim' => __('Adatgyűjtés állapota'),
                'ertek' => __(':n perc', ['n' => $fetchPerc ?? 0]),
                'felirat' => __('Adatgyűjtés állapota · sikeres lekérdezés az elmúlt órában (perc-lefedettség)'),
            ],
            [
                'cim' => __('Aktív járművek'),
                'ertek' => __(':n jármű', ['n' => $aktivJarmuvek]),
                'felirat' => __('Aktív járművek · a választott vonalakon, elmúlt 5 perc'),
            ],
            [
                'cim' => __('Folyamatos rögzítés'),
                'ertek' => UptimeService::label($upt),
                'felirat' => __('Megszakítás nélküli adatrögzítés · ezredmásodperc-pontos'),
                'uptime' => $upt,
            ],
        ];
    }

    /** Szokatlanul rossz teljesitmeny (riasztasok, ma, max 10). */
    public function homeAlerts(): array
    {
        return DB::table('kfg_alert_feed as af')
            ->join('kfg_st_route as r', 'r.route_id', '=', 'af.route_id')
            ->where('af.nap', MetricsBuilder::todayBp())
            ->orderByDesc('af.ora')->orderByDesc('af.hourly_pct_gt5')
            ->limit(10)
            ->get([
                'r.route_short_name as vonal', 'af.ora',
                DB::raw('round(af.hourly_pct_gt5) as orai_pct'),
                DB::raw('round(af.daily_pct_gt5) as napi_atlag_pct'),
            ])->all();
    }

    /** Reggeli osszefoglalo (legfrissebb). */
    public function latestDigest(): ?object
    {
        return DB::table('kfg_daily_digest')->orderByDesc('digest_id')->first();
    }

    /** Mai halozati pontszam (gauge). */
    public function networkScoreToday(): ?float
    {
        $v = DB::table('kfg_agg_route_day as d')
            ->where('d.nap', MetricsBuilder::todayBp())
            ->whereIn('d.route_id', MetricsBuilder::chosenRouteIds())
            ->avg('d.score');

        return $v !== null ? round($v, 1) : null;
    }

    /** Halozati pontszam alakulasa naponkent (trend). */
    public function networkScoreTrend(): array
    {
        return DB::table('kfg_agg_route_day as d')
            ->whereIn('d.route_id', MetricsBuilder::chosenRouteIds())
            ->groupBy('d.nap')
            ->orderBy('d.nap')
            ->get(['d.nap', DB::raw('round(avg(d.score), 1) as pontszam')])
            ->all();
    }

    /** Megbizhatosagi pontszam vonalankent (ma) - a pontszam-chart. */
    public function routeScoresToday(): array
    {
        $ma = MetricsBuilder::todayBp();
        $rows = DB::table('kfg_agg_route_hour as a')
            ->join('kfg_st_route as r', 'r.route_id', '=', 'a.route_id')
            ->where('a.nap', $ma)
            ->whereIn('a.route_id', MetricsBuilder::chosenRouteIds())
            ->groupBy('r.route_short_name', 'a.route_id')
            ->pluck('a.route_id', 'r.route_short_name');

        $result = [];
        foreach ($rows as $short => $routeId) {
            $score = $this->metrics->reliabilityScore($routeId, $ma);
            if ($score !== null) {
                $result[] = (object) ['vonal' => $short, 'pontszam' => $score];
            }
        }
        usort($result, fn ($a, $b) => $b->pontszam <=> $a->pontszam);

        return $result;
    }

    /** Vonalankenti osszesites (ma) - a fo tablazat. */
    public function routeSummaryToday(): array
    {
        return DB::table('kfg_agg_route_hour as a')
            ->join('kfg_st_route as r', 'r.route_id', '=', 'a.route_id')
            ->where('a.nap', MetricsBuilder::todayBp())
            ->whereIn('a.route_id', MetricsBuilder::chosenRouteIds())
            ->groupBy('r.route_short_name')
            ->get([
                'r.route_short_name as vonal',
                DB::raw('sum(a.obs_count) as megfigyelesek'),
                DB::raw('sum(a.tu_count) as jarat_megfigyelesek'),
                DB::raw('round(avg(a.median_dep_delay)/60, 1) as atlag_median_perc'),
                DB::raw('round(avg(a.p90_dep_delay)/60, 1) as atlag_p90_perc'),
                DB::raw('round(avg(a.pct_dep_gt5), 1) as pct_gt5'),
            ])
            ->sortByDesc('atlag_median_perc')->values()->all();
    }

    // ==================================================================
    // 2. oldal - Vonal reszletesen
    // ==================================================================

    /** Orankenti median keses ma (vonal-oldal ora-chart). */
    public function routeHourlyToday(string $routeId, ?string $nap = null): array
    {
        return DB::table('kfg_agg_route_hour as a')
            ->where('a.route_id', $routeId)
            ->where('a.nap', $nap ?? MetricsBuilder::todayBp())
            ->orderBy('a.ora')
            ->get(['a.ora', DB::raw('round(a.median_dep_delay/60, 1) as keses_perc')])
            ->all();
    }

    /** Median keses napok szerint (nap-chart). */
    public function routeDaily(string $routeId): array
    {
        // a nap formazasat PHP-ban (substr(date) nem portable: SQLite string,
        // PG valodi date tipus)
        return DB::table('kfg_agg_route_day as d')
            ->where('d.route_id', $routeId)
            ->orderBy('d.nap')
            ->get(['d.nap', DB::raw('round(d.median_delay_s/60, 1) as keses_perc'), 'd.score as pontszam'])
            ->map(fn ($r) => (object) [
                'nap' => substr((string) $r->nap, 5, 5),
                'keses_perc' => $r->keses_perc,
                'pontszam' => $r->pontszam,
            ])->all();
    }

    /** Hol kesnek a jaratok? (ma, megallonkent, top 30). */
    public function routeStopDay(string $routeId): array
    {
        return DB::table('kfg_agg_stop_day as a')
            ->join('kfg_st_stop as st', 'st.stop_id', '=', 'a.stop_id')
            ->where('a.route_id', $routeId)
            ->where('a.nap', MetricsBuilder::todayBp())
            ->orderByDesc('a.avg_keses_s')
            ->limit(30)
            ->get([
                'st.stop_name as megallo', 'a.obs_count as megfigyelesek',
                DB::raw('round(a.avg_keses_s/60, 1) as atlag_kes_perc'),
                DB::raw('round(a.median_keses_s/60, 1) as median_kes_perc'),
                DB::raw('round(a.pct_gt5, 1) as pct_gt5'),
            ])->all();
    }

    /** Jarmukovetes szabalyossaga (15 perces ablakok, utolso 12). */
    public function routeHeadway(string $routeId): array
    {
        $rows = DB::table('kfg_agg_headway as h')
            ->where('h.route_id', $routeId)
            ->where('h.nap', MetricsBuilder::todayBp())
            ->orderByDesc('h.slot')
            ->limit(12)
            ->get([
                'h.slot',
                DB::raw('round(h.headway_avg_s/60, 1) as atlag_kovetes_perc'),
                DB::raw('round(h.cv, 2) as cv'),
                DB::raw('round(h.extra_wait_s) as plusz_varakozas_s'),
                'h.events_count as megfigyelesek',
            ]);

        return $rows->map(function ($r) {
            $r->ablak = Carbon::parse($r->slot, 'UTC')->setTimezone('Europe/Budapest')->format('H:i');

            return $r;
        })->all();
    }

    /** Kovetesi szabalytalansag ELOREJELZESE (kovetkezo 2x15 perc, iranyonkent). */
    public function routeHeadwayPrediction(string $routeId): array
    {
        $rows = DB::table('kfg_pred_headway as p')
            ->where('p.route_id', $routeId)
            ->where('p.nap', MetricsBuilder::todayBp())
            ->orderBy('p.pred_slot')
            ->get([
                'p.pred_slot', 'p.direction_id',
                DB::raw('round(p.vart_cv, 2) as vart_cv'),
                DB::raw('round(p.vart_extra_wait_s) as vart_plusz_varakozas_s'),
                'p.slots_used',
            ]);

        return $rows->map(function ($r) {
            $r->ablak = Carbon::parse($r->pred_slot, 'UTC')->setTimezone('Europe/Budapest')->format('H:i');

            return $r;
        })->all();
    }

    /** Megalloszintu ELOREJELZESE a kovetkezo orara (legrosszabb 30). */
    public function routeStopPrediction(string $routeId): array
    {
        return DB::table('kfg_pred_stop as p')
            ->join('kfg_st_stop as st', 'st.stop_id', '=', 'p.stop_id')
            ->where('p.route_id', $routeId)
            ->where('p.nap', MetricsBuilder::todayBp())
            ->orderByDesc('p.vart_keses_s')
            ->limit(30)
            ->get([
                'st.stop_name as megallo', 'p.pred_ora',
                DB::raw('round(p.vart_keses_s/60, 1) as vart_keses_perc'),
                DB::raw('round(p.also_s/60, 1) as also_perc'),
                DB::raw('round(p.felso_s/60, 1) as felso_perc'),
                'p.obs_count as megfigyelesek',
            ])->all();
    }

    /** Megalloszintu elorejelzes MINDEN vonalra (CSV-export). */
    public function allStopPredictions(int $limit = 1000): array
    {
        return DB::table('kfg_pred_stop as p')
            ->join('kfg_st_stop as st', 'st.stop_id', '=', 'p.stop_id')
            ->where('p.nap', MetricsBuilder::todayBp())
            ->orderByDesc('p.vart_keses_s')
            ->limit($limit)
            ->get([
                'p.route_id', 'st.stop_name as megallo', 'p.pred_ora',
                DB::raw('round(p.vart_keses_s/60, 1) as vart_keses_perc'),
                DB::raw('round(p.also_s/60, 1) as also_perc'),
                DB::raw('round(p.felso_s/60, 1) as felso_perc'),
                'p.obs_count as megfigyelesek',
            ])->all();
    }

    // ==================================================================
    // 5. oldal - Terkep
    // ==================================================================

    /** Megallok mai atlagos kesessel (terkep reteg; obs >= 10). */
    public function mapStops(): array
    {
        $rows = DB::table('kfg_agg_stop_day as a')
            ->join('kfg_st_stop as st', 'st.stop_id', '=', 'a.stop_id')
            ->where('a.nap', MetricsBuilder::todayBp())
            ->whereNotNull('st.stop_lat')->whereNotNull('st.stop_lon')
            ->whereIn('a.route_id', MetricsBuilder::chosenRouteIds())
            ->where('a.obs_count', '>=', 10)
            ->get([
                'st.stop_id as id', 'st.stop_name as name',
                DB::raw('round(a.avg_keses_s/60, 1) as keses_perc'),
                'st.stop_lat as lat', 'st.stop_lon as lon',
            ]);

        return $rows->map(fn ($r) => [
            'id' => $r->id, 'name' => $r->name, 'lat' => (float) $r->lat, 'lon' => (float) $r->lon,
            'keses_perc' => (float) $r->keses_perc,
            'tooltip' => __(':nev – átlagos késés ma: :n perc', ['nev' => $r->name, 'n' => $r->keses_perc]),
        ])->values()->all();
    }

    /** Elo jarmuvek (elmult 3 perc, Budapest doboz). */
    public function mapVehicles(): array
    {
        $rows = DB::table('kfg_rt_vehicle_position as v')
            ->leftJoin('kfg_st_route as r', 'r.route_id', '=', 'v.route_id')
            ->where('v.observed_at', '>', now()->utc()->subMinutes(3)->format('Y-m-d H:i:s'))
            ->whereNotNull('v.latitude')->whereNotNull('v.longitude')
            ->whereBetween('v.latitude', [47, 48])
            ->whereBetween('v.longitude', [18, 20])
            ->get(['v.vehicle_id as id', 'r.route_short_name as name', 'r.route_type', 'v.vehicle_label', 'v.latitude as lat', 'v.longitude as lon']);

        return $rows->map(fn ($r) => [
            'id' => $r->id, 'name' => $r->name, 'lat' => (float) $r->lat, 'lon' => (float) $r->lon,
            'route_type' => $r->route_type === null ? null : (int) $r->route_type,
            'tooltip' => trim(($r->name ?? '').' '.$r->vehicle_label),
        ])->values()->all();
    }

    // ==================================================================
    // 4. oldal - Elemzes
    // ==================================================================

    /** Top3 / Bottom3 ma. */
    public function top3Bottom3(): array
    {
        $ma = MetricsBuilder::todayBp();
        $rows = DB::table('kfg_agg_route_day as d')
            ->join('kfg_st_route as r', 'r.route_id', '=', 'd.route_id')
            ->where('d.nap', $ma)
            ->whereNotNull('d.score')
            ->groupBy('r.route_short_name')
            ->get([
                'r.route_short_name as vonal',
                DB::raw('round(avg(d.score), 1) as pontszam'),
                DB::raw('round(avg(d.median_delay_s)/60, 1) as median_perc'),
                DB::raw('sum(d.obs_count) as megfigyeles'),
            ])
            ->sortByDesc('pontszam')->values();

        $osszes = $rows->count();
        $result = [];
        foreach ($rows as $i => $row) {
            $helyezes = $i + 1;
            if ($helyezes <= 3) {
                $row->csoport = 'Top '.$helyezes;
            } elseif ($helyezes > $osszes - 3) {
                $row->csoport = 'Bottom '.($osszes - $helyezes + 1);
            } else {
                continue;
            }
            $result[] = $row;
        }

        return $result;
    }

    /** Teljes rangsor ma. */
    public function rankingToday(): array
    {
        $ma = MetricsBuilder::todayBp();
        $rows = DB::table('kfg_agg_route_hour as a')
            ->join('kfg_st_route as r', 'r.route_id', '=', 'a.route_id')
            ->where('a.nap', $ma)
            ->whereIn('a.route_id', MetricsBuilder::chosenRouteIds())
            ->groupBy('r.route_short_name', 'a.route_id')
            ->get([
                'r.route_short_name as vonal', 'a.route_id',
                DB::raw('sum(a.obs_count) as megfigyelesek'),
                DB::raw('round(avg(a.median_dep_delay)/60, 1) as median_perc'),
                DB::raw('round(avg(a.pct_dep_gt5), 1) as pct_gt5'),
            ]);

        $result = [];
        foreach ($rows as $row) {
            $row->pontszam = $this->metrics->reliabilityScore($row->route_id, $ma);
            $result[] = $row;
        }
        usort($result, fn ($a, $b) => ($b->pontszam ?? -1) <=> ($a->pontszam ?? -1));

        return $result;
    }

    /** Ket vonal orankenti medianja ma (elemzes napi-chart: 4-6 vs 4). */
    public function routeHourlyMedianByShortName(string $shortName): array
    {
        return DB::table('kfg_agg_route_hour as a')
            ->join('kfg_st_route as r', 'r.route_id', '=', 'a.route_id')
            ->where('r.route_short_name', $shortName)
            ->where('a.nap', MetricsBuilder::todayBp())
            ->groupBy('a.ora')
            ->orderBy('a.ora')
            ->get(['a.ora', DB::raw('round(avg(a.median_dep_delay)/60, 1) as keses_perc')])
            ->all();
    }

    /** Elorejelzes a kovetkezo orara. */
    public function predictions(): array
    {
        // The table keeps every past forecast (key: route, day, hour); show only the newest one.
        $latest = DB::table('kfg_pred_next')
            ->orderByDesc('pred_nap')->orderByDesc('pred_ora')
            ->first(['pred_nap', 'pred_ora']);
        if ($latest === null) {
            return [];
        }

        return DB::table('kfg_pred_next as p')
            ->join('kfg_st_route as r', 'r.route_id', '=', 'p.route_id')
            ->where('p.pred_nap', $latest->pred_nap)
            ->where('p.pred_ora', $latest->pred_ora)
            ->orderByDesc('p.pred_score')
            ->get(['r.route_short_name as vonal', 'p.pred_score as vart_pontszam', 'p.days_used as elozmeny_napok'])
            ->all();
    }

    /** Csapadek hatasa a pontossagra (orai osszevetes). */
    public function weatherImpact(): array
    {
        $rows = DB::table('kfg_agg_route_hour as a')
            ->join('kfg_weather_hour as w', function ($j) {
                $j->on('w.nap', '=', 'a.nap')->on('w.ora', '=', 'a.ora');
            })
            ->whereIn('a.route_id', MetricsBuilder::chosenRouteIds())
            ->select(['w.precip_mm', 'a.pct_dep_gt5'])
            ->get();

        $buckets = ['nem esett' => [], 'gyenge (0-1 mm)' => [], 'csapadékos (1 mm felett)' => []];
        foreach ($rows as $r) {
            $bucket = $r->precip_mm == 0 ? 'nem esett' : ($r->precip_mm < 1 ? 'gyenge (0-1 mm)' : 'csapadékos (1 mm felett)');
            $buckets[$bucket][] = $r->pct_dep_gt5;
        }

        $result = [];
        foreach ($buckets as $label => $values) {
            if ($values === []) {
                continue;
            }
            $result[] = (object) [
                'csapadek' => __($label),
                'atlag_gt5_pct' => round(array_sum($values) / count($values), 1),
                'ora_megfigyelesek' => count($values),
            ];
        }

        return $result;
    }

    /** BKK zavarok es a keses kapcsolata (orai osszevetes). */
    public function alertCorrelation(): array
    {
        $zavarOrak = [];
        $alerts = DB::table('kfg_rt_alert_entity as ae')
            ->join('kfg_rt_alert as al', 'al.alert_row_id', '=', 'ae.alert_row_id')
            ->where('ae.affects_chosen', true)
            ->select('al.observed_at')
            ->cursor();
        foreach ($alerts as $a) {
            $bp = Carbon::parse($a->observed_at, 'UTC')->setTimezone('Europe/Budapest');
            $zavarOrak[$bp->toDateString().'|'.$bp->format('H')] = true;
        }

        $rows = DB::table('kfg_agg_route_hour')
            ->whereIn('route_id', MetricsBuilder::chosenRouteIds())
            ->select(['nap', 'ora', 'pct_dep_gt5'])
            ->get();

        $buckets = ['zavaros óra' => [], 'zavar nélküli óra' => []];
        foreach ($rows as $r) {
            $key = Carbon::parse($r->nap)->toDateString().'|'.str_pad((string) $r->ora, 2, '0', STR_PAD_LEFT);
            $buckets[isset($zavarOrak[$key]) ? 'zavaros óra' : 'zavar nélküli óra'][] = $r->pct_dep_gt5;
        }

        $result = [];
        foreach ($buckets as $label => $values) {
            if ($values === []) {
                continue;
            }
            $result[] = (object) [
                'allapot' => __($label),
                'atlag_gt5_pct' => round(array_sum($values) / count($values), 1),
                'ora_megfigyelesek' => count($values),
            ];
        }

        return $result;
    }

    /**
     * Alerts OK-ELEMZESE (zavarok visszamero hatasa):
     * zavaros ora >5 perc aranya vs. az adott ora eddigi atlaga.
     * A legfrissebb 20 sor, a zavar szovegevel egyutt.
     */
    public function alertImpactList(int $limit = 20): array
    {
        return DB::table('kfg_alert_impact as i')
            ->join('kfg_rt_alert as al', 'al.alert_row_id', '=', 'i.alert_row_id')
            ->join('kfg_st_route as r', 'r.route_id', '=', 'i.route_id')
            ->orderByDesc('i.impact_id')
            ->limit($limit)
            ->get([
                'i.nap', 'i.ora', 'r.route_short_name as vonal',
                'al.header_text as zavar',
                DB::raw('round(i.pct_gt5_zavaros_ora) as zavaros_ora_pct'),
                DB::raw('round(i.pct_gt5_atlag) as atlag_pct'),
                DB::raw('round(i.kulonbseg_pct) as elteres_pct'),
            ])->all();
    }

    /** 4-6 kovetesi szabalytalansag (CV) ma, 15 perces ablakonkent. */
    public function headwayCvToday(string $shortName = '4-6'): array
    {
        $rows = DB::table('kfg_agg_headway as h')
            ->join('kfg_st_route as r', 'r.route_id', '=', 'h.route_id')
            ->where('r.route_short_name', $shortName)
            ->where('h.nap', MetricsBuilder::todayBp())
            ->groupBy('h.slot')
            ->orderBy('h.slot')
            ->get(['h.slot', DB::raw('avg(h.cv) as cv')]);

        return $rows->map(fn ($r) => (object) [
            'slot' => Carbon::parse($r->slot, 'UTC')->setTimezone('Europe/Budapest')->format('H:i'),
            'cv' => round($r->cv, 3),
        ])->all();
    }

    /** Tervezett vs. megfigyelt jaratok ma, orankent. */
    public function missingToday(): array
    {
        return DB::table('kfg_agg_missing as m')
            ->join('kfg_st_route as r', 'r.route_id', '=', 'm.route_id')
            ->where('m.nap', MetricsBuilder::todayBp())
            ->whereIn('m.route_id', MetricsBuilder::chosenRouteIds())
            ->orderBy('r.route_short_name')->orderBy('m.ora')
            ->get(['r.route_short_name as vonal', 'm.ora', 'm.scheduled_trips as tervezett',
                'm.observed_trips as megfigyelt', 'm.missing_trips as hianyzik'])
            ->all();
    }

    /** Napi pontszamok vonalankent (elmult napok; "elozo nap" jeloles). */
    public function routeScoresByDay(int $daysBack = 2): array
    {
        $ma = MetricsBuilder::todayBp();
        $from = Carbon::parse($ma)->subDays($daysBack)->toDateString();

        $rows = DB::table('kfg_agg_route_day as d')
            ->join('kfg_st_route as r', 'r.route_id', '=', 'd.route_id')
            ->where('d.nap', '>=', $from)
            ->whereIn('d.route_id', MetricsBuilder::chosenRouteIds())
            ->orderBy('d.nap')->orderByDesc('d.score')
            ->get(['r.route_short_name as vonal', 'd.nap', 'd.score as pontszam']);

        return $rows->map(fn ($r) => (object) [
            'vonal' => $r->vonal.($r->nap < $ma ? __(' (előző nap)') : ''),
            'pontszam' => $r->pontszam,
        ])->all();
    }

    /** Becslesi hiba orankent (top 20). */
    public function forecastToday(): array
    {
        return DB::table('kfg_agg_forecast as f')
            ->join('kfg_st_route as r', 'r.route_id', '=', 'f.route_id')
            ->where('f.nap', MetricsBuilder::todayBp())
            ->orderByDesc('f.med_abs_err_s')
            ->limit(20)
            ->get(['r.route_short_name as vonal', 'f.ora',
                DB::raw('round(f.med_abs_err_s) as med_hiba_s'),
                'f.within_1min_pct as egy_percen_belul_pct', 'f.obs_count as megfigyelesek'])
            ->all();
    }

    // ==================================================================
    // 8. oldal - Osszehasonlitas
    // ==================================================================

    /** Mai napi mutatok A vs B (6 soros mutato-tabla). */
    public function compareToday(string $routeA, string $routeB): array
    {
        $ma = MetricsBuilder::todayBp();
        $day = fn ($rid) => DB::table('kfg_agg_route_day')->where('route_id', $rid)->where('nap', $ma)->first();
        $missing = fn ($rid) => (int) DB::table('kfg_agg_missing')->where('route_id', $rid)->where('nap', $ma)->sum('missing_trips');

        $a = $day($routeA);
        $b = $day($routeB);

        $fmt = fn ($v, $dec = 1) => $v === null ? null : round($v, $dec);

        return [
            [__('Átlagos medián késés (perc)'), $fmt($a?->median_delay_s / 60), $fmt($b?->median_delay_s / 60)],
            [__('P90 késés (perc)'), $fmt($a?->p90_delay_s / 60), $fmt($b?->p90_delay_s / 60)],
            [__('>5 perc késés aránya (%)'), $fmt($a?->pct_gt5), $fmt($b?->pct_gt5)],
            [__('Megbízhatósági pontszám'), $fmt($a?->score), $fmt($b?->score)],
            [__('Hiányzó járatok (db)'), $missing($routeA), $missing($routeB)],
            [__('Megfigyelések (db)'), $a?->obs_count ?? 0, $b?->obs_count ?? 0],
        ];
    }

    /** Mai kovetesi szabalytalansag A vs B. */
    public function compareHeadway(string $routeA, string $routeB): array
    {
        $ma = MetricsBuilder::todayBp();

        return DB::table('kfg_agg_headway as h')
            ->join('kfg_st_route as r', 'r.route_id', '=', 'h.route_id')
            ->where('h.nap', $ma)
            ->whereIn('h.route_id', [$routeA, $routeB])
            ->groupBy('h.route_id', 'r.route_short_name')
            ->orderByDesc(DB::raw('max(h.cv)'))
            ->get([
                'r.route_short_name as vonal',
                DB::raw('round(avg(h.extra_wait_s)/60, 2) as tobbletvarakozas_perc'),
                DB::raw('round(max(h.cv), 3) as max_cv'),
                DB::raw('sum(h.events_count) as esemenyek'),
            ])->all();
    }

    // ==================================================================
    // 6. oldal - Naptar
    // ==================================================================

    /** Vonalankenti napi pontszam (naptar); css: kfg-jol/kozepes/rossz. */
    public function calendarScores(int $maxDays = 30): array
    {
        $from = Carbon::parse(MetricsBuilder::todayBp())->subDays($maxDays - 1)->toDateString();

        $rows = DB::table('kfg_agg_route_day as d')
            ->join('kfg_st_route as r', 'r.route_id', '=', 'd.route_id')
            ->whereIn('d.route_id', MetricsBuilder::chosenRouteIds())
            ->where('d.nap', '>=', $from)
            ->orderBy('d.nap')
            ->get(['d.nap', 'r.route_short_name as vonal', 'd.score', 'd.obs_count']);

        return $rows->map(fn ($r) => (object) [
            'nap' => $r->nap,
            'vonal' => $r->vonal,
            'score' => $r->score,
            'title' => $r->vonal.': '.$r->score.' '.__('pont').' · '.$r->obs_count.' '.__('megfigyelés'),
            'css_class' => $r->score >= 90 ? 'kfg-jol' : ($r->score >= 70 ? 'kfg-kozepes' : 'kfg-rossz'),
        ])->all();
    }

    /** Hálózati átlagpontszám napok szerint (a naptár összesítő sora). */
    public function calendarNetworkAvg(int $maxDays = 30): array
    {
        $from = Carbon::parse(MetricsBuilder::todayBp())->subDays($maxDays - 1)->toDateString();

        return DB::table('kfg_agg_route_day as d')
            ->whereIn('d.route_id', MetricsBuilder::chosenRouteIds())
            ->where('d.nap', '>=', $from)
            ->groupBy('d.nap')
            ->orderBy('d.nap')
            ->get(['d.nap', DB::raw('round(avg(d.score), 1) as atlag')])
            ->all();
    }

    // ==================================================================
    // 3. oldal - Adatminoseg
    // ==================================================================

    /** Lekerdezesek orankent (kfg_vw_quality_hourly portja). */
    public function qualityHourly(int $limit = 100): array
    {
        $rows = DB::table('kfg_rt_raw')
            ->whereNotIn('feed_type', [BkkFetcher::FEED_GTFS_ZIP, BkkFetcher::FEED_WEATHER])
            ->orderByDesc('fetched_at')
            ->limit($limit * 40) // ora x feed csoportositas elott nyers sorok
            ->get(['feed_type', 'fetched_at', 'http_status', 'payload_bytes']);

        $groups = [];
        foreach ($rows as $r) {
            $bp = Carbon::parse($r->fetched_at, 'UTC')->setTimezone('Europe/Budapest');
            $oraKey = $bp->format('Y-m-d H:00');
            $key = $oraKey.'|'.$r->feed_type;
            $g = $groups[$key] ??= [
                'ora' => $oraKey, 'ora_sort' => $bp->format('Y-m-d H:i'), 'feed' => $r->feed_type,
                'lekerdezesek' => 0, 'sikeres' => 0, 'hibas' => 0, 'percek' => [], 'meretek' => [],
            ];
            $g['lekerdezesek']++;
            $r->http_status == 200 ? $g['sikeres']++ : $g['hibas']++;
            $g['percek'][$bp->format('Y-m-d H:i')] = true;
            if ($r->payload_bytes > 0) {
                $g['meretek'][] = $r->payload_bytes;
            }
        }

        $result = [];
        foreach ($groups as $g) {
            $result[] = (object) [
                'ora' => $g['ora'],
                'feed' => $g['feed'],
                'lekerdezesek' => $g['lekerdezesek'],
                'sikeres' => $g['sikeres'],
                'hibas' => $g['hibas'],
                'perc_lefedve' => count($g['percek']),
                'atlag_meret' => $g['meretek'] ? round(array_sum($g['meretek']) / count($g['meretek'])) : null,
            ];
        }
        usort($result, fn ($a, $b) => strcmp($b->ora, $a->ora) ?: strcmp($a->feed, $b->feed));

        return array_slice($result, 0, $limit);
    }

    /** Latott jarmuvek/jaratok orankent (kfg_vw_quality_obs_hourly portja). */
    public function qualityObsHourly(int $hours = 48): array
    {
        $from = now()->utc()->subHours($hours)->format('Y-m-d H:i:s');

        $result = [];

        $vpGroups = [];
        foreach ($this->observationsByHour('kfg_rt_vehicle_position', 'vehicle_id', $from) as $r) {
            $vpGroups[$r->ora][$r->azonosito] = true;
        }
        foreach ($vpGroups as $ora => $set) {
            $result[] = (object) ['ora' => $ora, 'tipus' => 'JARMU', 'darab' => count($set)];
        }

        $tuGroups = [];
        $tuRows = [];
        foreach ($this->observationsByHour('kfg_rt_trip_update', 'trip_id', $from) as $r) {
            $tuGroups[$r->ora][$r->azonosito] = true;
            $tuRows[$r->ora] = ($tuRows[$r->ora] ?? 0) + $r->darab;
        }
        foreach ($tuGroups as $ora => $set) {
            $result[] = (object) ['ora' => $ora, 'tipus' => 'JARAT', 'darab' => count($set)];
        }
        foreach ($tuRows as $ora => $n) {
            $result[] = (object) ['ora' => $ora, 'tipus' => 'TU_SOR', 'darab' => $n];
        }

        usort($result, fn ($a, $b) => strcmp($b->ora, $a->ora) ?: strcmp($a->tipus, $b->tipus));

        return array_slice($result, 0, 100);
    }

    /**
     * Sorok szama UTC-orankent es azonositonkent. Az adatbazis csoportosit: a ket
     * napnyi nyers sor (tobb mint egymillio) beolvasasa 15 masodpercig tartott.
     */
    private function observationsByHour(string $table, string $idColumn, string $from): iterable
    {
        $oraUtc = 'substr(cast(observed_at as varchar(30)), 1, 13)';
        $cimkek = []; // UTC-ora -> budapesti ora

        $rows = DB::table($table)
            ->where('observed_at', '>=', $from)
            ->selectRaw("$oraUtc as ora_utc, $idColumn as azonosito, count(*) as darab")
            ->groupByRaw("$oraUtc, $idColumn")
            ->cursor();

        foreach ($rows as $r) {
            $r->ora = $cimkek[$r->ora_utc] ??= Carbon::parse($r->ora_utc.':00:00', 'UTC')
                ->setTimezone('Europe/Budapest')->format('Y-m-d H:00');
            yield $r;
        }
    }

    /** Gyanus orak (keves sikeres lekerdezes; kfg_vw_quality_gaps portja). */
    public function qualityGaps(): array
    {
        return collect($this->qualityHourly(500))
            ->filter(fn ($r) => $r->sikeres < 45)
            ->map(fn ($r) => (object) [
                'ora' => $r->ora, 'feed' => $r->feed,
                'sikeres' => $r->sikeres, 'perc_lefedve' => $r->perc_lefedve,
                'allapot' => 'LYUK',
            ])
            ->values()->all();
    }

    /** Kulso API-k allapot-kartyai (api-status region portja, 5 kartya). */
    public function apiStatusCards(): array
    {
        $cards = [];

        // 1. BKK GTFS-RT gyujto
        $rt = DB::table('kfg_rt_raw')
            ->whereIn('feed_type', [BkkFetcher::FEED_TRIP_UPDATES, BkkFetcher::FEED_VEHICLE_POSITIONS, BkkFetcher::FEED_ALERTS])
            ->where('fetched_at', '>', now()->utc()->subDay()->format('Y-m-d H:i:s'))
            ->selectRaw('sum(case when http_status = 200 then 1 else 0 end) as ok_n, sum(case when http_status <> 200 or http_status is null then 1 else 0 end) as bad_n')
            ->first();
        $cards[] = $this->statusCard(__('BKK GTFS-RT gyűjtő'), $rt?->ok_n ?? 0, $rt?->bad_n ?? 0,
            __(':ok sikeres / :bad hibás hívás az elmúlt 24 órában', ['ok' => $rt?->ok_n ?? 0, 'bad' => $rt?->bad_n ?? 0]));

        // 2. BKK statikus menetrend
        $lastZip = DB::table('kfg_rt_raw')
            ->where('feed_type', BkkFetcher::FEED_GTFS_ZIP)->where('http_status', 200)
            ->max('fetched_at');
        $zipOk = $lastZip && $lastZip > now()->utc()->subHours(36)->format('Y-m-d H:i:s');
        $lastZipBp = $lastZip ? Carbon::parse($lastZip, 'UTC')->setTimezone('Europe/Budapest')->format('m-d H:i') : __('soha');
        $zipStatus = $zipOk ? __('✓ működik') : __('⚠ régi');
        $cards[] = [
            'cim' => __('BKK statikus menetrend (GTFS zip)'),
            'ertek' => $zipStatus,
            'felirat' => __(':status · utolsó sikeres letöltés: :ido', ['status' => $zipStatus, 'ido' => $lastZipBp]),
        ];

        // 3-5. Groq / ntfy / open-meteo
        $services = ['GROQ' => __('Groq (AI-asszisztens)'), 'NTFY' => __('ntfy.sh (push-értesítés)'), 'OPENMETEO' => __('open-meteo (időjárás)')];
        foreach ($services as $svc => $cim) {
            $rows = DB::table('kfg_api_status')
                ->where('service', $svc)
                ->where('checked_at', '>', now()->utc()->subDay()->format('Y-m-d H:i:s'))
                ->get(['ok_flag', 'checked_at', 'latency_ms']);
            $okN = $rows->where('ok_flag', true)->count();
            $badN = $rows->where('ok_flag', false)->count();
            $lastOk = $rows->where('ok_flag', true)->max('checked_at');
            $latency = $rows->max('latency_ms');
            $lastOkBp = $lastOk ? Carbon::parse($lastOk, 'UTC')->setTimezone('Europe/Budapest')->format('H:i') : '–';

            if ($svc === 'NTFY' && ! $this->ntfyEnabled()) {
                $cards[] = ['cim' => $cim, 'ertek' => __('– kikapcsolva'), 'felirat' => __('Az NTFY_TOPIC nincs beállítva, az ntfy-értesítés ki van kapcsolva.')];

                continue;
            }
            if ($rows->isEmpty()) {
                $cards[] = ['cim' => $cim, 'ertek' => __('– nincs még próba'), 'felirat' => __('A próbák 15 percenként futnak (kfg:probe-apis).')];

                continue;
            }
            $cards[] = $this->statusCard($cim, $okN, $badN,
                __(':ok sikeres / :bad sikertelen próba · utolsó: :ido · :latency ms', ['ok' => $okN, 'bad' => $badN, 'ido' => $lastOkBp, 'latency' => $latency ?? '–']));
        }

        return $cards;
    }

    private function ntfyEnabled(): bool
    {
        return app(NtfyNotifier::class)->enabled();
    }

    private function statusCard(string $cim, int $okN, int $badN, string $felirat): array
    {
        if ($badN === 0 && $okN > 0) {
            $ertek = __('✓ működik');
        } elseif ($okN > 0) {
            $ertek = __('⚠ részleges hiba');
        } else {
            $ertek = __('✗ hiba');
        }

        return ['cim' => $cim, 'ertek' => $ertek, 'felirat' => $ertek.' · '.$felirat];
    }

    // ==================================================================
    // 9. oldal - 3 nap egyben (a teljes gyujtesi idoszak)
    // ==================================================================

    /** Vonalankenti rangsor - a teljes idoszak. */
    public function rankingAllTime(): array
    {
        return DB::table('kfg_agg_route_day as d')
            ->join('kfg_st_route as r', 'r.route_id', '=', 'd.route_id')
            ->whereIn('d.route_id', MetricsBuilder::chosenRouteIds())
            ->groupBy('r.route_short_name')
            ->orderByDesc(DB::raw('avg(d.score)'))
            ->get([
                'r.route_short_name as vonal',
                DB::raw('count(distinct d.nap) as napok'),
                DB::raw('round(avg(d.median_delay_s)/60, 1) as median_perc'),
                DB::raw('round(avg(d.p90_delay_s)/60, 1) as p90_perc'),
                DB::raw('round(avg(d.pct_gt5), 1) as pct_gt5'),
                DB::raw('round(avg(d.score), 1) as pontszam'),
                DB::raw('sum(d.obs_count) as megfigyeles'),
            ])->all();
    }

    /** Hianyzo jaratok napok szerint (teljes idoszak). */
    public function missingAllTime(): array
    {
        return DB::table('kfg_agg_missing as m')
            ->join('kfg_st_route as r', 'r.route_id', '=', 'm.route_id')
            ->groupBy('m.nap', 'r.route_short_name')
            ->orderByDesc('m.nap')->orderByDesc(DB::raw('sum(m.missing_trips)'))
            ->limit(60)
            ->get([
                'm.nap', 'r.route_short_name as vonal',
                DB::raw('sum(m.scheduled_trips) as tervezett'),
                DB::raw('sum(m.observed_trips) as lathato'),
                DB::raw('sum(m.missing_trips) as hianyzo'),
            ])->all();
    }

    /** Pontossag a nap folyaman - atlag a teljes idoszakon (oras chart). */
    public function hourlyAllTime(): array
    {
        return DB::table('kfg_agg_route_hour as a')
            ->whereIn('a.route_id', MetricsBuilder::chosenRouteIds())
            ->groupBy('a.ora')
            ->orderBy('a.ora')
            ->get(['a.ora', DB::raw('round(avg(a.median_dep_delay)/60, 1) as keses')])
            ->all();
    }

    /** Kovetesi szabalytalansag - a teljes idoszak. */
    public function headwayAllTime(): array
    {
        return DB::table('kfg_agg_headway as h')
            ->join('kfg_st_route as r', 'r.route_id', '=', 'h.route_id')
            ->groupBy('r.route_short_name')
            ->orderByDesc(DB::raw('max(h.cv)'))
            ->get([
                'r.route_short_name as vonal',
                DB::raw('count(distinct h.nap) as napok'),
                DB::raw('round(avg(h.extra_wait_s)/60, 2) as tobblet_perc'),
                DB::raw('round(max(h.cv), 3) as max_cv'),
                DB::raw('sum(h.events_count) as esemenyek'),
            ])->all();
    }

    /** FUTAR-becsles pontossaga - a teljes idoszak. */
    public function forecastAllTime(): array
    {
        return DB::table('kfg_agg_forecast as f')
            ->join('kfg_st_route as r', 'r.route_id', '=', 'f.route_id')
            ->groupBy('r.route_short_name')
            ->orderBy(DB::raw('avg(f.med_abs_err_s)'))
            ->get([
                'r.route_short_name as vonal',
                DB::raw('count(distinct f.nap) as napok'),
                DB::raw('round(avg(f.med_abs_err_s), 1) as median_hiba_mp'),
                DB::raw('round(avg(f.within_1min_pct), 1) as percen_belul_pct'),
                DB::raw('sum(f.obs_count) as megfigyeles'),
            ])->all();
    }

    // ==================================================================
    // AI-asszisztens eszkoz-adatok (a 4 retrieveData eszkoz portja)
    // ==================================================================

    /** keses_adatok eszkoz: az utolso 3 budapesti nap osszegzese. */
    public function aiKesesAdatok(): array
    {
        $from = Carbon::parse(MetricsBuilder::todayBp())->subDays(2)->toDateString();

        $rows = DB::table('kfg_agg_route_hour as a')
            ->join('kfg_st_route as r', 'r.route_id', '=', 'a.route_id')
            ->where('a.nap', '>=', $from)
            ->groupBy('a.nap', 'r.route_short_name')
            ->orderBy('a.nap')->orderByDesc(DB::raw('avg(a.median_dep_delay)'))
            ->get([
                'a.nap', 'r.route_short_name as vonal',
                DB::raw('round(avg(a.median_dep_delay)/60, 1) as median_perc'),
                DB::raw('round(avg(a.pct_dep_gt5), 1) as pct_gt5'),
                DB::raw('sum(a.obs_count) as megfigyeles'),
            ]);

        return $rows->map(fn ($r) => [
            'nap' => $r->nap, 'vonal' => $r->vonal,
            'median_perc' => $r->median_perc, 'pct_gt5' => $r->pct_gt5,
        ])->all();
    }

    /** kovetesi_adatok eszkoz: mai kovetesi szabalytalansag. */
    public function aiKovetesiAdatok(): array
    {
        $rows = DB::table('kfg_agg_headway as h')
            ->join('kfg_st_route as r', 'r.route_id', '=', 'h.route_id')
            ->where('h.nap', MetricsBuilder::todayBp())
            ->groupBy('r.route_short_name')
            ->orderByDesc(DB::raw('max(h.cv)'))
            ->get([
                'r.route_short_name as vonal',
                DB::raw('round(max(h.cv), 3) as max_cv'),
                DB::raw('round(avg(h.extra_wait_s)/60, 2) as atlagos_plusz_varakozas_perc'),
                DB::raw('sum(h.events_count) as esemenyek'),
            ]);

        return $rows->map(fn ($r) => (array) $r)->all();
    }

    /** hianyzo_jaratok eszkoz: mai tervezett vs latott jaratok. */
    public function aiHianyzoJaratok(): array
    {
        $rows = DB::table('kfg_agg_missing as m')
            ->join('kfg_st_route as r', 'r.route_id', '=', 'm.route_id')
            ->where('m.nap', MetricsBuilder::todayBp())
            ->groupBy('r.route_short_name')
            ->orderByDesc(DB::raw('sum(m.missing_trips)'))
            ->get([
                'r.route_short_name as vonal',
                DB::raw('sum(m.scheduled_trips) as tervezett'),
                DB::raw('sum(m.observed_trips) as lathato'),
                DB::raw('sum(m.missing_trips) as hianyzo'),
            ]);

        return $rows->map(fn ($r) => (array) $r)->all();
    }

    /** idojaras_hatas eszkoz: mai orankenti csapadek + kesesarany. */
    public function aiIdojarasHatas(): array
    {
        $rows = DB::table('kfg_weather_hour as w')
            ->join('kfg_agg_route_hour as a', function ($j) {
                $j->on('a.nap', '=', 'w.nap')->on('a.ora', '=', 'w.ora');
            })
            ->where('w.nap', MetricsBuilder::todayBp())
            ->groupBy('w.ora', 'w.precip_mm', 'w.temp_c')
            ->orderBy('w.ora')
            ->get([
                'w.ora', 'w.precip_mm as csapadek_mm', 'w.temp_c as homerseklet_c',
                DB::raw('round(avg(a.pct_dep_gt5), 1) as atlagos_gt5_pct'),
                DB::raw('sum(a.obs_count) as megfigyeles'),
            ]);

        return $rows->map(fn ($r) => (array) $r)->all();
    }
}
