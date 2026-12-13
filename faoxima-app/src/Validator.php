<?php
declare(strict_types=1);

namespace Faoxima;

/** Request validation per panel-api.openapi.json (structural errors 400, semantic 422). */
final class Validator
{
    private const ID_RE = '/^[A-Za-z0-9][A-Za-z0-9._:\-]{0,63}$/';
    private const PLAN_RE = '/^[A-Za-z0-9][A-Za-z0-9._:\-]{0,127}$/';
    private const TS_RE = '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(\.\d{1,9})?Z$/';
    private const KINDS = ['paid', 'test', 'admin', 'bulk', 'gift'];

    public static function serviceId(string $id): string
    {
        if (!preg_match(self::ID_RE, $id)) {
            throw ApiError::validation('Invalid service id');
        }
        return $id;
    }

    /**
     * @return array{plan_id:string, plan:array, label:string, quota:?int, expire:?int, on_hold:?int,
     *               device_limit:?int, reference:?string, kind:?string}
     */
    public static function create(array $b, Context $c): array
    {
        self::onlyKeys($b, ['plan_id', 'label', 'quota_bytes', 'expires_at', 'on_hold', 'limits', 'reference', 'kind'], '');
        foreach (['plan_id', 'label', 'quota_bytes', 'expires_at'] as $key) {
            if (!array_key_exists($key, $b)) {
                throw ApiError::validation($key . ' is required');
            }
        }
        if (!is_string($b['plan_id']) || !preg_match(self::PLAN_RE, $b['plan_id'])) {
            throw ApiError::validation('plan_id is invalid');
        }
        if (!is_string($b['label']) || mb_strlen($b['label']) < 3 || mb_strlen($b['label']) > 191) {
            throw ApiError::validation('label must be 3 to 191 characters');
        }
        $quota = self::bytes($b['quota_bytes'], 'quota_bytes');
        $expire = self::timestamp($b['expires_at'], 'expires_at');

        $onHold = null;
        if (array_key_exists('on_hold', $b)) {
            if (!is_array($b['on_hold'])) {
                throw ApiError::validation('on_hold must be an object');
            }
            self::onlyKeys($b['on_hold'], ['duration_seconds'], 'on_hold.');
            $duration = $b['on_hold']['duration_seconds'] ?? null;
            if (!is_int($duration) || $duration < 60) {
                throw ApiError::validation('on_hold.duration_seconds must be an integer of at least 60');
            }
            $onHold = $duration;
        }

        $limits = [];
        if (array_key_exists('limits', $b)) {
            if (!is_array($b['limits'])) {
                throw ApiError::validation('limits must be an object');
            }
            self::onlyKeys($b['limits'], ['ip_limit', 'device_limit'], 'limits.');
            foreach ($b['limits'] as $name => $value) {
                if (!is_int($value) || $value < 1) {
                    throw ApiError::validation('limits.' . $name . ' must be an integer of at least 1');
                }
                $limits[$name] = $value;
            }
        }

        $reference = null;
        if (array_key_exists('reference', $b)) {
            if (!is_string($b['reference']) || strlen($b['reference']) > 64) {
                throw ApiError::validation('reference must be a string of at most 64 characters');
            }
            $reference = $b['reference'];
        }
        $kind = null;
        if (array_key_exists('kind', $b)) {
            if (!in_array($b['kind'], self::KINDS, true)) {
                throw ApiError::validation('kind is invalid');
            }
            $kind = $b['kind'];
        }

        // Semantic checks (422): nothing is changed.
        $plan = $c->plan($b['plan_id']);
        if ($plan === null) {
            throw new ApiError(422, 'plan_unknown', 'Unknown plan ' . $b['plan_id']);
        }
        if (isset($limits['ip_limit'])) {
            throw ApiError::unsupportedOption('ip_limit is not supported by this panel');
        }
        if (isset($limits['device_limit']) && (!$c->has('device_limit') || !Context::planAllows($plan, 'device_limit'))) {
            throw ApiError::unsupportedOption('device_limit is not supported on this plan');
        }
        if ($onHold !== null) {
            if (!$c->has('on_hold') || !Context::planAllows($plan, 'on_hold') || ($plan['on_hold'] ?? true) === false) {
                throw ApiError::unsupportedOption('on_hold is not supported on this plan');
            }
            // With on_hold the expiry starts on first connection; a sent expires_at is ignored.
            $expire = null;
        }
        if ($quota === 0) {
            throw ApiError::unsupportedOption('quota_bytes 0 is not supported; send null for unlimited');
        }
        return [
            'plan_id' => $b['plan_id'],
            'plan' => $plan,
            'label' => $b['label'],
            'quota' => $quota,
            'expire' => $expire,
            'on_hold' => $onHold,
            'device_limit' => $limits['device_limit'] ?? null,
            'reference' => $reference,
            'kind' => $kind,
        ];
    }

