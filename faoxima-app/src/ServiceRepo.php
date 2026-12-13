<?php
declare(strict_types=1);

namespace Faoxima;

/** Durable mapping: (installation, Faoxima id) -> the upstream panel username, plus tombstones. */
final class ServiceRepo
{
    public function __construct(private Db $db)
    {
    }

    /** @return array<string,mixed>|null */
    public function find(string $inst, string $id): ?array
    {
        return $this->db->one('SELECT * FROM fx_services WHERE installation_id = ? AND id = ?', [$inst, $id]);
    }

    /** @param array{label:string, username:string, plan_id:?string, marker:string, hash:string, on_hold:?int} $f */
    public function upsertCreating(string $inst, string $id, array $f): void
    {
        $now = time();
        $this->db->run(
            "INSERT INTO fx_services (installation_id, id, label, upstream_username, plan_id, marker, state, create_hash,
                on_hold_seconds, adopted, created_at, updated_at)
             VALUES (?, ?, ?, ?, ?, ?, 'creating', ?, ?, 0, ?, ?)
             ON DUPLICATE KEY UPDATE label = VALUES(label), upstream_username = VALUES(upstream_username),
                plan_id = VALUES(plan_id), marker = VALUES(marker), state = 'creating', create_hash = VALUES(create_hash),
                on_hold_seconds = VALUES(on_hold_seconds), updated_at = VALUES(updated_at)",
            [$inst, $id, $f['label'], $f['username'], $f['plan_id'], $f['marker'], $f['hash'], $f['on_hold'], $now, $now]
        );
    }

    public function activate(string $inst, string $id, ?string $upstreamCreatedAt): void
    {
        $this->db->run(
            "UPDATE fx_services SET state = 'active', upstream_created_at = COALESCE(?, upstream_created_at), updated_at = ?
             WHERE installation_id = ? AND id = ? AND state IN ('creating', 'active')",
            [$upstreamCreatedAt, time(), $inst, $id]
        );
    }

    public function fail(string $inst, string $id): void
    {
        $this->db->run(
            "UPDATE fx_services SET state = 'failed', updated_at = ? WHERE installation_id = ? AND id = ? AND state = 'creating'",
            [time(), $inst, $id]
        );
    }

    /** Permanent tombstone: the id can never be created again. */
    public function tombstone(string $inst, string $id): void
    {
        $now = time();
        $this->db->run(
            "INSERT INTO fx_services (installation_id, id, state, created_at, updated_at, deleted_at)
             VALUES (?, ?, 'deleted', ?, ?, ?)
             ON DUPLICATE KEY UPDATE state = 'deleted', updated_at = VALUES(updated_at),
                deleted_at = COALESCE(deleted_at, VALUES(deleted_at))",
            [$inst, $id, $now, $now, $now]
        );
    }

    public function touch(string $inst, string $id): void
    {
        $this->db->run('UPDATE fx_services SET updated_at = ? WHERE installation_id = ? AND id = ?', [time(), $inst, $id]);
    }

    public function setStatusBeforeDisable(string $inst, string $id, ?string $status): void
    {
        $this->db->run(
            'UPDATE fx_services SET status_before_disable = ?, updated_at = ? WHERE installation_id = ? AND id = ?',
            [$status, time(), $inst, $id]
        );
    }

    /** @return list<array<string,mixed>> */
    public function byLabel(string $inst, string $label): array
    {
        return $this->db->all(
            "SELECT * FROM fx_services WHERE installation_id = ? AND label = ? AND state IN ('active', 'creating')
             ORDER BY created_at LIMIT 100",
            [$inst, $label]
        );
    }

    /**
     * @param list<string> $usernames
     * @return array<string, array<string,mixed>> keyed by upstream username
     */
    public function activeByUpstream(string $inst, array $usernames): array
    {
        if ($usernames === []) {
            return [];
        }
        $marks = implode(',', array_fill(0, count($usernames), '?'));
        $rows = $this->db->all(
            "SELECT * FROM fx_services WHERE installation_id = ? AND state = 'active' AND upstream_username IN ($marks)
             ORDER BY adopted, created_at",
            array_merge([$inst], $usernames)
        );
        $out = [];
        foreach ($rows as $row) {
            $out[(string)$row['upstream_username']] ??= $row;
        }
        return $out;
    }

    /** True when any installation already maps this panel username (so it must not be adopted). */
    public function mappedAnywhere(string $username): bool
    {
        return $this->db->one(
            "SELECT 1 FROM fx_services WHERE upstream_username = ? AND state IN ('active', 'creating') LIMIT 1",
            [$username]
        ) !== null;
    }

    /** Map a panel user that existed before the connector, under id "upstream:<username>". */
    public function adopt(string $inst, string $id, string $username, ?string $planId, ?string $upstreamCreatedAt): array
    {
        $now = time();
        $this->db->run(
            "INSERT IGNORE INTO fx_services (installation_id, id, label, upstream_username, plan_id, state, adopted,
                upstream_created_at, created_at, updated_at)
             VALUES (?, ?, ?, ?, ?, 'active', 1, ?, ?, ?)",
            [$inst, $id, $username, $username, $planId, $upstreamCreatedAt, $now, $now]
        );
        return (array)$this->find($inst, $id);
    }
}
