<?php
declare(strict_types=1);

namespace Faoxima;

final class Db
{
    private ?\PDO $pdo = null;

    /** @param array<string,mixed> $cfg */
    public function __construct(private array $cfg)
    {
    }

    public function pdo(): \PDO
    {
        if ($this->pdo === null) {
            $this->pdo = new \PDO(
                (string)($this->cfg['dsn'] ?? ''),
                (string)($this->cfg['user'] ?? ''),
                (string)($this->cfg['password'] ?? ''),
                [
                    \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
                    \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC,
                    \PDO::ATTR_EMULATE_PREPARES => false,
                    \PDO::ATTR_STRINGIFY_FETCHES => false,
                    \PDO::ATTR_TIMEOUT => 5,
                ]
            );
            $this->pdo->exec("SET time_zone = '+00:00'");
        }
        return $this->pdo;
    }

    public function run(string $sql, array $params = []): \PDOStatement
    {
        $st = $this->pdo()->prepare($sql);
        $st->execute(array_values($params));
        return $st;
    }

    /** @return array<string,mixed>|null */
    public function one(string $sql, array $params = []): ?array
    {
        $row = $this->run($sql, $params)->fetch();
        return $row === false ? null : $row;
    }

    /** @return list<array<string,mixed>> */
    public function all(string $sql, array $params = []): array
    {
        return $this->run($sql, $params)->fetchAll();
    }

    /** Named MySQL lock, used to serialise writes per service. */
    public function lock(string $name, int $timeoutSeconds): bool
    {
        return (int)$this->run('SELECT GET_LOCK(?, ?)', [$name, $timeoutSeconds])->fetchColumn() === 1;
    }

    public function unlock(string $name): void
    {
        $this->run('SELECT RELEASE_LOCK(?)', [$name]);
    }

    public static function isDuplicate(\PDOException $e): bool
    {
        return (int)($e->errorInfo[1] ?? 0) === 1062;
    }
}
