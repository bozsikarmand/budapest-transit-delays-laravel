<?php

namespace App\Console\Commands;

use App\Services\Kfg\BkkFetcher;
use Illuminate\Console\Command;

/**
 * Percenkenti RT gyujtes: TripUpdates + VehiclePositions, es minden 5.
 * percben Alerts (Oracle: kfg_fetch.run_rt_fetch portja).
 *
 * Egy kiesett lekerdezes sosem allitja le a gyujtot (a fetcher nyeli a
 * kiveteleket, a hibak a kfg_rt_raw tablaba naplozodnak).
 */
class KfgFetchRt extends Command
{
    protected $signature = 'kfg:fetch-rt';

    protected $description = 'GTFS-RT feedek letoltese (TU + VP; Alerts minden 5. percben)';

    public function handle(BkkFetcher $fetcher): int
    {
        if (! $fetcher->apiKeyConfigured()) {
            $this->warn('A BKK API kulcs nincs beallitva (php artisan kfg:set-key) - a gyujtes kihagyva.');

            return self::SUCCESS;
        }

        $tu = $fetcher->fetchRtFeed(BkkFetcher::FEED_TRIP_UPDATES);
        $vp = $fetcher->fetchRtFeed(BkkFetcher::FEED_VEHICLE_POSITIONS);

        $alerts = null;
        if ((int) now()->format('i') % 5 === 0) {
            $alerts = $fetcher->fetchRtFeed(BkkFetcher::FEED_ALERTS);
        }

        $this->info("TU: {$tu}, VP: {$vp}".($alerts !== null ? ", Alerts: {$alerts}" : ''));

        return self::SUCCESS;
    }
}
