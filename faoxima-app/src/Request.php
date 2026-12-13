<?php
declare(strict_types=1);

namespace Faoxima;

final class Request
{
    /**
     * @param array<string,mixed> $query
     * @param array<string,mixed> $server
     */
    private function __construct(
        public readonly string $method,
        public readonly string $path,
        public readonly array $query,
        public readonly string $rawBody,
        public readonly string $requestId,
        private readonly array $server,
    ) {
    }

    public static function fromGlobals(string $basePath, int $maxBody): self
    {
        $server = $_SERVER;
        $method = strtoupper((string)($server['REQUEST_METHOD'] ?? 'GET'));
        $uriPath = parse_url((string)($server['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
        $uriPath = is_string($uriPath) ? $uriPath : '/';
        $base = '/' . trim($basePath, '/');
        if ($uriPath !== $base && !str_starts_with($uriPath, $base . '/')) {
            throw new ApiError(404, 'unsupported_capability', 'Unknown route');
        }
        $path = '/' . trim(substr($uriPath, strlen($base)), '/');

        $length = (int)($server['CONTENT_LENGTH'] ?? 0);
        if ($length > $maxBody) {
            throw new ApiError(413, 'payload_too_large', 'Request body is too large');
        }
        $raw = '';
        if (in_array($method, ['PUT', 'PATCH', 'POST', 'DELETE'], true)) {
            $raw = (string)file_get_contents('php://input', false, null, 0, $maxBody + 1);
            if (strlen($raw) > $maxBody) {
                throw new ApiError(413, 'payload_too_large', 'Request body is too large');
            }
        }

        $rid = (string)($server['HTTP_X_FAOXIMA_REQUEST_ID'] ?? '');
        if (!preg_match('/^[A-Za-z0-9._:\-]{1,64}$/', $rid)) {
            $rid = bin2hex(random_bytes(8));
        }
        return new self($method, $path, $_GET, $raw, $rid, $server);
    }

    public function header(string $name): ?string
    {
        $key = 'HTTP_' . strtoupper(str_replace('-', '_', $name));
        return isset($this->server[$key]) ? (string)$this->server[$key] : null;
    }

    /** Apache/CGI may move the header; see the RewriteRule in .htaccess. */
    public function authorization(): ?string
    {
        foreach (['HTTP_AUTHORIZATION', 'REDIRECT_HTTP_AUTHORIZATION'] as $key) {
            if (!empty($this->server[$key])) {
                return (string)$this->server[$key];
            }
        }
        if (function_exists('getallheaders')) {
            foreach ((array)getallheaders() as $name => $value) {
                if (strcasecmp((string)$name, 'Authorization') === 0) {
                    return (string)$value;
                }
            }
        }
        return null;
    }

    public function isHttps(bool $trustProxy): bool
    {
        $https = strtolower((string)($this->server['HTTPS'] ?? ''));
        if ($https !== '' && $https !== 'off') {
            return true;
        }
        if (strtolower((string)($this->server['REQUEST_SCHEME'] ?? '')) === 'https') {
            return true;
        }
        return $trustProxy && strtolower((string)($this->server['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https';
    }

    public function clientIp(): string
    {
        return (string)($this->server['REMOTE_ADDR'] ?? '');
    }

    /** @return array<string,mixed> */
    public function json(): array
    {
        $raw = trim($this->rawBody);
        if ($raw === '' || $raw[0] !== '{') {
            throw ApiError::validation('Body must be a JSON object');
        }
        try {
            $data = json_decode($raw, true, 16, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw ApiError::validation('Body is not valid JSON');
        }
        if (!is_array($data)) {
            throw ApiError::validation('Body must be a JSON object');
        }
        return $data;
    }

    public function idempotencyKey(): string
    {
        $key = $this->header('Idempotency-Key');
        if ($key === null || $key === '') {
            throw ApiError::validation('Idempotency-Key header is required');
        }
        $len = strlen($key);
        if ($len < 16 || $len > 128 || !preg_match('/^[\x21-\x7E]+$/', $key)) {
            throw ApiError::validation('Idempotency-Key must be 16 to 128 visible characters');
        }
        return $key;
    }
}
