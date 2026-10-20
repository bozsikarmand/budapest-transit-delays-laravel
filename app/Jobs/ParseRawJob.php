<?php

namespace App\Jobs;

use App\Services\Kfg\FeedParser;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Egy nyers (NEW) sor feldolgozasa soron kivul (queue).
 *
 * A parse alapertelmezetten percenkent, sorban fut (a 13 vonalhoz igy is
 * boven eleg); ez a job a skalazast adja hozza: 50+ vonalnal a
 * `kfg:parse --queue` a pending sorokat a `kfg` queue-ba dobja, amit
 * egy vagy tobb `queue:work --queue=kfg` worker dolgoz fel parhuzamosan.
 * A FeedParser::parseOne idempotens - az atfedes biztonsagos.
 */
class ParseRawJob implements ShouldQueue
{
    use Queueable;

    public $tries = 3;

    public function __construct(public int $rawId) {}

    public function handle(FeedParser $parser): void
    {
        $parser->parseOne($this->rawId);
    }
}
