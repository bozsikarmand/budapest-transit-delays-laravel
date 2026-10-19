<?php

namespace App\Console\Commands;

use App\Services\Kfg\BkkFetcher;
use App\Services\Kfg\GtfsStaticLoader;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Napi statikus GTFS frissites (Oracle: kfg_fetch.run_static_fetch portja):
 * a zip letoltese a RAW taroloba, majd azonnali betoltes a statikus tablakra.
 * (A menetrend valtozhat, ezert rendszeres frissites kell.)
 */
class KfgFetchStatic extends Command
{
    protected $signature = 'kfg:fetch-static';

    protected $description = 'Statikus GTFS zip letoltese es betoltese (routes/trips/stops/stop_times/calendar)';

    public function handle(BkkFetcher $fetcher, GtfsStaticLoader $loader): int
    {
        $result = $fetcher->fetchStaticGtfs();
        $this->info("GTFS_ZIP letoltes: {$result}");

        if ($result === 'NEW') {
            $rawId = DB::table('kfg_rt_raw')
                ->where('feed_type', BkkFetcher::FEED_GTFS_ZIP)
                ->where('parse_status', 'NEW')
                ->max('raw_id');

            if ($rawId) {
                $this->info('Betoltes folyamatban (stop_times szurt, ez eltarthat)...');
                $loader->loadFromRaw((int) $rawId);
                $status = DB::table('kfg_rt_raw')->where('raw_id', $rawId)->value('parse_status');
                $this->info("Betoltes eredmenye: {$status}");
            }
        }

        return self::SUCCESS;
    }
}
