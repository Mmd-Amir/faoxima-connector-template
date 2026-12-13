<?php
declare(strict_types=1);

namespace Faoxima;

final class Response
{
    /**
     * @param array<string,mixed>|null $body
     * @param array<string,string> $headers
     */
    public function __construct(public int $status, public ?array $body = null, public array $headers = [])
    {
    }

    public static function json(int $status, array $body, array $headers = []): self
    {
        return new self($status, $body, $headers);
    }

    public static function noContent(): self
    {
        return new self(204);
    }

    public static function fromError(ApiError $e): self
    {
        $error = ['code' => $e->errorCode, 'message' => mb_substr($e->getMessage(), 0, 300)];
        $headers = [];
        if ($e->retryAfter !== null) {
            $error['retry_after'] = $e->retryAfter;
            $headers['Retry-After'] = (string)$e->retryAfter;
        }
        return new self($e->status, ['error' => $error], $headers);
    }

    public static function encode(array $body): string
    {
        return (string)json_encode(
            $body,
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE
        );
    }

    public function send(): void
    {
        if (headers_sent()) {
            return;
        }
        header_remove('X-Powered-By');
        http_response_code($this->status);
        header('Cache-Control: no-store');
        header('X-Content-Type-Options: nosniff');
        foreach ($this->headers as $name => $value) {
            header($name . ': ' . $value);
        }
        if ($this->status === 204 || $this->body === null) {
            return;
        }
        header('Content-Type: application/json; charset=utf-8');
        echo self::encode($this->body);
    }
}