    public static function panelUsername(string $label, string $marker, Context $c): string
    {
        $pattern = (string)$c->cfg->get('upstream.username_pattern', '/\A[A-Za-z0-9_]{3,32}\z/');
        if (preg_match($pattern, $label) === 1) {
            return $label;
        }
        $username = 'fx_' . $marker;
        if (preg_match($pattern, $username) !== 1) {
            throw ApiError::unsupportedOption('The panel username pattern rejects the generated username');
        }
        return $username;
    }

    /** @return array<string,mixed> normalised PATCH action */
    public static function change(array $b, Context $c): array
    {
        $action = $b['action'] ?? null;
        if (!is_string($action)) {
            throw ApiError::validation('action is required');
        }
        $known = ['renew', 'set_enabled', 'reset_usage', 'rotate_configs'];
        if (!in_array($action, $known, true) || !$c->has($action)) {
            throw ApiError::unsupportedAction(mb_substr($action, 0, 40) . ' is not supported by this panel');
        }

        switch ($action) {
            case 'renew':
                self::onlyKeys($b, ['action', 'quota_bytes', 'expires_at', 'reset_usage', 'enable'], '');
                $hasQuota = array_key_exists('quota_bytes', $b);
                $hasExpire = array_key_exists('expires_at', $b);
                if (!$hasQuota && !$hasExpire) {
                    throw ApiError::validation('renew needs quota_bytes or expires_at');
                }
                $quota = $hasQuota ? self::bytes($b['quota_bytes'], 'quota_bytes') : null;
                $expire = $hasExpire ? self::timestamp($b['expires_at'], 'expires_at') : null;
                $reset = $b['reset_usage'] ?? false;
                $enable = $b['enable'] ?? false;
                if (!is_bool($reset) || !is_bool($enable)) {
                    throw ApiError::validation('reset_usage and enable must be booleans');
                }
                if ($reset && !$c->has('reset_usage')) {
                    throw ApiError::unsupportedAction('reset_usage is not supported by this panel');
                }
                if ($hasQuota && $quota === 0) {
                    throw ApiError::unsupportedOption('quota_bytes 0 is not supported; send null for unlimited');
                }
                return [
                    'action' => 'renew', 'has_quota' => $hasQuota, 'quota' => $quota,
                    'has_expire' => $hasExpire, 'expire' => $expire, 'reset_usage' => $reset, 'enable' => $enable,
                ];
            case 'set_enabled':
                self::onlyKeys($b, ['action', 'enabled'], '');
                if (!array_key_exists('enabled', $b) || !is_bool($b['enabled'])) {
                    throw ApiError::validation('enabled must be a boolean');
                }
                return ['action' => 'set_enabled', 'enabled' => $b['enabled']];
            default:
                self::onlyKeys($b, ['action'], '');
                return ['action' => $action];
        }
    }

    private static function onlyKeys(array $data, array $allowed, string $prefix): void
    {
        foreach (array_keys($data) as $key) {
            if (!in_array((string)$key, $allowed, true)) {
                throw ApiError::validation('Unknown field ' . $prefix . mb_substr((string)$key, 0, 40));
            }
        }
    }

    private static function bytes(mixed $value, string $name): ?int
    {
        if ($value === null) {
            return null;
        }
        if (!is_int($value) || $value < 0) {
            throw ApiError::validation($name . ' must be a non-negative integer or null');
        }
        return $value;
    }

    private static function timestamp(mixed $value, string $name): ?int
    {
        if ($value === null) {
            return null;
        }
        if (!is_string($value) || !preg_match(self::TS_RE, $value)) {
            throw ApiError::validation($name . ' must be a UTC RFC 3339 time ending in Z, or null');
        }
        try {
            $ts = (new \DateTimeImmutable($value))->getTimestamp();
        } catch (\Exception) {
            throw ApiError::validation($name . ' is not a valid time');
        }
        if (gmdate('Y-m-d\TH:i:s', $ts) !== substr($value, 0, 19)) {
            throw ApiError::validation($name . ' is not a valid time');
        }
        return $ts;
    }
}
