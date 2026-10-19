<?php

namespace App\Console\Commands;

use App\Services\Kfg\BkkFetcher;
use Illuminate\Console\Command;

/** Kulso API-k egeszsegugy probai (Oracle: KFG_PROBE_APIS job): Groq, ntfy, open-meteo. */
class KfgProbeApis extends Command
{
    protected $signature = 'kfg:probe-apis';

    protected $description = 'Kulso szolgaltatasok (GROQ/NTFY/OPENMETEO) elerhetosegenek probaja';

    public function handle(BkkFetcher $fetcher): int
    {
        $fetcher->probeApis();
        $this->info('API-probak lefutottak.');

        return self::SUCCESS;
    }
}
