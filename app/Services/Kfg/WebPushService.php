<?php

namespace App\Services\Kfg;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * In-app Web Push (VAPID, kulfoldi fuggoseg nelkul).
 *
 * A web-push protokoll kezi implementacioja (RFC 8030 + RFC 8291):
 *  - VAPID: ES256 JWT (openssl) az Authorization fejlecben;
 *  - payload-titkosítás: ECDH-secreteken atmeno HKDF-bol szarmazo
 *    CEK/nonce, AES-128-GCM (aesgcm content-encoding);
 *  - 404/410 valasz = a feliratkozas megszunt -> toroljuk.
 *
 * A kulcsok a kfg_config tablaban laknak (VAPID_PUBLIC_KEY /
 * VAPID_PRIVATE_KEY, az utobbi titok); generalas: kfg:push-keys.
 * A kulcs SOSEM kerul naploba/kimenetbe - a publikus kulcs kivetelevel,
 * ami a bongeszonek kell a feliratkozashoz.
 */
class WebPushService
{
    /** VAPID JWT lejarat (mp) */
    private const JWT_TTL = 43200; // 12 ora

    public function __construct(private ConfigService $config) {}

    /** Van beallitva VAPID kulcspar? */
    public function isConfigured(): bool
    {
        return $this->publicKey() !== null && $this->privateKeyPem() !== null;
    }

    /** A bongeszonek adando publikus kulcs (base64url, 65 bajt nyers pont). */
    public function publicKey(): ?string
    {
        return $this->config->get('VAPID_PUBLIC_KEY');
    }

    public function subject(): string
    {
        $sub = $this->config->get('VAPID_SUBJECT') ?: env('VAPID_SUBJECT');

        return $sub ?: 'mailto:admin@kesesfigyelo.local';
    }

    // ------------------------------------------------------------------
    // Kulcsgeneralas (kfg:push-keys)
    // ------------------------------------------------------------------

    /**
     * Uj P-256 (prime256v1) kulcspar generalasa.
     *
     * @return array{public: string, private_pem: string}
     *                                                    public: base64url(0x04 || X || Y) - ezt latja a bongeszo
     *                                                    private_pem: "-----BEGIN EC PRIVATE KEY-----" PEM - ez a titok
     */
    public static function generateKeys(): array
    {
        $res = openssl_pkey_new([
            'curve_name' => 'prime256v1',
            'private_key_type' => OPENSSL_KEYTYPE_EC,
        ]);
        if ($res === false) {
            throw new \RuntimeException('EC kulcsgeneralas sikertelen (openssl)');
        }

        $details = openssl_pkey_get_details($res);
        // PHP 8.4-ben az EC koordinatak nyers 32 bajtban jonnek (hex helyett)
        $raw = "\x04".self::ecCoordToBin($details['ec']['x']).self::ecCoordToBin($details['ec']['y']);

        openssl_pkey_export($res, $pem);

        return ['public' => self::b64url($raw), 'private_pem' => $pem];
    }

    // ------------------------------------------------------------------
    // Feliratkozas-kezeles
    // ------------------------------------------------------------------

    public function subscribe(string $endpoint, string $p256dh, string $auth, ?string $userAgent = null): void
    {
        DB::table('kfg_push_subscription')->updateOrInsert(
            ['endpoint' => $endpoint],
            [
                'p256dh' => $p256dh,
                'auth' => $auth,
                'user_agent' => substr((string) $userAgent, 0, 512),
                'created_at' => now()->utc(),
            ]
        );
    }

    public function unsubscribe(string $endpoint): void
    {
        DB::table('kfg_push_subscription')->where('endpoint', $endpoint)->delete();
    }

    // ------------------------------------------------------------------
    // Kuldes
    // ------------------------------------------------------------------

