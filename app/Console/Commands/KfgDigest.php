<?php

namespace App\Console\Commands;

use App\Services\Kfg\MetricsBuilder;
use Illuminate\Console\Command;

/**
 * Napi osszefoglalo (Oracle: KFG_DIGEST job -> kfg_metrics.build_digest):
 * a tegnapi nap elemzese a kfg_daily_digest tablaba + ntfy push.
 */
class KfgDigest extends Command
{
    protected $signature = 'kfg:digest {--nap= : Az osszefoglalt nap (Y-m-d), alapertelmezett: tegnap}';

    protected $description = 'Napi osszefoglalo keszitese a kezdolapra + push-ertesites';

    public function handle(MetricsBuilder $metrics): int
    {
        $metrics->buildDigest($this->option('nap'));
        $this->info('A napi osszefoglalo elkeszult (ha volt eleg adat).');

        return self::SUCCESS;
    }
}
