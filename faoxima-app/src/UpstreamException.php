<?php
declare(strict_types=1);

namespace Faoxima;

/** Network failure talking to the panel (no HTTP response). */
final class UpstreamException extends \RuntimeException
{
    public function __construct(string $message, public readonly bool $maybeApplied)
    {
        parent::__construct($message);
    }
}
