<?php

namespace App\Console\Commands;

use App\Services\Kfg\FeedParser;
use Illuminate\Console\Command;

/**
 * Percenkenti feldolgozas: nyers -> feldolgozott (Oracle: kfg_fetch.run_parse).
 * Idempotens: a (raw_id, ...) unique kulcsok miatt az ujrafuttatas biztonsagos.
 */
class KfgParse extends Command
{
    protected $signature = 'kfg:parse {--limit=100 : Egyszerre feldolgozott nyers sorok szama}
                           {--reparse= : Egy ERROR statuszu nyers sor ujrafeldolgozasa (raw_id)}';

    protected $description = 'Nyers GTFS-RT payloadok dekodolasa a feldolgozott tablakra';

    public function handle(FeedParser $parser): int
    {
        if ($rawId = $this->option('reparse')) {
            $parser->reparse((int) $rawId);
            $this->info("Ujrafeldolgozva: {$rawId}");

            return self::SUCCESS;
        }

        $n = $parser->parsePending((int) $this->option('limit'));
        if ($n > 0) {
            $this->info("{$n} nyers sor feldolgozva.");
        }

        return self::SUCCESS;
    }
}
