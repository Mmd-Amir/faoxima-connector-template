<?php
declare(strict_types=1);

namespace Faoxima\Handlers;

use Faoxima\ApiError;
use Faoxima\Context;
use Faoxima\Request;
use Faoxima\Response;
use Faoxima\ServiceMapper;

/**
 * GET /services?label=&status=&limit=&cursor=  (capability: lookup)
 * Only services of the calling installation are returned. A label with no
 * mapping is adopted from the panel (exact username match) as "upstream:<username>".
 */
final class Lookup
{
    private const STATUSES = ['active', 'pending', 'on_hold', 'disabled', 'expired', 'limited', 'quota_exhausted'];
    private const PAGE = 100;

    public function __construct(private Context $c, private Services $services)
    {
    }

    public function handle(Request $r): Response
    {
        if (!$this->c->has('lookup')) {
            throw new ApiError(422, 'unsupported_capability', 'lookup is not supported');
        }
        $q = $r->query;
        $label = isset($q['label']) && is_string($q['label']) && $q['label'] !== '' ? $q['label'] : null;
        $status = isset($q['status']) && is_string($q['status']) && $q['status'] !== '' ? $q['status'] : null;
        if ($label === null && $status === null) {
            throw ApiError::validation('label or status is required');
        }
        if ($label !== null && mb_strlen($label) > 191) {
            throw ApiError::validation('label is too long');
        }
        if ($status !== null && !in_array($status, self::STATUSES, true)) {
            throw ApiError::validation('status is invalid');
        }
        if ($status === 'quota_exhausted') {
            $status = 'limited';
        }
        $limit = 50;
        if (isset($q['limit'])) {
            if (!is_string($q['limit']) || !ctype_digit($q['limit']) || (int)$q['limit'] < 1 || (int)$q['limit'] > 100) {
                throw ApiError::validation('limit must be 1 to 100');
            }
            $limit = (int)$q['limit'];
        }
        $cursor = isset($q['cursor']) && is_string($q['cursor']) && $q['cursor'] !== '' ? $q['cursor'] : null;
        if ($cursor !== null && strlen($cursor) > 256) {
            throw ApiError::validation('cursor is invalid');
        }

        return $label !== null ? $this->byLabel($label, $status, $limit) : $this->byStatus((string)$status, $limit, $cursor);
    }

    private function byLabel(string $label, ?string $status, int $limit): Response
    {
        $rows = $this->c->repo()->byLabel($this->c->inst, $label);
        if ($rows === []) {
            $adopted = $this->adoptByLabel($label);
            if ($adopted !== null) {
                $rows = [$adopted];
            }
        }
        $services = [];
        foreach ($rows as $row) {
            try {
                $row = $this->services->resolve((string)$row['id']);
                $user = $this->services->fetchUser($row);
            } catch (ApiError $e) {
                if ($e->status === 404) {
                    continue;
                }
                throw $e;
            }
            $service = ServiceMapper::map($this->c, $row, $user);
            if ($status !== null && $service['status'] !== $status) {
                continue;
            }
            $services[] = $service;
            if (count($services) >= $limit) {
                break;
            }
        }
        return Response::json(200, ['services' => $services, 'next_cursor' => null]);
    }

    private function adoptByLabel(string $label): ?array
    {
        $pattern = (string)$this->c->cfg->get('upstream.username_pattern', '/^[A-Za-z0-9_]{3,32}$/');
        if (!preg_match($pattern, $label)) {
            return null;
        }
        $mapped = $this->c->repo()->activeByUpstream($this->c->inst, [$label]);
        if ($mapped !== []) {
            return reset($mapped);
        }
        if ($this->c->repo()->mappedAnywhere($label)) {
            return null; // belongs to another Faoxima installation
        }
        $res = $this->c->upstream()->getUser($label);
        if ($res->status === 404 || $res->status === 403) {
            return null;
        }
        if (!$res->ok()) {
            $this->services->fail($res, false);
        }
        $user = $res->json() ?? [];
        $created = is_string($user['created_at'] ?? null) ? mb_substr($user['created_at'], 0, 40) : null;
        return $this->c->repo()->adopt($this->c->inst, 'upstream:' . $label, $label, $this->c->defaultPlanId(), $created);
    }

    private function byStatus(string $status, int $limit, ?string $cursor): Response
    {
        if ($status === 'pending') {
            return Response::json(200, ['services' => [], 'next_cursor' => null]);
        }
        $offset = 0;
        if ($cursor !== null) {
            $decoded = json_decode((string)base64_decode(strtr($cursor, '-_', '+/'), true), true);
            if (!is_array($decoded) || !is_int($decoded['o'] ?? null) || $decoded['o'] < 0 || ($decoded['s'] ?? null) !== $status) {
                throw ApiError::validation('cursor is invalid');
            }
            $offset = $decoded['o'];
        }

        $services = [];
        $next = null;
        for ($round = 0; $round < 5; $round++) {
            $res = $this->c->upstream()->listUsers(['offset' => $offset, 'limit' => self::PAGE, 'status' => $status]);
            if (!$res->ok()) {
                $this->services->fail($res, false);
            }
            $json = $res->json() ?? [];
            $users = isset($json['users']) && is_array($json['users']) ? $json['users'] : (array_is_list($json) ? $json : []);
            $users = array_values(array_filter($users, 'is_array'));

            $names = [];
            foreach ($users as $user) {
                if (is_string($user['username'] ?? null)) {
                    $names[] = $user['username'];
                }
            }
            $rows = $this->c->repo()->activeByUpstream($this->c->inst, array_values(array_unique($names)));

            foreach ($users as $index => $user) {
                $name = $user['username'] ?? null;
                if (!is_string($name) || !isset($rows[$name]) || !Services::sameUser($rows[$name], $user)) {
                    continue;
                }
                $service = ServiceMapper::map($this->c, $rows[$name], $user);
                if ($service['status'] !== $status) {
                    continue;
                }
                $services[] = $service;
                if (count($services) >= $limit) {
                    $consumed = $index + 1;
                    $next = ($consumed < count($users) || count($users) === self::PAGE) ? $offset + $consumed : null;
                    break 2;
                }
            }
            if (count($users) < self::PAGE) {
                $next = null;
                break;
            }
            $offset += count($users);
            $next = $offset;
        }

        $nextCursor = $next === null ? null
            : rtrim(strtr(base64_encode((string)json_encode(['o' => $next, 's' => $status])), '+/', '-_'), '=');
        return Response::json(200, ['services' => $services, 'next_cursor' => $nextCursor]);
    }
}
