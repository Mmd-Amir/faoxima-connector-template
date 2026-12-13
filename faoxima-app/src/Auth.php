<?php
declare(strict_types=1);

namespace Faoxima;

/**
 * Connector keys: "fxk_<12 hex prefix>_<40 random chars>". The prefix is a
 * public lookup id; only SHA-256(key) is stored and compared with hash_equals.
 */
final class Auth
{
    public const PREFIX = 'fxk_';

    public function __construct(private Db $db, private RateLimiter $limiter, private int $failuresPerMinute = 30)
    {
    }

    /** @return array{key_id:int, installation_id:string} */
    public function authenticate(Request $req): array
    {
        $ipBucket = 'authfail:' . $req->clientIp();
        $this->limiter->check($ipBucket, $this->failuresPerMinute);

        $header = $req->authorization();
        $key = null;
        if ($header !== null && preg_match('/^Bearer[ \t]+(\S+)[ \t]*$/i', $header, $m)) {
            $key = $m[1];
        }

        $row = null;
        if ($key !== null && strlen($key) >= 24 && strlen($key) <= 512
            && preg_match('/^fxk_([0-9a-f]{12})_[A-Za-z0-9_\-]{20,}$/', $key, $mm)) {
            $row = $this->db->one(
                'SELECT id, installation_id, key_hash, revoked_at, last_used_at FROM fx_keys WHERE prefix = ?',
                [$mm[1]]
            );
        }

        // Always hash and compare, so timing does not reveal whether a prefix exists.
        $calculated = hash('sha256', (string)$key);
        $stored = $row !== null ? (string)$row['key_hash'] : str_repeat('0', 64);
        $valid = hash_equals($stored, $calculated) && $row !== null && $row['revoked_at'] === null;

        if (!$valid) {
            $this->limiter->increment($ipBucket);
            throw new ApiError(401, 'invalid_key', $key === null ? 'Missing bearer key' : 'Unknown or revoked key');
        }

        $now = time();
        if ($row['last_used_at'] === null || $now - (int)$row['last_used_at'] > 60) {
            $this->db->run('UPDATE fx_keys SET last_used_at = ? WHERE id = ?', [$now, $row['id']]);
        }
        return ['key_id' => (int)$row['id'], 'installation_id' => (string)$row['installation_id']];
    }

    /** @return array{key:string, prefix:string, hash:string} */
    public static function generate(): array
    {
        $prefix = bin2hex(random_bytes(6));
        $secret = rtrim(strtr(base64_encode(random_bytes(30)), '+/', '-_'), '=');
        $key = self::PREFIX . $prefix . '_' . $secret;
        return ['key' => $key, 'prefix' => $prefix, 'hash' => hash('sha256', $key)];
    }
}
