<?php

declare(strict_types=1);

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class WebPushService
{
    private const P256_SPKI_PREFIX_HEX = '3059301306072a8648ce3d020106082a8648ce3d030107034200';
    private const VAPID_CACHE_KEY = 'vapid:keys:v2';

    /**
     * Vercel's serverless PHP binary often lacks a system openssl.cnf file,
     * which causes openssl_pkey_new / openssl_pkey_export to fail unless a valid config path is supplied.
     *
     * @return array{config: string, curve_name: string, private_key_type: int}
     */
    private function openSslEcArgs(): array
    {
        $candidates = [
            getenv('OPENSSL_CONF') ?: '',
            '/etc/ssl/openssl.cnf',
            '/etc/pki/tls/openssl.cnf',
            '/usr/lib/ssl/openssl.cnf',
            '/usr/local/ssl/openssl.cnf',
        ];

        $cnfPath = '';
        foreach ($candidates as $candidate) {
            if ($candidate !== '' && @is_file($candidate) && @is_readable($candidate)) {
                $cnfPath = $candidate;
                break;
            }
        }

        if ($cnfPath === '') {
            $cnfPath = sys_get_temp_dir() . '/esa_openssl.cnf';
            if (! @is_file($cnfPath)) {
                @file_put_contents($cnfPath, "[ req ]\ndistinguished_name = req_distinguished_name\n[ req_distinguished_name ]\n");
            }
        }

        return [
            'config' => $cnfPath,
            'curve_name' => 'prime256v1',
            'private_key_type' => OPENSSL_KEYTYPE_EC,
        ];
    }

    public static function base64UrlEncode(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }

    public static function base64UrlDecode(string $data): string
    {
        $pad = strlen($data) % 4;
        if ($pad > 0) {
            $data .= str_repeat('=', 4 - $pad);
        }

        $decoded = base64_decode(strtr($data, '-_', '+/'), true);

        return $decoded === false ? '' : $decoded;
    }

    /**
     * @return array{public_key: string, private_pem: string}
     */
    public function getOrCreateVapidKeys(): array
    {
        $envPub = (string) env('VAPID_PUBLIC_KEY', '');
        $envPriv = (string) env('VAPID_PRIVATE_PEM', '');
        if ($envPub !== '' && $envPriv !== '') {
            return [
                'public_key' => $envPub,
                'private_pem' => str_replace('\n', "\n", $envPriv),
            ];
        }

        $row = DB::table('cache')->where('key', self::VAPID_CACHE_KEY)->first(['value']);
        if ($row) {
            $decoded = json_decode($row->value, true);
            if (is_array($decoded) && ! empty($decoded['public_key']) && ! empty($decoded['private_pem'])) {
                return [
                    'public_key' => (string) $decoded['public_key'],
                    'private_pem' => (string) $decoded['private_pem'],
                ];
            }
        }

        $sslArgs = $this->openSslEcArgs();
        $ec = openssl_pkey_new($sslArgs);
        if (! $ec) {
            throw new \RuntimeException('Failed to generate P-256 VAPID keypair: ' . (openssl_error_string() ?: 'unknown'));
        }

        $privatePem = '';
        if (! openssl_pkey_export($ec, $privatePem, null, $sslArgs) || empty($privatePem)) {
            throw new \RuntimeException('Failed to export P-256 VAPID private key: ' . (openssl_error_string() ?: 'unknown'));
        }
        $details = openssl_pkey_get_details($ec);
        $x = str_pad($details['ec']['x'] ?? '', 32, "\x00", STR_PAD_LEFT);
        $y = str_pad($details['ec']['y'] ?? '', 32, "\x00", STR_PAD_LEFT);
        $publicKey = self::base64UrlEncode("\x04" . $x . $y);

        $payload = json_encode([
            'public_key' => $publicKey,
            'private_pem' => $privatePem,
        ], JSON_UNESCAPED_SLASHES);

        DB::table('cache')->insertOrIgnore([
            'key' => self::VAPID_CACHE_KEY,
            'value' => $payload,
            'expiration' => 2147483647,
        ]);

        // Re-read in case a concurrent worker inserted first
        $recheck = DB::table('cache')->where('key', self::VAPID_CACHE_KEY)->first(['value']);
        if ($recheck) {
            $decoded = json_decode($recheck->value, true);
            if (is_array($decoded) && ! empty($decoded['public_key']) && ! empty($decoded['private_pem'])) {
                return [
                    'public_key' => (string) $decoded['public_key'],
                    'private_pem' => (string) $decoded['private_pem'],
                ];
            }
        }

        return [
            'public_key' => $publicKey,
            'private_pem' => $privatePem,
        ];
    }

    public function subscribe(string $orderCode, array $subscription): void
    {
        $cleanCode = strtoupper(trim($orderCode));
        $endpoint = (string) ($subscription['endpoint'] ?? '');
        $p256dh = (string) ($subscription['keys']['p256dh'] ?? '');
        $auth = (string) ($subscription['keys']['auth'] ?? '');

        if ($cleanCode === '' || $endpoint === '' || $p256dh === '' || $auth === '') {
            throw new \InvalidArgumentException('Invalid push subscription data.');
        }

        $key = 'push:sub:' . $cleanCode . ':' . substr(sha1($endpoint), 0, 16);
        $value = json_encode([
            'order_code' => $cleanCode,
            'endpoint' => $endpoint,
            'p256dh' => $p256dh,
            'auth' => $auth,
            'updated_at' => time(),
        ], JSON_UNESCAPED_SLASHES);

        DB::table('cache')->upsert(
            [['key' => $key, 'value' => $value, 'expiration' => time() + 86400 * 3]],
            ['key'],
            ['value', 'expiration']
        );
    }

    public function sendOrderReadyNotification(string $orderCode, string $outletName): void
    {
        $cleanCode = strtoupper(trim($orderCode));
        if ($cleanCode === '') {
            return;
        }

        $prefix = 'push:sub:' . $cleanCode . ':';
        $rows = DB::table('cache')
            ->where('key', 'like', $prefix . '%')
            ->where('expiration', '>', time())
            ->get(['key', 'value']);

        if ($rows->isEmpty()) {
            return;
        }

        $keys = $this->getOrCreateVapidKeys();
        $payloadJson = json_encode([
            'title' => "🔔 Pesanan Siap Diambil! ({$cleanCode})",
            'body' => "Pesanan Anda di {$outletName} sudah matang! Silakan ambil di kasir/stan kantin.",
            'url' => "/order/track/{$cleanCode}",
            'order_code' => $cleanCode,
            'outlet_name' => $outletName,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        foreach ($rows as $row) {
            $sub = json_decode($row->value, true);
            if (! is_array($sub) || empty($sub['endpoint']) || empty($sub['p256dh']) || empty($sub['auth'])) {
                continue;
            }

            try {
                $status = $this->pushToEndpoint(
                    (string) $sub['endpoint'],
                    (string) $sub['p256dh'],
                    (string) $sub['auth'],
                    $payloadJson,
                    $keys
                );

                if (in_array($status, [404, 410], true)) {
                    DB::table('cache')->where('key', $row->key)->delete();
                }
            } catch (\Throwable $e) {
                Log::warning('WebPush send failed for ' . $cleanCode . ': ' . $e->getMessage());
            }
        }
    }

    /**
     * Encrypt payload using RFC 8291 (aes128gcm) and send with RFC 8292 VAPID JWT.
     */
    public function pushToEndpoint(
        string $endpoint,
        string $uaPublicB64Url,
        string $authSecretB64Url,
        string $payload,
        array $vapidKeys
    ): int {
        $encryptedBody = $this->encryptPayload($payload, $uaPublicB64Url, $authSecretB64Url);
        $jwt = $this->createVapidJwt($endpoint, $vapidKeys['private_pem']);

        $response = Http::timeout(5)
            ->withHeaders([
                'Authorization' => 'vapid t=' . $jwt . ', k=' . $vapidKeys['public_key'],
                'Content-Encoding' => 'aes128gcm',
                'Content-Type' => 'application/octet-stream',
                'TTL' => '86400',
                'Urgency' => 'high',
            ])
            ->withBody($encryptedBody, 'application/octet-stream')
            ->post($endpoint);

        return $response->status();
    }

    public function encryptPayload(string $plaintext, string $uaPublicB64Url, string $authSecretB64Url): string
    {
        $uaPublic = self::base64UrlDecode($uaPublicB64Url);
        $authSecret = self::base64UrlDecode($authSecretB64Url);

        if (strlen($uaPublic) !== 65 || ord($uaPublic[0]) !== 0x04) {
            throw new \InvalidArgumentException('Invalid client p256dh public key.');
        }
        if (strlen($authSecret) !== 16) {
            throw new \InvalidArgumentException('Invalid client auth secret.');
        }

        // Convert raw uncompressed P-256 public key into PEM for openssl_pkey_derive
        $spkiDer = hex2bin(self::P256_SPKI_PREFIX_HEX) . $uaPublic;
        $uaPem = "-----BEGIN PUBLIC KEY-----\n"
            . chunk_split(base64_encode($spkiDer), 64, "\n")
            . "-----END PUBLIC KEY-----\n";
        $uaKeyRes = openssl_pkey_get_public($uaPem);
        if (! $uaKeyRes) {
            throw new \RuntimeException('Unable to parse client P-256 public key.');
        }

        // Ephemeral server keypair
        $asKeyRes = openssl_pkey_new($this->openSslEcArgs());
        if (! $asKeyRes) {
            throw new \RuntimeException('Failed to create ephemeral EC keypair: ' . (openssl_error_string() ?: 'unknown'));
        }

        $asDetails = openssl_pkey_get_details($asKeyRes);
        $asX = str_pad($asDetails['ec']['x'] ?? '', 32, "\x00", STR_PAD_LEFT);
        $asY = str_pad($asDetails['ec']['y'] ?? '', 32, "\x00", STR_PAD_LEFT);
        $asPublic = "\x04" . $asX . $asY;

        $sharedSecret = openssl_pkey_derive($uaKeyRes, $asKeyRes, 32);
        if (! is_string($sharedSecret) || strlen($sharedSecret) !== 32) {
            throw new \RuntimeException('ECDH key derivation failed.');
        }

        $salt = random_bytes(16);

        // RFC 8291 key derivation
        $prkKey = hash_hmac('sha256', $sharedSecret, $authSecret, true);
        $keyInfo = "WebPush: info\x00" . $uaPublic . $asPublic;
        $ikm = substr(hash_hmac('sha256', $keyInfo . "\x01", $prkKey, true), 0, 32);

        $prk = hash_hmac('sha256', $ikm, $salt, true);
        $cek = substr(hash_hmac('sha256', "Content-Encoding: aes128gcm\x00\x01", $prk, true), 0, 16);
        $nonce = substr(hash_hmac('sha256', "Content-Encoding: nonce\x00\x01", $prk, true), 0, 12);

        $tag = '';
        $ciphertext = openssl_encrypt(
            $plaintext . "\x02",
            'aes-128-gcm',
            $cek,
            OPENSSL_RAW_DATA,
            $nonce,
            $tag,
            '',
            16
        );

        if ($ciphertext === false) {
            throw new \RuntimeException('AES-128-GCM encryption failed.');
        }

        $header = $salt . pack('N', 4096) . chr(strlen($asPublic)) . $asPublic;

        return $header . $ciphertext . $tag;
    }

    public function createVapidJwt(string $endpoint, string $privatePem): string
    {
        $parts = parse_url($endpoint);
        $scheme = $parts['scheme'] ?? 'https';
        $host = $parts['host'] ?? '';
        $port = isset($parts['port']) ? ':' . $parts['port'] : '';
        $audience = $scheme . '://' . $host . $port;

        $header = self::base64UrlEncode((string) json_encode([
            'typ' => 'JWT',
            'alg' => 'ES256',
        ]));

        $claims = self::base64UrlEncode((string) json_encode([
            'aud' => $audience,
            'exp' => time() + 43200,
            'sub' => 'mailto:admin@esacorner.web.id',
        ], JSON_UNESCAPED_SLASHES));

        $signingInput = $header . '.' . $claims;
        $signatureDer = '';

        $privRes = openssl_pkey_get_private($privatePem);
        if (! $privRes || ! openssl_sign($signingInput, $signatureDer, $privRes, OPENSSL_ALGO_SHA256)) {
            throw new \RuntimeException('Failed to sign VAPID JWT.');
        }

        $rawSig = $this->derSignatureToRaw($signatureDer);

        return $signingInput . '.' . self::base64UrlEncode($rawSig);
    }

    private function derSignatureToRaw(string $der): string
    {
        $pos = 0;
        if (ord($der[$pos++]) !== 0x30) {
            throw new \RuntimeException('Invalid ASN.1 DER sequence.');
        }

        $seqLen = ord($der[$pos++]);
        if ($seqLen & 0x80) {
            $pos += ($seqLen & 0x7F);
        }

        if (ord($der[$pos++]) !== 0x02) {
            throw new \RuntimeException('Invalid ASN.1 integer for r.');
        }
        $rLen = ord($der[$pos++]);
        $r = substr($der, $pos, $rLen);
        $pos += $rLen;

        if (ord($der[$pos++]) !== 0x02) {
            throw new \RuntimeException('Invalid ASN.1 integer for s.');
        }
        $sLen = ord($der[$pos++]);
        $s = substr($der, $pos, $sLen);

        $r = str_pad(ltrim($r, "\x00"), 32, "\x00", STR_PAD_LEFT);
        $s = str_pad(ltrim($s, "\x00"), 32, "\x00", STR_PAD_LEFT);

        return substr($r, -32) . substr($s, -32);
    }
}
