<?php
declare(strict_types=1);

namespace Faoxima;

/** Fixed one-minute windows stored in MySQL (shared hosting has no Redis). */
final class RateLimiter
{
    public function __construct(private Db $db)
    {
    }

    private function window(): int
    {
        return intdiv(time(), 60) * 60;
    }

    private function retryAfter(): int
    {
        return max(1, $this->window() + 60 - time());
    }

    public function increment(string $bucket): int
    {
        $hash = hash('sha256', $bucket);
        $window = $this->window();
        $this->db->run(
            'INSERT INTO fx_rate (bucket, window_start, hits) VALUES (?, ?, 1) ON DUPLICATE KEY UPDATE hits = hits + 1',
            [$hash, $window]
        );
        $row = $this->db->one('SELECT hits FROM fx_rate WHERE bucket = ? AND window_start = ?', [$hash, $window]);
        return (int)($row['hits'] ?? 1);
    }

    /** Throws 429 when the bucket already reached the limit (does not count). */
    public function check(string $bucket, int $limit): void
    {
        $row = $this->db->one(
            'SELECT hits FROM fx_rate WHERE bucket = ? AND window_start = ?',
            [hash('sha256', $bucket), $this->window()]
        );
        if ($row !== null && (int)$row['hits'] >= $limit) {
            throw ApiError::rateLimited($this->retryAfter());
        }
    }

    /** Counts one hit and throws 429 above the limit. */
    public function hit(string $bucket, int $limit): void
    {
        if ($this->increment($bucket) > $limit) {
            throw ApiError::rateLimited($this->retryAfter());
        }
    }

    public function cleanup(): void
    {
        $this->db->run('DELETE FROM fx_rate WHERE window_start < ?', [time() - 3600]);
    }
}
