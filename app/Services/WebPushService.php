<?php

namespace App\Services;

use App\Models\User\PushSubscription;
use App\Models\User\User;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;

class WebPushService
{
    /**
     * Header ASN.1 SubjectPublicKeyInfo (26 byte) untuk kunci publik EC P-256 tidak terkompresi (65 byte).
     */
    private const P256_SPKI_PREFIX_HEX = '3059301306072a8648ce3d020106082a8648ce3d030107034200';

    /**
     * Header & mid ASN.1 SEC1 EC PRIVATE KEY untuk kurva prime256v1 (d 32 byte + point 65 byte).
     */
    private const P256_SEC1_PREFIX_HEX = '30770201010420';
    private const P256_SEC1_MID_HEX = 'a00a06082a8648ce3d030107a144034200';

    /**
     * Mengambil pasangan kunci VAPID aktif (prioritas .env, fallback otomatis ke file storage privat).
     */
    public function getVapidKeys(): array
    {
        $publicKey = trim((string) config('webpush.vapid.public_key', ''));
        $privateKey = trim((string) config('webpush.vapid.private_key', ''));
        $subject = (string) config('webpush.vapid.subject', 'mailto:no-reply@example.com');

        if ($this->isValidVapidKeyPair($publicKey, $privateKey)) {
            return [
                'publicKey' => $publicKey,
                'privateKey' => $privateKey,
                'subject' => $subject,
            ];
        }

        $storagePath = (string) config('webpush.vapid.storage_path', storage_path('app/private/vapid-keys.json'));
        if (is_file($storagePath)) {
            $decoded = json_decode((string) @file_get_contents($storagePath), true);
            $storedPub = trim((string) ($decoded['public_key'] ?? ''));
            $storedPriv = trim((string) ($decoded['private_key'] ?? ''));
            if ($this->isValidVapidKeyPair($storedPub, $storedPriv)) {
                return [
                    'publicKey' => $storedPub,
                    'privateKey' => $storedPriv,
                    'subject' => $subject,
                ];
            }
        }

        $generated = $this->generateVapidKeys();
        $dir = dirname($storagePath);
        if (!is_dir($dir)) {
            @mkdir($dir, 0755, true);
        }
        @file_put_contents($storagePath, json_encode([
            'public_key' => $generated['publicKey'],
            'private_key' => $generated['privateKey'],
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        @chmod($storagePath, 0600);

        return [
            'publicKey' => $generated['publicKey'],
            'privateKey' => $generated['privateKey'],
            'subject' => $subject,
        ];
    }

    /**
     * Menghasilkan pasangan kunci EC P-256 baru untuk VAPID Web Push.
     */
    public function generateVapidKeys(): array
    {
        $key = openssl_pkey_new($this->ecKeyOptions());
        if ($key === false) {
            throw new \RuntimeException('Gagal membuat pasangan kunci EC P-256 untuk Web Push.');
        }

        $details = openssl_pkey_get_details($key);
        if (!is_array($details) || empty($details['ec']['x']) || empty($details['ec']['y']) || empty($details['ec']['d'])) {
            throw new \RuntimeException('Detail kunci EC P-256 OpenSSL tidak lengkap.');
        }

        $x = str_pad($details['ec']['x'], 32, "\0", STR_PAD_LEFT);
        $y = str_pad($details['ec']['y'], 32, "\0", STR_PAD_LEFT);
        $d = str_pad($details['ec']['d'], 32, "\0", STR_PAD_LEFT);

        return [
            'publicKey' => $this->base64UrlEncode("\x04" . $x . $y),
            'privateKey' => $this->base64UrlEncode($d),
        ];
    }

    /**
     * Mengirim Web Push Notification terenkripsi ke seluruh perangkat PWA milik user.
     */
    public function sendToUser(User $user, string $title, string $body, array $meta = []): int
    {
        if (!Schema::hasTable('push_subscriptions')) {
            return 0;
        }

        $subscriptions = $user->pushSubscriptions()->get();
        if ($subscriptions->isEmpty()) {
            return 0;
        }

        $targetUrl = self::resolveTargetUrl($meta);
        $payload = [
            'title' => $title,
            'body' => $body,
            'icon' => '/icons/icon-192x192.png',
            'badge' => '/icons/icon-192x192.png',
            'url' => $targetUrl,
            'tag' => $meta['tag'] ?? ('umbulan-' . ($meta['module'] ?? 'portal') . '-' . ($meta['notification_id'] ?? $meta['pengajuan_id'] ?? uniqid())),
            'data' => array_merge($meta, ['url' => $targetUrl]),
        ];

        $sentCount = 0;
        foreach ($subscriptions as $subscription) {
            if ($this->sendToSubscription($subscription, $payload)) {
                $sentCount++;
            }
        }

        return $sentCount;
    }

    /**
     * Mengirim satu payload Web Push RFC 8291 (aes128gcm) dengan autentikasi VAPID ES256.
     */
    public function sendToSubscription(PushSubscription $subscription, array $payload): bool
    {
        if (!$this->isAllowedEndpoint($subscription->endpoint)) {
            Log::warning('[WebPush] Endpoint subscription ditolak oleh validasi keamanan.', [
                'subscription_id' => $subscription->id,
            ]);
            return false;
        }

        try {
            $vapid = $this->getVapidKeys();
            $jsonPayload = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            if ($jsonPayload === false) {
                return false;
            }

            $encryptedBody = $this->encryptAes128Gcm(
                $jsonPayload,
                $subscription->public_key,
                $subscription->auth_token
            );

            $jwt = $this->createVapidJwt(
                $subscription->endpoint,
                $vapid['subject'],
                $vapid['publicKey'],
                $vapid['privateKey']
            );

            $response = Http::timeout((int) config('webpush.timeout', 8))
                ->withHeaders([
                    'Authorization' => "vapid t={$jwt}, k={$vapid['publicKey']}",
                    'Content-Encoding' => 'aes128gcm',
                    'TTL' => (string) config('webpush.ttl', 86400),
                    'Urgency' => 'high',
                ])
                ->withBody($encryptedBody, 'application/octet-stream')
                ->post($subscription->endpoint);

            if ($response->successful()) {
                $subscription->forceFill(['last_used_at' => now()])->saveQuietly();
                return true;
            }

            if (in_array($response->status(), [404, 410], true)) {
                $subscription->delete();
                return false;
            }

            Log::warning("[WebPush] Push gateway mengembalikan status {$response->status()}", [
                'subscription_id' => $subscription->id,
                'user_id' => $subscription->user_id,
            ]);
            return false;
        } catch (\Throwable $e) {
            Log::warning('[WebPush] Gagal mengirim Web Push: ' . $e->getMessage(), [
                'subscription_id' => $subscription->id,
                'user_id' => $subscription->user_id,
            ]);
            return false;
        }
    }

    /**
     * Mengenkripsi payload sesuai RFC 8291 (aes128gcm) untuk browser/PWA modern.
     */
    public function encryptAes128Gcm(string $plaintext, string $userPublicKeyB64, string $userAuthB64): string
    {
        $uaPublic = $this->base64UrlDecode($userPublicKeyB64);
        $authSecret = $this->base64UrlDecode($userAuthB64);

        if (strlen($uaPublic) !== 65 || ord($uaPublic[0]) !== 0x04) {
            throw new \InvalidArgumentException('Kunci publik subscriber P-256 tidak valid.');
        }
        if (strlen($authSecret) !== 16) {
            throw new \InvalidArgumentException('Token auth subscriber harus 16 byte.');
        }

        $uaPem = "-----BEGIN PUBLIC KEY-----\n"
            . chunk_split(base64_encode(hex2bin(self::P256_SPKI_PREFIX_HEX) . $uaPublic), 64, "\n")
            . "-----END PUBLIC KEY-----\n";

        $uaKeyResource = openssl_pkey_get_public($uaPem);
        if ($uaKeyResource === false) {
            throw new \RuntimeException('Gagal memuat kunci publik P-256 subscriber.');
        }

        $localKey = openssl_pkey_new($this->ecKeyOptions());
        if ($localKey === false) {
            throw new \RuntimeException('Gagal membuat kunci epemeral ECDH P-256.');
        }

        $localDetails = openssl_pkey_get_details($localKey);
        if (!is_array($localDetails) || empty($localDetails['ec']['x']) || empty($localDetails['ec']['y'])) {
            throw new \RuntimeException('Gagal membaca koordinat kunci epemeral P-256.');
        }

        $asPublic = "\x04"
            . str_pad($localDetails['ec']['x'], 32, "\0", STR_PAD_LEFT)
            . str_pad($localDetails['ec']['y'], 32, "\0", STR_PAD_LEFT);

        $sharedSecret = openssl_pkey_derive($uaKeyResource, $localKey);
        if ($sharedSecret === false || strlen($sharedSecret) !== 32) {
            throw new \RuntimeException('Gagal melakukan derivasi ECDH P-256.');
        }

        $salt = random_bytes(16);

        // RFC 8291 Section 3.3 Key Derivation
        $prkKey = hash_hmac('sha256', $sharedSecret, $authSecret, true);
        $keyInfo = "WebPush: info\x00" . $uaPublic . $asPublic;
        $ikm = substr(hash_hmac('sha256', $keyInfo . "\x01", $prkKey, true), 0, 32);

        $prk = hash_hmac('sha256', $ikm, $salt, true);
        $cek = substr(hash_hmac('sha256', "Content-Encoding: aes128gcm\x00\x01", $prk, true), 0, 16);
        $nonce = substr(hash_hmac('sha256', "Content-Encoding: nonce\x00\x01", $prk, true), 0, 12);

        $padded = $plaintext . "\x02";
        $tag = '';
        $ciphertext = openssl_encrypt($padded, 'aes-128-gcm', $cek, OPENSSL_RAW_DATA, $nonce, $tag, '', 16);
        if ($ciphertext === false || strlen($tag) !== 16) {
            throw new \RuntimeException('Gagal mengenkripsi payload Web Push dengan AES-128-GCM.');
        }

        // Header RFC 8188 aes128gcm: salt(16) || rs(4, network order) || idlen(1=65) || keyid(65)
        $header = $salt . pack('N', 4096) . chr(65) . $asPublic;

        return $header . $ciphertext . $tag;
    }

    /**
     * Membuat token JWT VAPID (ES256) sesuai RFC 8292.
     */
    public function createVapidJwt(string $endpoint, string $subject, string $publicKeyB64, string $privateKeyB64, ?int $expiration = null): string
    {
        $parts = parse_url($endpoint);
        $audience = ($parts['scheme'] ?? 'https') . '://' . ($parts['host'] ?? '');
        if (!empty($parts['port'])) {
            $audience .= ':' . $parts['port'];
        }

        $header = $this->base64UrlEncode((string) json_encode(['typ' => 'JWT', 'alg' => 'ES256']));
        $claims = $this->base64UrlEncode((string) json_encode([
            'aud' => $audience,
            'exp' => $expiration ?? (time() + 43200),
            'sub' => $subject,
        ], JSON_UNESCAPED_SLASHES));

        $signingInput = $header . '.' . $claims;

        $rawPriv = $this->base64UrlDecode($privateKeyB64);
        $rawPub = $this->base64UrlDecode($publicKeyB64);
        if (strlen($rawPriv) !== 32 || strlen($rawPub) !== 65) {
            throw new \InvalidArgumentException('Kunci VAPID tidak valid untuk penandatanganan ES256.');
        }

        $sec1Der = hex2bin(self::P256_SEC1_PREFIX_HEX) . $rawPriv . hex2bin(self::P256_SEC1_MID_HEX) . $rawPub;
        $privPem = "-----BEGIN EC PRIVATE KEY-----\n"
            . chunk_split(base64_encode($sec1Der), 64, "\n")
            . "-----END EC PRIVATE KEY-----\n";

        $privKey = openssl_pkey_get_private($privPem);
        if ($privKey === false) {
            throw new \RuntimeException('Gagal memuat private key EC VAPID.');
        }

        $derSignature = '';
        if (!openssl_sign($signingInput, $derSignature, $privKey, OPENSSL_ALGO_SHA256)) {
            throw new \RuntimeException('Gagal menandatangani token VAPID ES256.');
        }

        $rawSignature = $this->derSignatureToRaw64($derSignature);

        return $signingInput . '.' . $this->base64UrlEncode($rawSignature);
    }

    /**
     * Memvalidasi URL endpoint push agar aman dari skema non-HTTPS dan SSRF ke jaringan privat/lokal.
     */
    public function isAllowedEndpoint(?string $endpoint): bool
    {
        if (empty($endpoint) || strlen($endpoint) > 2048) {
            return false;
        }
        if (!filter_var($endpoint, FILTER_VALIDATE_URL)) {
            return false;
        }

        $parts = parse_url($endpoint);
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower((string) ($parts['host'] ?? ''));

        if ($scheme !== 'https' || $host === '') {
            return false;
        }

        if ($host === 'localhost' || str_ends_with($host, '.local') || str_ends_with($host, '.internal')) {
            return false;
        }

        if (filter_var($host, FILTER_VALIDATE_IP)) {
            return filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false;
        }

        return true;
    }

    /**
     * Menentukan URL tujuan di portal saat notifikasi dibuka pengguna.
     */
    public static function resolveTargetUrl(array $meta): string
    {
        if (!empty($meta['url']) && is_string($meta['url']) && str_starts_with($meta['url'], '/')) {
            return $meta['url'];
        }

        $module = strtolower((string) ($meta['module'] ?? ''));
        $status = strtolower((string) ($meta['status'] ?? ''));

        if (in_array($module, ['cuti', 'car', 'mpr'], true)) {
            if (in_array($status, ['approved', 'rejected'], true)) {
                $routeName = "{$module}.riwayat";
                return Route::has($routeName) ? route($routeName, [], false) : "/{$module}/riwayat";
            }

            $approvalRoute = "admin.persetujuan.{$module}";
            return Route::has($approvalRoute) ? route($approvalRoute, [], false) : "/admin/persetujuan/{$module}";
        }

        return Route::has('dashboard') ? route('dashboard', [], false) : '/dashboard';
    }

    private function isValidVapidKeyPair(string $publicKey, string $privateKey): bool
    {
        if ($publicKey === '' || $privateKey === '') {
            return false;
        }

        $pub = $this->base64UrlDecode($publicKey);
        $priv = $this->base64UrlDecode($privateKey);

        return strlen($pub) === 65 && ord($pub[0]) === 0x04 && strlen($priv) === 32;
    }

    private function derSignatureToRaw64(string $der): string
    {
        $offset = 0;
        if (ord($der[$offset++]) !== 0x30) {
            throw new \RuntimeException('Format DER signature ECDSA tidak valid.');
        }

        $seqLen = ord($der[$offset++]);
        if (($seqLen & 0x80) !== 0) {
            $offset += ($seqLen & 0x7f);
        }

        if (ord($der[$offset++]) !== 0x02) {
            throw new \RuntimeException('Komponen R signature ECDSA tidak valid.');
        }
        $rLen = ord($der[$offset++]);
        $r = substr($der, $offset, $rLen);
        $offset += $rLen;

        if (ord($der[$offset++]) !== 0x02) {
            throw new \RuntimeException('Komponen S signature ECDSA tidak valid.');
        }
        $sLen = ord($der[$offset++]);
        $s = substr($der, $offset, $sLen);

        $r = ltrim($r, "\x00");
        $s = ltrim($s, "\x00");

        return str_pad($r, 32, "\x00", STR_PAD_LEFT) . str_pad($s, 32, "\x00", STR_PAD_LEFT);
    }

    private function ecKeyOptions(): array
    {
        $opts = [
            'curve_name' => 'prime256v1',
            'private_key_type' => OPENSSL_KEYTYPE_EC,
        ];

        $cnf = $this->resolveOpenSslConfigPath();
        if ($cnf !== null) {
            $opts['config'] = $cnf;
        }

        return $opts;
    }

    private function resolveOpenSslConfigPath(): ?string
    {
        $candidates = array_filter([
            getenv('OPENSSL_CONF') ?: null,
            dirname(PHP_BINARY) . DIRECTORY_SEPARATOR . 'extras' . DIRECTORY_SEPARATOR . 'ssl' . DIRECTORY_SEPARATOR . 'openssl.cnf',
            dirname(PHP_BINARY) . DIRECTORY_SEPARATOR . 'openssl.cnf',
            '/etc/ssl/openssl.cnf',
            '/usr/lib/ssl/openssl.cnf',
        ]);

        foreach ($candidates as $path) {
            if (is_file($path)) {
                return $path;
            }
        }

        if (DIRECTORY_SEPARATOR === '\\') {
            $fallbackCnf = storage_path('app/private/openssl.cnf');
            if (!is_file($fallbackCnf)) {
                $dir = dirname($fallbackCnf);
                if (!is_dir($dir)) {
                    @mkdir($dir, 0755, true);
                }
                @file_put_contents($fallbackCnf, "[req]\ndistinguished_name = req_distinguished_name\n[req_distinguished_name]\n");
            }
            if (is_file($fallbackCnf)) {
                return $fallbackCnf;
            }
        }

        return null;
    }

    public function base64UrlEncode(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }

    public function base64UrlDecode(string $data): string
    {
        $remainder = strlen($data) % 4;
        if ($remainder > 0) {
            $data .= str_repeat('=', 4 - $remainder);
        }

        $decoded = base64_decode(strtr($data, '-_', '+/'), true);

        return $decoded === false ? '' : $decoded;
    }
}
