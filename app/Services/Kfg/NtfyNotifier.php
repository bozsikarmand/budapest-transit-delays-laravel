<?php

namespace App\Services\Kfg;

use Illuminate\Support\Facades\Http;

/**
 * ntfy.sh push-ertesites (Oracle: kfg_notify csomag portja).
 *
 * A hivasok nem kritikusak: a hivo oldalon a hiba lenyelheto, a digest/alert
 * akkor is elkeszul, ha a push nem ment ki.
 */
class NtfyNotifier
{
    public function __construct(private ConfigService $config) {}

    /** A beallitott topic; ures string, ha nincs beallitva (NTFY_TOPIC). */
    public function topic(): string
    {
        return trim((string) $this->config->get('NTFY_TOPIC', ''));
    }

    /** Az ntfy-csatorna csak beallitott topic mellett el (alapbol kikapcsolva). */
    public function enabled(): bool
    {
        return $this->topic() !== '';
    }

    /**
     * Push kuldes. Visszater: sikeres-e (HTTP 200 vagy 307 elfogadott,
     * mint a PL/SQL-verzioban).
     */
    public function send(string $title, string $message): bool
    {
        if (! $this->enabled()) {
            return false;
        }

        $base = rtrim($this->config->get('NTFY_BASE_URL', 'https://ntfy.sh'), '/');
        $url = $base.'/'.$this->topic();

        $response = Http::withHeaders([
            'Title' => substr($title, 0, 200),
            'Priority' => '3',
        ])->withBody($message, 'text/plain; charset=utf-8')
            ->timeout(20)
            ->post($url);

        return in_array($response->status(), [200, 307]);
    }
}
