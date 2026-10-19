<?php

namespace App\Console\Commands;

use App\Services\Kfg\BkkFetcher;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Oraado (Oracle: KFG_WATCHDOG job portja): 3 percenkent ellenorzi, hogy
 * erkezett-e sikeres fetch az utolso 3 percben; ha nem, ujrainditja a
 * gyujtot (on-gyogyito vedelem).
 */
class KfgWatchdog extends Command
{
    protected $signature = 'kfg:watchdog';

    protected $description = 'Fetch-mentes idoszak eszlelese es a gyujto ujrainditasa';

    public function handle(BkkFetcher $fetcher): int
    {
        $utolso = DB::table('kfg_rt_raw')
            ->whereIn('feed_type', [BkkFetcher::FEED_TRIP_UPDATES, BkkFetcher::FEED_VEHICLE_POSITIONS])
            ->where('http_status', 200)
            ->max('fetched_at');

        $hatar = now()->utc()->subMinutes(3)->format('Y-m-d H:i:s');

        if ($utolso === null || $utolso < $hatar) {
            $this->warn('Nem erkezett sikeres fetch 3 perce - a gyujto ujrainditasa.');
            if ($fetcher->apiKeyConfigured()) {
                $fetcher->fetchRtFeed(BkkFetcher::FEED_TRIP_UPDATES);
                $fetcher->fetchRtFeed(BkkFetcher::FEED_VEHICLE_POSITIONS);
            }
        }

        return self::SUCCESS;
    }
}
