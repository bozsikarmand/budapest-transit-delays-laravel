<?php

namespace App\Console\Commands;

use App\Services\Kfg\MetricsBuilder;
use Illuminate\Console\Command;

/**
 * Ejszakai TELJES napi ujraepites (Oracle: KFG_BUILD_FULL job portja,
 * 03:30 Europe/Budapest). Az orankenti inkrementalis futasok mellett
 * biztositek, hogy a lezart orak aggregatumai is pontosak.
 */
class KfgBuildFull extends Command
{
    protected $signature = 'kfg:build-full {--nap= : Budapesti nap (Y-m-d), alapertelmezett: ma}';

    protected $description = 'Teljes napi aggregacio-ujraepites (ejszakai job)';

    public function handle(MetricsBuilder $metrics): int
    {
        $nap = $this->option('nap');

        if ($nap) {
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
            $this->info("Teljes ujraepites kesz: {$nap}");
        } else {
            $metrics->buildAll(full: true);
            $this->info('A teljes napi ujraepites lefutott.');
        }

        return self::SUCCESS;
    }
}
