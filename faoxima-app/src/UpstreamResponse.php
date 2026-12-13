<?php
declare(strict_types=1);

namespace Faoxima;

final class UpstreamResponse
{
    /** @param array<string,string> $headers lower-case names */
    public function __construct(
        public readonly int $status,
        public readonly string $body,
        public readonly array $headers,
    ) {
    }

    public function ok(): bool
    {
        return $this->status >= 200 && $this->status < 300;
    }

    /** @return array<mixed>|null */
    public function json(): ?array
    {
        $data = json_decode($this->body, true);
        return is_array($data) ? $data : null;
    }

    public function retryAfter(int $default = 30): int
    {
        $value = trim($this->headers['retry-after'] ?? '');
        return ctype_digit($value) ? max(1, min(3600, (int)$value)) : $default;
    }
}
