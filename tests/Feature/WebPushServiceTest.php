<?php

namespace Tests\Feature;

use App\Services\Kfg\ConfigService;
use App\Services\Kfg\WebPushService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Web Push (VAPID, RFC 8291) tesztek - kulcsgeneralas, JWT, titkositas.
 * A komponensek kezi implementaciok (kulfoldi fuggoseg nelkul), ezert
 * a helyesseget itt ellenorizzuk kriptografiai szinten.
 */
class WebPushServiceTest extends TestCase
{
    use RefreshDatabase;

    public function test_vapid_key_generation(): void
    {
        $keys = WebPushService::generateKeys();

        $this->assertArrayHasKey('public', $keys);
        $this->assertArrayHasKey('private_pem', $keys);
        $this->assertMatchesRegularExpression(
            '/^-----BEGIN (EC )?PRIVATE KEY-----/',
            $keys['private_pem']
        );

        // A publikus kulcs 65 bajt nyers pont, base64url-kodolva (88 karakter)
        $raw = WebPushService::b64urlDecode($keys['public']);
        $this->assertSame(65, strlen($raw));
        $this->assertSame("\x04", $raw[0]);

        // A privat kulcs tenyleg hasznalhato alairasra (a par valid)
        $this->assertTrue(openssl_sign('adat', $sig, $keys['private_pem'], OPENSSL_ALGO_SHA256));
        $pubPem = WebPushService::rawEcPubToPem($raw);
        $this->assertSame(1, openssl_verify('adat', $sig, $pubPem, OPENSSL_ALGO_SHA256));
    }

    public function test_raw_ec_pub_to_pem_roundtrip(): void
    {
        $keys = WebPushService::generateKeys();
        $raw = WebPushService::b64urlDecode($keys['public']);
        $pem = WebPushService::rawEcPubToPem($raw);

        $details = openssl_pkey_get_details(openssl_pkey_get_public($pem));
        $this->assertNotFalse($details);
        $this->assertSame('EC', $details['type'] === OPENSSL_KEYTYPE_EC ? 'EC' : 'nem-EC');
        // ugyanaz a pont jon vissza
        $again = "\x04".WebPushService::ecCoordToBin($details['ec']['x']).WebPushService::ecCoordToBin($details['ec']['y']);
        $this->assertSame($raw, $again);
    }

    public function test_der_signature_to_raw(): void
    {
        $keys = WebPushService::generateKeys();
        openssl_sign('hello', $sigDer, $keys['private_pem'], OPENSSL_ALGO_SHA256);

        $raw = WebPushService::derToRawSignature($sigDer);
        $this->assertSame(64, strlen($raw));

        // az r||s formatumbol visszaallitott DER is verifikalhato
        $r = substr($raw, 0, 32);
        $s = substr($raw, 32, 32);
        $toDer = function (string $v) {
            $v = ltrim($v, "\x00");
            if (ord($v[0]) >= 0x80) {
                $v = "\x00".$v;
            }

            return "\x02".chr(strlen($v)).$v;
        };
        $der = "\x30".chr(strlen($toDer($r).$toDer($s))).$toDer($r).$toDer($s);
        $this->assertSame(1, openssl_verify('hello', $der, WebPushService::rawEcPubToPem(WebPushService::b64urlDecode($keys['public'])), OPENSSL_ALGO_SHA256));
    }

