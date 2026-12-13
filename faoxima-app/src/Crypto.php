<?php
declare(strict_types=1);

namespace Faoxima;

/** AES-256-GCM for the cached panel token. */
final class Crypto
{
    private string $key;

    public function __construct(string $secret)
    {
        if (strlen($secret) < 32 || str_starts_with($secret, 'CHANGE_ME')) {
            throw new \RuntimeException('app_secret is not configured');
        }
        $this->key = hash('sha256', $secret, true);
    }

    public function encrypt(string $plain): string
    {
        $iv = random_bytes(12);
        $tag = '';
        $cipher = openssl_encrypt($plain, 'aes-256-gcm', $this->key, OPENSSL_RAW_DATA, $iv, $tag);
        if ($cipher === false) {
            throw new \RuntimeException('encryption failed');
        }
        return base64_encode($iv . $tag . $cipher);
    }

    public function decrypt(string $encoded): ?string
    {
        $raw = base64_decode($encoded, true);
        if ($raw === false || strlen($raw) < 29) {
            return null;
        }
        $plain = openssl_decrypt(substr($raw, 28), 'aes-256-gcm', $this->key, OPENSSL_RAW_DATA, substr($raw, 0, 12), substr($raw, 12, 16));
        return $plain === false ? null : $plain;
    }
}
