<?php
declare(strict_types=1);

namespace Faoxima;

/**
 * Idempotency-Key handling, scoped to installation + method + path + key.
 *
 *  - same key, same body, finished    -> stored response is replayed
 *  - same key, different body         -> 409 idempotency_conflict
 *  - same key, still running          -> 409 operation_in_progress
 *  - same key, outcome unknown        -> this request takes over and reconciles
 */
final class Idempotency
{
    /** A running record is considered abandoned (process died) after this. */
    private const LOCK_SECONDS = 90;

    public function __construct(private Db $db, private int $retentionSeconds)
    {
    }

    public static function bodyHash(?array $body): string
    {
        if ($body === null) {
            return hash('sha256', '');
        }
        return hash('sha256', Response::encode(self::canonical($body)));
    }

    private static function canonical(array $value): array
    {
        if (!array_is_list($value)) {
            ksort($value, SORT_STRING);
        }
        foreach ($value as $k => $v) {
            if (is_array($v)) {
                $value[$k] = self::canonical($v);
            }
        }
        return $value;
    }

    public function begin(string $installation, string $method, string $path, string $key, string $requestHash): IdemRecord
    {
        $scope = hash('sha256', implode("\n", [$installation, $method, $path, $key]));

        for ($attempt = 0; $attempt < 3; $attempt++) {
            $now = time();
            try {
                $this->db->run(
                    "INSERT INTO fx_idempotency (scope_hash, installation_id, method, path, request_hash, state,
                        locked_until, attempts, created_at, updated_at, expires_at)
                     VALUES (?, ?, ?, ?, ?, 'running', ?, 1, ?, ?, ?)",
                    [$scope, $installation, $method, mb_substr($path, 0, 200), $requestHash,
                        $now + self::LOCK_SECONDS, $now, $now, $now + $this->retentionSeconds]
                );
                return new IdemRecord($scope);
            } catch (\PDOException $e) {
                if (!Db::isDuplicate($e)) {
                    throw $e;
                }
            }

            $row = $this->db->one('SELECT * FROM fx_idempotency WHERE scope_hash = ?', [$scope]);
            if ($row === null) {
                continue;
            }
            if ((int)$row['expires_at'] < $now) {
                $this->db->run('DELETE FROM fx_idempotency WHERE scope_hash = ? AND expires_at < ?', [$scope, $now]);
                continue;
            }
            if (!hash_equals((string)$row['request_hash'], $requestHash)) {
                throw new ApiError(409, 'idempotency_conflict', 'Idempotency-Key reused with a different body');
            }
            if ($row['state'] === 'done') {
                $rec = new IdemRecord($scope);
                $rec->replay = true;
                $rec->status = (int)$row['status_code'];
                $rec->body = $row['response_body'] !== null ? json_decode((string)$row['response_body'], true) : null;
                return $rec;
            }
            $updated = $this->db->run(
                "UPDATE fx_idempotency SET state = 'running', locked_until = ?, attempts = attempts + 1, updated_at = ?
                 WHERE scope_hash = ? AND (state = 'pending' OR (state = 'running' AND locked_until < ?))",
                [$now + self::LOCK_SECONDS, $now, $scope, $now]
            )->rowCount();
            if ($updated === 0) {
                throw new ApiError(409, 'operation_in_progress', 'A request with this key is still running', 5);
            }
            $rec = new IdemRecord($scope);
            $progress = $row['progress'] !== null ? json_decode((string)$row['progress'], true) : null;
            $rec->progress = is_array($progress) ? $progress : [];
            return $rec;
        }
        throw new ApiError(409, 'operation_in_progress', 'A request with this key is still running', 5);
    }

    /** Persist an operation step BEFORE it is sent to the panel. */
    public function saveProgress(IdemRecord $rec, array $merge): void
    {
        $rec->progress = array_merge($rec->progress, $merge);
        $this->db->run(
            'UPDATE fx_idempotency SET progress = ?, locked_until = ?, updated_at = ? WHERE scope_hash = ?',
            [Response::encode($rec->progress), time() + self::LOCK_SECONDS, time(), $rec->scope]
        );
    }

    public function finish(IdemRecord $rec, Response $response): void
    {
        $this->db->run(
            "UPDATE fx_idempotency SET state = 'done', status_code = ?, response_body = ?, locked_until = 0, updated_at = ?
             WHERE scope_hash = ?",
            [$response->status, $response->body === null ? null : Response::encode($response->body), time(), $rec->scope]
        );
    }

    /** Outcome unknown: keep the record so the next retry with this key reconciles. */
    public function markPending(IdemRecord $rec): void
    {
        $this->db->run(
            "UPDATE fx_idempotency SET state = 'pending', locked_until = 0, updated_at = ? WHERE scope_hash = ?",
            [time(), $rec->scope]
        );
    }

    /** Nothing reached the panel: forget the key so a retry starts fresh. */
    public function abandon(IdemRecord $rec): void
    {
        if ($rec->progress !== []) {
            $this->markPending($rec);
            return;
        }
        $this->db->run("DELETE FROM fx_idempotency WHERE scope_hash = ? AND state <> 'done'", [$rec->scope]);
    }

    public function cleanup(): int
    {
        return $this->db->run('DELETE FROM fx_idempotency WHERE expires_at < ?', [time()])->rowCount();
    }
}