    /**
     * Push kuldes minden feliratkozonak. A megszunt (404/410)
     * feliratkozasok torlodnek. A hibak nem kritikusak.
     */
    public function sendToAll(string $title, string $body): void
    {
        if (! $this->isConfigured()) {
            return;
        }

        $payload = json_encode(
            ['title' => $title, 'body' => $body],
            JSON_UNESCAPED_UNICODE
        );

        $subs = DB::table('kfg_push_subscription')->get();
        foreach ($subs as $sub) {
            try {
                $status = $this->sendToSubscription($sub, $payload);
                if (in_array($status, [404, 410])) {
                    $this->unsubscribe($sub->endpoint); // elavult feliratkozas
                } elseif ($status >= 400) {
                    Log::warning("WebPush hiba ({$status}): ".substr($sub->endpoint, 0, 120));
                }
            } catch (\Throwable $e) {
                Log::warning('WebPush kuldesi hiba: '.$e->getMessage());
            }
        }
    }

    /** Egy feliratkozasnak kuldes; visszateres: HTTP statusz. */
    public function sendToSubscription(object $sub, string $payload): int
    {
        [$cipherBody, $cryptoHeaders] = $this->encrypt($sub, $payload);

        $response = Http::withHeaders(array_merge([
            'TTL' => '2419200',
            'Content-Type' => 'application/octet-stream',
            'Content-Encoding' => 'aesgcm',
            'Authorization' => $this->buildAuthorization($sub->endpoint),
        ], $cryptoHeaders))
            ->withBody($cipherBody, 'application/octet-stream')
            ->timeout(20)
            ->post($sub->endpoint);

        return $response->status();
    }

    // ------------------------------------------------------------------
    // VAPID JWT (ES256)
    // ------------------------------------------------------------------

    public function buildAuthorization(string $endpoint): string
    {
        $aud = self::originOf($endpoint);

        $header = self::b64url(json_encode(['typ' => 'JWT', 'alg' => 'ES256']));
        $payload = self::b64url(json_encode([
            'aud' => $aud,
            'exp' => time() + self::JWT_TTL,
            'sub' => $this->subject(),
        ]));

        $data = $header.'.'.$payload;
        if (openssl_sign($data, $sigDer, $this->privateKeyPem(), OPENSSL_ALGO_SHA256) === false) {
            throw new \RuntimeException('VAPID alairas sikertelen');
        }

        return 'vapid t='.$data.'.'.self::b64url(self::derToRawSignature($sigDer)).', k='.$this->publicKey();
    }

    // ------------------------------------------------------------------
    // Payload-titkosítas (RFC 8291, aesgcm)
    // ------------------------------------------------------------------

    /**
     * @return array{0: string, 1: array<string, string>} (torzs, fejlecek)
     */
    public function encrypt(object $sub, string $plaintext): array
    {
        $clientRaw = self::b64urlDecode($sub->p256dh);
        $authSecret = self::b64urlDecode($sub->auth);

        // Ephemeral ECDH kulcspar
        $eph = openssl_pkey_new([
            'curve_name' => 'prime256v1',
            'private_key_type' => OPENSSL_KEYTYPE_EC,
        ]);
        $ephDetails = openssl_pkey_get_details($eph);
        $ephRawPub = "\x04".self::ecCoordToBin($ephDetails['ec']['x']).self::ecCoordToBin($ephDetails['ec']['y']);

        $shared = openssl_pkey_derive(
            self::rawEcPubToPem($clientRaw),
            $eph,
            32
        );
        if ($shared === false) {
            throw new \RuntimeException('ECDH megosztott titok sikertelen');
        }

        // IKM = HKDF(auth_secret, shared, "WebPush: info" || 0x00 || cli || srv, 32)
        $ikm = hash_hkdf(
            'sha256',
            $shared,
            32,
            "WebPush: info\x00".$clientRaw.$ephRawPub,
            $authSecret
        );

        // CEK es nonce a mindenkori salt-bol (minden kuldeshez uj salt)
        $salt = random_bytes(16);
        $cek = hash_hkdf('sha256', $ikm, 16, "Content-Encoding: aesgcm\x00", $salt);
        $nonce = hash_hkdf('sha256', $ikm, 12, "Content-Encoding: nonce\x00", $salt);

        // aesgcm rekord: 2 bajt padding-hossz (0) + plaintext, tag a torzs vegen
        $record = "\x00\x00".$plaintext;
        $tag = '';
        $cipher = openssl_encrypt(
            $record,
            'aes-128-gcm',
            $cek,
            OPENSSL_RAW_DATA,
            $nonce,
            $tag,
            '',
            16
        );
        if ($cipher === false) {
            throw new \RuntimeException('AES-128-GCM titkositas sikertelen');
        }

        return [
            $cipher.$tag,
            [
                'Encryption' => 'salt='.self::b64url($salt),
                'Crypto-Key' => 'dh='.self::b64url($ephRawPub).'; p256ecdsa='.$this->publicKey(),
            ],
        ];
    }

