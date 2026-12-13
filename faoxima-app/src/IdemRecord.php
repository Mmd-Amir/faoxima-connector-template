<?php
declare(strict_types=1);

namespace Faoxima;

final class IdemRecord
{
    public bool $replay = false;
    public ?int $status = null;
    /** @var array<string,mixed>|null */
    public ?array $body = null;
    /** @var array<string,mixed> Steps already sent to the panel for this operation. */
    public array $progress = [];

    public function __construct(public readonly string $scope)
    {
    }

    public function replayResponse(): Response
    {
        return new Response($this->status ?? 200, $this->body);
    }
}
