<?php
declare(strict_types=1);

namespace Faoxima;

/** Per-request context: config, database, authenticated installation. */
final class Context
{
    public const REQUIRED = ['create', 'read', 'configs', 'renew', 'delete'];
    public const OPTIONAL = ['set_enabled', 'reset_usage', 'rotate_configs', 'plans', 'lookup', 'on_hold', 'device_limit'];

    private ?UpstreamClient $upstream = null;
    private ?ServiceRepo $repo = null;
    private ?Idempotency $idem = null;

    public function __construct(public readonly Config $cfg, public readonly Db $db, public readonly string $inst)
    {
    }

    public function upstream(): UpstreamClient
    {
        return $this->upstream ??= new UpstreamClient(
            (array)$this->cfg->get('upstream', []),
            $this->db,
            new Crypto((string)$this->cfg->get('app_secret', ''))
        );
    }

    public function repo(): ServiceRepo
    {
        return $this->repo ??= new ServiceRepo($this->db);
    }

    public function idem(): Idempotency
    {
        $retention = max(604800, (int)$this->cfg->get('idempotency_retention_seconds', 1209600));
        return $this->idem ??= new Idempotency($this->db, $retention);
    }

    /** Capabilities declared in /health: required ones plus enabled optional ones. */
    public function capabilities(): array
    {
        $caps = self::REQUIRED;
        foreach (self::OPTIONAL as $cap) {
            if ((bool)$this->cfg->get('capabilities.' . $cap, true)) {
                $caps[] = $cap;
            }
        }
        return $caps;
    }

    public function has(string $cap): bool
    {
        return in_array($cap, $this->capabilities(), true);
    }

    /** @return array<string, array<string,mixed>> */
    public function plans(): array
    {
        $plans = [];
        foreach ((array)$this->cfg->get('plans', []) as $id => $plan) {
            if (is_array($plan)) {
                $plans[(string)$id] = $plan;
            }
        }
        return $plans;
    }

    public function plan(string $id): ?array
    {
        return $this->plans()[$id] ?? null;
    }

    /** @return list<int>|null Fixed delivery selection, or null for a regular plan. */
    public function samplePlanHosts(array $row): ?array
    {
        $plan = $this->plan((string)($row['plan_id'] ?? ''));
        return ($plan['source'] ?? null) === 'sample' ? array_values((array)($plan['wg_hosts'] ?? [])) : null;
    }

    public function defaultPlanId(): ?string
    {
        $first = array_key_first($this->plans());
        return $first === null ? null : (string)$first;
    }

    public static function planAllows(?array $plan, string $cap): bool
    {
        if ($plan === null || !isset($plan['capabilities']) || !is_array($plan['capabilities'])) {
            return true;
        }
        return in_array($cap, $plan['capabilities'], true);
    }

    /** Serialise writes per service with a MySQL named lock. */
    public function withServiceLock(string $id, callable $fn): mixed
    {
        $name = 'fxs:' . sha1($this->inst . "\n" . $id);
        if (!$this->db->lock($name, 8)) {
            throw new ApiError(409, 'operation_in_progress', 'Another change to this service is running', 5);
        }
        try {
            return $fn();
        } finally {
            try {
                $this->db->unlock($name);
            } catch (\Throwable) {
            }
        }
    }
}
