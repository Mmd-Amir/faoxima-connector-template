<?php
declare(strict_types=1);

namespace Faoxima;

/**
 * An error returned to Faoxima as {"error":{"code","message","retry_after"}}.
 * Messages are short, fixed texts: never keys, configs or raw panel bodies.
 */
final class ApiError extends \RuntimeException
{
    public function __construct(
        public readonly int $status,
        public readonly string $errorCode,
        string $message,
        public readonly ?int $retryAfter = null,
        // true when the panel may already have applied the change
        public readonly bool $uncertain = false,
    ) {
        parent::__construct($message);
    }

    /** Transient results are never stored as the final idempotent result. */
    public function isTransient(): bool
    {
        return $this->status === 202
            || $this->status === 429
            || $this->status >= 500
            || $this->errorCode === 'operation_in_progress';
    }

    public static function validation(string $message): self
    {
        return new self(400, 'validation_failed', $message);
    }

    public static function notFound(): self
    {
        return new self(404, 'service_not_found', 'No such service');
    }

    public static function pending(int $retryAfter = 30): self
    {
        return new self(202, 'operation_pending', 'Panel is still applying the change', $retryAfter, true);
    }

    public static function upstream(string $message = 'Panel API is unavailable', bool $uncertain = false, int $retryAfter = 30): self
    {
        return new self(503, 'upstream_unavailable', $message, $retryAfter, $uncertain);
    }

    public static function rateLimited(int $retryAfter): self
    {
        return new self(429, 'rate_limited', 'Too many requests', max(1, $retryAfter));
    }

    public static function unsupportedAction(string $message): self
    {
        return new self(422, 'unsupported_action', $message);
    }

    public static function unsupportedOption(string $message): self
    {
        return new self(422, 'unsupported_option', $message);
    }
}
