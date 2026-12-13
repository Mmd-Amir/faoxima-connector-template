<?php
declare(strict_types=1);

namespace Faoxima;

final class Time
{
    /** UTC RFC 3339 with trailing Z, as required by the contract. */
    public static function fromUnix(?int $timestamp): ?string
    {
        return $timestamp === null ? null : gmdate('Y-m-d\TH:i:s\Z', $timestamp);
    }

    /** the upstream panel timestamps are UTC without a zone ("2026-08-23T18:12:44") or unix seconds. */
    public static function panelToZ(mixed $value): ?string
    {
        if ($value === null || $value === '' || $value === 0) {
            return null;
        }
        if (is_int($value) || (is_string($value) && ctype_digit($value))) {
            return (int)$value > 0 ? self::fromUnix((int)$value) : null;
        }
        if (!is_string($value)) {
            return null;
        }
        try {
            $date = new \DateTimeImmutable($value, new \DateTimeZone('UTC'));
        } catch (\Exception) {
            return null;
        }
        return self::fromUnix($date->getTimestamp());
    }
}
