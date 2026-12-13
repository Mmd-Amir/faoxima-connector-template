<?php
declare(strict_types=1);

namespace Faoxima;

/** the upstream panel user -> Faoxima Service object. */
final class ServiceMapper
{
    private const STATUSES = ['active', 'disabled', 'limited', 'expired', 'on_hold'];

    public static function map(Context $c, array $row, array $user): array
    {
        $status = is_string($user['status'] ?? null) && in_array($user['status'], self::STATUSES, true)
            ? $user['status'] : 'active';

        $onHold = null;
        if ($status === 'on_hold') {
            $onHold = self::positive($user['on_hold_expire_duration'] ?? null)
                ?? self::positive($row['on_hold_seconds'] ?? null);
        }
        $used = self::int($user['used_traffic'] ?? null);

        $service = [
            'id' => (string)$row['id'],
            'label' => (string)$row['label'],
            'plan_id' => $row['plan_id'] !== null ? (string)$row['plan_id'] : ($c->defaultPlanId() ?? ''),
            'status' => $status,
            'enabled' => $status !== 'disabled',
            'used_bytes' => $used === null ? null : max(0, $used),
            'quota_bytes' => self::positive($user['data_limit'] ?? null),
            'expires_at' => Time::fromUnix(self::positive($user['expire'] ?? null)),
            'on_hold_duration_seconds' => $onHold,
            'online_at' => Time::panelToZ($user['online_at'] ?? null),
            'subscription_url' => $c->samplePlanHosts($row) === null ? self::absoluteUrl($c, $user['subscription_url'] ?? null) : null,
            'created_at' => Time::fromUnix((int)$row['created_at']),
            'updated_at' => Time::fromUnix((int)$row['updated_at']),
        ];

        $plan = $row['plan_id'] !== null ? $c->plan((string)$row['plan_id']) : null;
        if ($plan !== null && isset($plan['capabilities']) && is_array($plan['capabilities'])) {
            $service['capabilities'] = array_values(array_filter(
                $c->capabilities(),
                static fn (string $cap): bool => Context::planAllows($plan, $cap)
            ));
        }
        return $service;
    }

    public static function absoluteUrl(Context $c, mixed $url): ?string
    {
        if (!is_string($url) || $url === '') {
            return null;
        }
        if (str_starts_with($url, '/')) {
            $url = $c->upstream()->publicUrl() . $url;
        }
        if (!preg_match('#^https?://[^\s]+$#i', $url) || strlen($url) > 8192) {
            return null;
        }
        return $url;
    }

    public static function int(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value;
        }
        if (is_float($value)) {
            return (int)$value;
        }
        if (is_string($value) && preg_match('/^-?\d+$/', $value)) {
            return (int)$value;
        }
        return null;
    }

    /** Panel uses 0 or null for "unlimited" / "no expiry". */
    public static function positive(mixed $value): ?int
    {
        $int = self::int($value);
        return $int !== null && $int > 0 ? $int : null;
    }
}