    public function test_vapid_authorization_jwt_structure(): void
    {
        $keys = WebPushService::generateKeys();
        $config = app(ConfigService::class);
        $config->set('VAPID_PUBLIC_KEY', $keys['public']);
        $config->set('VAPID_PRIVATE_KEY', $keys['private_pem'], true);
        $config->set('VAPID_SUBJECT', 'mailto:test@example.com');

        $service = new WebPushService($config);
        $this->assertTrue($service->isConfigured());

        $auth = $service->buildAuthorization('https://push.example.com/send/xyz');
        $this->assertStringStartsWith('vapid t=', $auth);
        $this->assertStringContainsString(', k='.$keys['public'], $auth);

        $jwt = substr($auth, strlen('vapid t='), strpos($auth, ', k=') - strlen('vapid t='));
        [$h64, $p64, $sig64] = explode('.', $jwt);
        $header = json_decode(WebPushService::b64urlDecode($h64), true);
        $payload = json_decode(WebPushService::b64urlDecode($p64), true);
        $this->assertSame('ES256', $header['alg']);
        $this->assertSame('https://push.example.com', $payload['aud']);
        $this->assertSame('mailto:test@example.com', $payload['sub']);
        $this->assertGreaterThan(time(), $payload['exp']);

        // az alairas az ES256 nyers formatuma, a publikus kulccsal verifikalhato
        $sigRaw = WebPushService::b64urlDecode($sig64);
        $this->assertSame(64, strlen($sigRaw));
        $toDer = function (string $v) {
            $v = ltrim($v, "\x00");
            if (ord($v[0]) >= 0x80) {
                $v = "\x00".$v;
            }

            return "\x02".chr(strlen($v)).$v;
        };
        $der = "\x30".chr(strlen($toDer(substr($sigRaw, 0, 32)).$toDer(substr($sigRaw, 32))))
            .$toDer(substr($sigRaw, 0, 32)).$toDer(substr($sigRaw, 32));
        $this->assertSame(1, openssl_verify(
            $h64.'.'.$p64,
            $der,
            WebPushService::rawEcPubToPem(WebPushService::b64urlDecode($keys['public'])),
            OPENSSL_ALGO_SHA256
        ));
    }

    public function test_payload_encryption_produces_decryptable_body(): void
    {
        // A feliratkozas kulcsai: mi generalunk egy "bongeszo" kulcspart
        $client = openssl_pkey_new([
            'curve_name' => 'prime256v1',
            'private_key_type' => OPENSSL_KEYTYPE_EC,
        ]);
        $clientDetails = openssl_pkey_get_details($client);
        $clientRawPub = "\x04".WebPushService::ecCoordToBin($clientDetails['ec']['x']).WebPushService::ecCoordToBin($clientDetails['ec']['y']);
        $authSecret = random_bytes(16);

        $sub = (object) [
            'endpoint' => 'https://push.example.com/x',
            'p256dh' => WebPushService::b64url($clientRawPub),
            'auth' => WebPushService::b64url($authSecret),
        ];

        $service = new WebPushService(app(ConfigService::class));
        [$body, $headers] = $service->encrypt($sub, 'teszt uzenet');

        $this->assertArrayHasKey('Encryption', $headers);
        $this->assertArrayHasKey('Crypto-Key', $headers);
        $this->assertStringStartsWith('salt=', $headers['Encryption']);
        $this->assertStringContainsString('dh=', $headers['Crypto-Key']);

        // Visszafejtes (RFC 8291 szerepeinek forditasaval): a Crypto-Key dh
        // az ephemeral SZERVER publikus kulcsa; a megosztott titkot a
        // bongeszo a SAJAT privat kulcsaval szamolja.
        preg_match('/dh=([^;]+)/', $headers['Crypto-Key'], $m);
        $ephRawPub = WebPushService::b64urlDecode($m[1]);
        $salt = WebPushService::b64urlDecode(substr($headers['Encryption'], 5));

        $shared = openssl_pkey_derive(
            WebPushService::rawEcPubToPem($ephRawPub),
            $client,
            32
        );
        $ikm = hash_hkdf('sha256', $shared, 32, "WebPush: info\x00".$clientRawPub.$ephRawPub, $authSecret);
        $cek = hash_hkdf('sha256', $ikm, 16, "Content-Encoding: aesgcm\x00", $salt);
        $nonce = hash_hkdf('sha256', $ikm, 12, "Content-Encoding: nonce\x00", $salt);

        $tag = substr($body, -16);
        $cipher = substr($body, 0, -16);
        $plain = openssl_decrypt($cipher, 'aes-128-gcm', $cek, OPENSSL_RAW_DATA, $nonce, $tag);
        $this->assertNotFalse($plain);
        // aesgcm rekord: 2 bajt padding-hossz (0) + plaintext
        $this->assertSame("\x00\x00".'teszt uzenet', $plain);
    }

    public function test_origin_of(): void
    {
        $this->assertSame('https://push.example.com', WebPushService::originOf('https://push.example.com/send/abc'));
        $this->assertSame('https://example.com:8443', WebPushService::originOf('https://example.com:8443/x'));
    }
}
