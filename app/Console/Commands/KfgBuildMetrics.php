<?php

namespace App\Console\Commands;

use App\Services\Kfg\MetricsBuilder;
use Illuminate\Console\Command;

/**
 * Orankenti aggregacio (Oracle: kfg_metrics.build_all portja):
 * route_hourly, headway, trip_map, missing, stop_day, route_day, forecast,
 * alerts, prediction + retencio (purge). Atfedes-vedelmet a scheduler
 * (->withoutOverlapping) ad.
 */
class KfgBuildMetrics extends Command
{
    protected $signature = 'kfg:build-metrics {--nap= : Budapesti nap (Y-m-d), alapertelmezett: ma}';

    protected $description = 'Aggregalt megbizhatosagi mutatok ujraepitese (orankenti job)';

    public function handle(MetricsBuilder $metrics): int
    {
        $nap = $this->option('nap');

        if ($nap) {
            // Egy konkret nap TELJES ujraepitese (pl. hibas futas utan)
            $metrics->buildScheduled($nap);
            $metrics->buildRouteHourly($nap, 0);
            $metrics->buildHeadway($nap);
            $metrics->buildTripMap();
            $metrics->buildMissingTrips($nap);
            $metrics->buildStopDay($nap, 0);
            $metrics->buildRouteDay($nap);
            $metrics->buildForecast($nap, 0);
            $metrics->buildAlerts($nap);
            $metrics->buildAlertImpact($nap);
            $metrics->buildHeadwayPrediction($nap);
            $metrics->buildStopPrediction($nap);
            $this->info("Ujraepitve (teljes): {$nap}");
        } else {
            $metrics->buildAll();
            $this->info('Az orankenti aggregacio lefutott.');
        }

        return self::SUCCESS;
    }
}