    // ------------------------------------------------------------------
    // Segedek
    // ------------------------------------------------------------------

    private function privateKeyPem(): ?string
    {
        return $this->config->get('VAPID_PRIVATE_KEY');
    }

    /** Az endpoint eredete (séma://hoszt:port) - a VAPID aud mezoje. */
    public static function originOf(string $endpoint): string
    {
        $parts = parse_url($endpoint);

        return ($parts['scheme'] ?? 'https').'://'.($parts['host'] ?? '')
            .(isset($parts['port']) ? ':'.$parts['port'] : '');
    }

    /** OpenSSL EC koordinata -> pontosan 32 bajt (a PHP/openssl verziok
     *  kulonbozoen adjak vissza: hex, nyers, vagy 0x00-paddelt 33 bajt). */
    public static function ecCoordToBin(string $coord): string
    {
        if (strlen($coord) === 64 && ctype_xdigit($coord)) {
            return hex2bin($coord);
        }
        // bal oldali 0x00 maradek-bajt levagasa (33 bajt eseten)
        $coord = ltrim($coord, "\x00");
        if (strlen($coord) > 32) {
            throw new \InvalidArgumentException('Ismeretlen EC koordinata formatum');
        }

        return str_pad($coord, 32, "\x00", STR_PAD_LEFT);
    }

    /** Nyers (65 bajt, 0x04||X||Y) EC publikus kulcs -> PEM (SPKI). */
    public static function rawEcPubToPem(string $rawPub): string
    {
        // SubjectPublicKeyInfo DER P-256-ra rogzitett prefixe
        $prefix = hex2bin(
            '3059301306072a8648ce3d020106082a8648ce3d030107034200'
        );

        return "-----BEGIN PUBLIC KEY-----\n"
            .chunk_split(base64_encode($prefix.$rawPub), 64, "\n")
            ."-----END PUBLIC KEY-----\n";
    }

    /**
     * DER ECDSA alairas (SEQUENCE { r, s }) -> nyers 64 bajt (r || s),
     * mindket komponens balra igazitva 32 bajton.
     */
    public static function derToRawSignature(string $der): string
    {
        $offset = 0;
        if (ord($der[$offset++]) !== 0x30) {
            throw new \InvalidArgumentException('Nem DER SEQUENCE az alairas');
        }
        self::readLen($der, $offset);
        $r = self::readInt($der, $offset);
        $s = self::readInt($der, $offset);

        return str_pad($r, 32, "\x00", STR_PAD_LEFT).str_pad($s, 32, "\x00", STR_PAD_LEFT);
    }

    private static function readLen(string $der, int &$offset): int
    {
        $b = ord($der[$offset++]);
        if ($b < 0x80) {
            return $b;
        }
        $n = $b & 0x7F;
        $len = 0;
        for ($i = 0; $i < $n; $i++) {
            $len = ($len << 8) | ord($der[$offset++]);
        }

        return $len;
    }

    private static function readInt(string $der, int &$offset): string
    {
        if (ord($der[$offset++]) !== 0x02) {
            throw new \InvalidArgumentException('Nem DER INTEGER');
        }
        $len = self::readLen($der, $offset);
        $v = substr($der, $offset, $len);
        $offset += $len;
        // elojeles maradek-bajt levagasa
        while (strlen($v) > 1 && $v[0] === "\x00") {
            $v = substr($v, 1);
        }

        return $v;
    }

    public static function b64url(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }

    public static function b64urlDecode(string $data): string
    {
        $pad = str_repeat('=', (4 - strlen($data) % 4) % 4);

        return base64_decode(strtr($data.$pad, '-_', '+/'), true);
    }
}
