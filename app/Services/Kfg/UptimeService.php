<?php

namespace App\Services\Kfg;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Folyamatossagi bizonyitek (kfg_vw_uptime nezet portja).
 *
 * A jelenlegi, megszakitas nelkuli rogzitesi szakasz kezdete es hossza
 * ezredmasodperc-pontosan. Megszakitas = a TRIP_UPDATES es VEHICLE_POSITIONS
 * feedek sikeres (HTTP 200) lekerdezesei kozott 5 percnel hosszabb szunet
 * (a gyujto percenkent fut, igy 5 perc hiany mar tenyleges leallas).
 */
class UptimeService
{
    public const GAP_SECONDS = 300;

    /**
     * @return array{run_start: string|null, run_start_bp: string|null, nap: int, ora: int, perc: int, mp: int, ezredmp: int, szoveg: string, eltelt_mp: float}
     */
    public function current(): array
    {
        $runStart = $this->runStart();

        if ($runStart === null) {
            return [
                'run_start' => null,
                'run_start_bp' => null,
                'nap' => 0, 'ora' => 0, 'perc' => 0, 'mp' => 0, 'ezredmp' => 0,
                'szoveg' => 'Még nincs sikeres rögzítés',
                'eltelt_mp' => 0.0,
            ];
        }

        return self::describe($runStart);
    }

    /**
     * A 'szoveg' a felulet nyelven (__()); a 'szoveg' kulcs maga valtozatlan
     * marad, mert a mintaexport (kfg:export-samples) gepi kimenete.
     *
     * @param  array{run_start: string|null, nap: int, ora: int, perc: int, mp: int, ezredmp: int}  $upt
     */
    public static function label(array $upt): string
    {
        if ($upt['run_start'] === null) {
            return __('Még nincs sikeres rögzítés');
        }

        return ($upt['nap'] > 0 ? $upt['nap'].' '.__('nap').' ' : '')
            .$upt['ora'].' '.__('óra').' '.$upt['perc'].' '.__('perc').' '
            .$upt['mp'].' '.__('mp').' '.$upt['ezredmp'].' '.__('ezredmp');
    }

    /** A megszakitas nelkuli szakasz kezdete (UTC string vagy null). */
    public function runStart(): ?string
    {
        $driver = DB::getDriverName();

        if ($driver === 'sqlite') {
            $row = DB::selectOne("
                with s as (
                  select fetched_at,
                         lag(fetched_at) over (order by fetched_at) as prev
                  from kfg_rt_raw
                  where http_status = 200
                    and feed_type in ('TRIP_UPDATES','VEHICLE_POSITIONS')
                )
                select max(fetched_at) as run_start
                from s
                where prev is not null
                  and (julianday(fetched_at) - julianday(prev)) * 86400 > ?
            ", [self::GAP_SECONDS]);
        } else {
            $row = DB::selectOne("
                with s as (
                  select fetched_at,
                         lag(fetched_at) over (order by fetched_at) as prev
                  from kfg_rt_raw
                  where http_status = 200
                    and feed_type in ('TRIP_UPDATES','VEHICLE_POSITIONS')
                )
                select max(fetched_at) as run_start
                from s
                where prev is not null
                  and extract(epoch from fetched_at) - extract(epoch from prev) > ?
            ", [self::GAP_SECONDS]);
        }

        if ($row?->run_start) {
            return $row->run_start;
        }

        // sosem volt lyuk: az elso sikeres fetchtol fut
        return DB::table('kfg_rt_raw')
            ->where('http_status', 200)
            ->whereIn('feed_type', ['TRIP_UPDATES', 'VEHICLE_POSITIONS'])
            ->min('fetched_at');
    }

    /**
     * Az eltelt ido felbontasa (nap/ora/perc/mp/ezredmp) - a nezet oszlopai.
     *
     * @return array{run_start: string, run_start_bp: string, nap: int, ora: int, perc: int, mp: int, ezredmp: int, szoveg: string, eltelt_mp: float}
     */
    public static function describe(string $runStartUtc): array
    {
        $start = Carbon::parse($runStartUtc, 'UTC');
        $eltelt = microtime(true) - $start->getTimestamp();

        $nap = (int) floor($eltelt / 86400);
        $ora = (int) floor(($eltelt - $nap * 86400) / 3600);
        $perc = (int) floor(($eltelt - $nap * 86400 - $ora * 3600) / 60);
        $mpFloat = $eltelt - $nap * 86400 - $ora * 3600 - $perc * 60;
        $mp = (int) floor($mpFloat);
        $ezred = (int) round(($mpFloat - $mp) * 1000);

        $szoveg = ($nap > 0 ? "{$nap} nap " : '')."{$ora} óra {$perc} perc {$mp} mp {$ezred} ezredmp";

        return [
            'run_start' => $runStartUtc,
            'run_start_bp' => $start->copy()->setTimezone('Europe/Budapest')->format('Y-m-d H:i:s'),
            'nap' => $nap, 'ora' => $ora, 'perc' => $perc, 'mp' => $mp, 'ezredmp' => $ezred,
            'szoveg' => $szoveg,
            'eltelt_mp' => $eltelt,
        ];
    }
}
