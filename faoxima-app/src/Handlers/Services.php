<?php
declare(strict_types=1);

namespace Faoxima\Handlers;

use Faoxima\ApiError;
use Faoxima\Context;
use Faoxima\IdemRecord;
use Faoxima\Idempotency;
use Faoxima\Log;
use Faoxima\Request;
use Faoxima\Response;
use Faoxima\ServiceMapper;
use Faoxima\Time;
use Faoxima\UpstreamException;
use Faoxima\UpstreamResponse;
use Faoxima\Validator;

/**
 * PUT/GET/PATCH/DELETE /services/{id}
 *
 * Identity: the Faoxima path id. The stored upstream username is separate from the label.
 * The user's note carries "fx:<marker>" where marker = sha256(installation|id),
 * so a create whose response was lost resolves to the same panel user.
 */
final class Services
{
    public function __construct(private Context $c)
    {
    }

    public static function marker(string $inst, string $id): string
    {
        return substr(hash('sha256', 'faoxima|' . $inst . '|' . $id), 0, 24);
    }

    // ------------------------------------------------------------------ create

    public function create(Request $r, string $id): Response
    {
        $body = $r->json();
        $in = Validator::create($body, $this->c);
        $key = $r->idempotencyKey();
        $hash = Idempotency::bodyHash($body);

        $rec = $this->c->idem()->begin($this->c->inst, 'PUT', '/services/' . $id, $key, $hash);
        if ($rec->replay) {
            return $this->replayCreate($id, $rec);
        }
        return $this->guarded($rec, $id, fn (): Response => $this->doCreate($id, $in, $hash, $rec));
    }

    /** A replayed successful create answers 200 with the current service. */
    private function replayCreate(string $id, IdemRecord $rec): Response
    {
        if ($rec->status !== 200 && $rec->status !== 201) {
            return $rec->replayResponse();
        }
        $row = $this->c->repo()->find($this->c->inst, $id);
        if ($row !== null && $row['state'] === 'deleted') {
            return Response::fromError(new ApiError(409, 'service_deleted', 'This id was deleted'));
        }
        try {
            return Response::json(200, $this->readArray($id));
        } catch (ApiError | UpstreamException) {
            return new Response(200, $rec->body);
        }
    }

    private function doCreate(string $id, array $in, string $hash, IdemRecord $rec): Response
    {
        $repo = $this->c->repo();
        $inst = $this->c->inst;
        $up = $this->c->upstream();

        $row = $repo->find($inst, $id);
        if ($row !== null) {
            if ($row['state'] === 'deleted') {
                throw new ApiError(409, 'service_deleted', 'This id was deleted');
            }
            if ((int)$row['adopted'] === 1
                || ($row['create_hash'] !== null && !hash_equals((string)$row['create_hash'], $hash))) {
                throw new ApiError(409, 'idempotency_conflict', 'This id already exists with a different body');
            }
            if ($row['state'] === 'active') {
                $user = $this->fetchUserOrNull($row);
                if ($user !== null) {
                    return Response::json(200, ServiceMapper::map($this->c, $row, $user));
                }
            }
        }

        $marker = self::marker($inst, $id);
        $username = $row !== null ? (string)$row['upstream_username'] : Validator::panelUsername($in['label'], $marker, $this->c);
        $repo->upsertCreating($inst, $id, [
            'label' => $in['label'], 'username' => $username, 'plan_id' => $in['plan_id'],
            'marker' => $marker, 'hash' => $hash, 'on_hold' => $in['on_hold'],
        ]);

        // An earlier attempt for this id may already have reached the panel.
        if ($row !== null && $row['state'] !== 'failed') {
            $check = $up->getUser($username);
            if ($check->ok()) {
                return $this->claimExisting($id, $check->json() ?? [], $marker);
            }
            if ($check->status !== 404 && $check->status !== 403) {
                $this->fail($check, false);
            }
        }

        $this->c->idem()->saveProgress($rec, ['create' => 'sent']);
        $res = $up->createUser($this->createPayload($in, $username, $marker));

        if ($res->ok()) {
            $user = $res->json() ?? [];
            $repo->activate($inst, $id, self::str($user['created_at'] ?? null));
            if (!isset($user['status'])) {
                $user = $this->fetchUser((array)$repo->find($inst, $id));
            }
            return Response::json(201, ServiceMapper::map($this->c, (array)$repo->find($inst, $id), $user));
        }

        if ($res->status === 409) {
            $check = $up->getUser($username);
            if ($check->ok()) {
                return $this->claimExisting($id, $check->json() ?? [], $marker);
            }
            if ($check->status === 403) {
                $repo->fail($inst, $id);
                throw new ApiError(409, 'label_conflict', 'Label already used by another service');
            }
            if ($check->status === 404) {
                throw ApiError::pending(10);
            }
            $this->fail($check, false);
        }
        if (in_array($res->status, [400, 403, 422], true)) {
            $repo->fail($inst, $id);
        }
        $this->fail($res, true);
    }

    /** The username exists on the panel: it is ours only if the note carries our marker. */
    private function claimExisting(string $id, array $user, string $marker): Response
    {
        $repo = $this->c->repo();
        if (!str_contains((string)($user['note'] ?? ''), 'fx:' . $marker)) {
            $repo->fail($this->c->inst, $id);
            throw new ApiError(409, 'label_conflict', 'Label already used by another service');
        }
        $repo->activate($this->c->inst, $id, self::str($user['created_at'] ?? null));
        return Response::json(200, ServiceMapper::map($this->c, (array)$repo->find($this->c->inst, $id), $user));
    }

    private function createPayload(array $in, string $username, string $marker): array
    {
        $note = 'faoxima fx:' . $marker;
        if ($in['kind'] !== null) {
            $note .= ' kind:' . $in['kind'];
        }
        if ($in['reference'] !== null && $in['reference'] !== '') {
            $note .= ' ref:' . preg_replace('/[^A-Za-z0-9._:\-]/', '', $in['reference']);
        }
        $onHold = $in['on_hold'] !== null;
        $payload = [
            'username' => $username,
            'status' => $onHold ? 'on_hold' : 'active',
            'expire' => $onHold ? null : $in['expire'],
            'data_limit' => $in['quota'],
            'data_limit_reset_strategy' => 'no_reset',
            'note' => $note,
            // Required by the upstream panel even on WireGuard (ignored there).
            'proxies' => ['vless' => new \stdClass()],
            'inbounds' => new \stdClass(),
        ];
        if ($onHold) {
            $payload['on_hold_expire_duration'] = $in['on_hold'];
        }
        $deviceLimit = $in['device_limit'] ?? ($in['plan']['device_limit'] ?? null);
        if (is_int($deviceLimit) && $deviceLimit > 0) {
            $payload['device_limit'] = $deviceLimit;
        }
        if (!empty($in['plan']['wg_hosts']) && is_array($in['plan']['wg_hosts'])) {
            $payload['wg_hosts'] = array_values($in['plan']['wg_hosts']);
        }
        return $payload;
    }

    // -------------------------------------------------------------------- read

    public function read(string $id): Response
    {
        return Response::json(200, $this->readArray($id));
    }

    private function readArray(string $id): array
    {
        $row = $this->resolve($id);
        return ServiceMapper::map($this->c, $row, $this->fetchUser($row));
    }

    /**
     * Local mapping row for an id, reconciling an unfinished create.
     * Throws 404 only when the service really does not exist for this account.
     */
    public function resolve(string $id): array
    {
        $repo = $this->c->repo();
        $inst = $this->c->inst;
        $row = $repo->find($inst, $id);

        if ($row === null) {
            if (str_starts_with($id, 'upstream:')) {
                return $this->adoptById(substr($id, strlen('upstream:')));
            }
            throw ApiError::notFound();
        }
        if ($row['state'] === 'deleted' || $row['state'] === 'failed') {
            throw ApiError::notFound();
        }
        if ($row['state'] === 'creating') {
            $res = $this->c->upstream()->getUser((string)$row['upstream_username']);
            if ($res->ok()) {
                $user = $res->json() ?? [];
                if ($row['marker'] !== null && str_contains((string)($user['note'] ?? ''), 'fx:' . $row['marker'])) {
                    $repo->activate($inst, $id, self::str($user['created_at'] ?? null));
                    return (array)$repo->find($inst, $id);
                }
                throw ApiError::notFound();
            }
            if ($res->status === 404 || $res->status === 403) {
                throw ApiError::notFound();
            }
            $this->fail($res, false);
        }
        return $row;
    }

    /** Services created before the connector, addressed as "upstream:<username>". */
    private function adoptById(string $username): array
    {
        if (!$this->c->has('lookup')
            || !preg_match((string)$this->c->cfg->get('upstream.username_pattern', '/^[A-Za-z0-9_]{3,32}$/'), $username)) {
            throw ApiError::notFound();
        }
        if ($this->c->repo()->mappedAnywhere($username)) {
            throw ApiError::notFound(); // already mapped under a Faoxima id (here or in another installation)
        }
        $res = $this->c->upstream()->getUser($username);
        if ($res->status === 404 || $res->status === 403) {
            throw ApiError::notFound();
        }
        if (!$res->ok()) {
            $this->fail($res, false);
        }
        $user = $res->json() ?? [];
        return $this->c->repo()->adopt(
            $this->c->inst,
            'upstream:' . $username,
            $username,
            $this->c->defaultPlanId(),
            self::str($user['created_at'] ?? null)
        );
    }

    public function fetchUser(array $row): array
    {
        $user = $this->fetchUserOrNull($row);
        if ($user === null) {
            throw ApiError::notFound();
        }
        return $user;
    }

    private function fetchUserOrNull(array $row): ?array
    {
        $res = $this->c->upstream()->getUser((string)$row['upstream_username']);
        if ($res->status === 404 || $res->status === 403) {
            return null;
        }
        if (!$res->ok()) {
            $this->fail($res, false);
        }
        $user = $res->json() ?? [];
        return self::sameUser($row, $user) ? $user : null;
    }

    /** A user re-created on the panel under the same name is not our service. */
    public static function sameUser(array $row, array $user): bool
    {
        $stored = $row['upstream_created_at'] ?? null;
        $current = self::str($user['created_at'] ?? null);
        if ($stored === null || $current === null) {
            return true;
        }
        return Time::panelToZ($stored) === Time::panelToZ($current);
    }

    // ------------------------------------------------------------------ change

    public function change(Request $r, string $id): Response
    {
        $body = $r->json();
        $action = Validator::change($body, $this->c);
        $key = $r->idempotencyKey();

        $rec = $this->c->idem()->begin($this->c->inst, 'PATCH', '/services/' . $id, $key, Idempotency::bodyHash($body));
        if ($rec->replay) {
            return $rec->replayResponse();
        }
        return $this->guarded($rec, $id, fn (): Response => $this->doChange($id, $action, $rec));
    }

    private function doChange(string $id, array $act, IdemRecord $rec): Response
    {
        $inst = $this->c->inst;
        $repo = $this->c->repo();
        $idem = $this->c->idem();
        $up = $this->c->upstream();

        $row = $this->resolve($id);
        $plan = $row['plan_id'] !== null ? $this->c->plan((string)$row['plan_id']) : null;
        $needed = [$act['action']];
        if ($act['action'] === 'renew' && $act['reset_usage']) {
            $needed[] = 'reset_usage';
        }
        foreach ($needed as $cap) {
            if (!Context::planAllows($plan, $cap)) {
                throw ApiError::unsupportedAction($cap . ' is not supported on this plan');
            }
        }

        $user = $this->fetchUser($row);
        $username = (string)$row['upstream_username'];
        $status = (string)($user['status'] ?? '');

        switch ($act['action']) {
            case 'renew':
                // Two panel calls; each step is recorded before it is sent so a
                // retry resumes and never repeats a finished step.
                if ($act['reset_usage'] && empty($rec->progress['reset_done'])) {
                    $idem->saveProgress($rec, ['reset' => 'sent']);
                    $this->expect($up->resetUsage($username));
                    $idem->saveProgress($rec, ['reset_done' => true]);
                }
                $modify = [];
                if ($act['has_quota']) {
                    $modify['data_limit'] = $act['quota'] ?? 0; // 0 = unlimited on the upstream panel
                }
                if ($act['has_expire']) {
                    $modify['expire'] = $act['expire'] ?? 0;    // 0 = no expiry on the upstream panel
                }
                if ($act['enable']) {
                    if ($status === 'disabled') {
                        $modify['status'] = $row['status_before_disable'] === 'on_hold' ? 'on_hold' : 'active';
                    } elseif ($status === 'expired' || $status === 'limited') {
                        $modify['status'] = 'active';
                    }
                }
                $idem->saveProgress($rec, ['modify' => 'sent']);
                $this->expect($up->modifyUser($username, $modify));

                // Absolute targets: report success only after the panel shows them.
                $user = $this->fetchUser($row);
                if ($act['has_quota'] && ServiceMapper::positive($user['data_limit'] ?? null) !== $act['quota']) {
                    throw ApiError::upstream('Panel did not confirm the new quota', true);
                }
                if ($act['has_expire'] && ($user['status'] ?? '') !== 'on_hold'
                    && ServiceMapper::positive($user['expire'] ?? null) !== $act['expire']) {
                    throw ApiError::upstream('Panel did not confirm the new expiry', true);
                }
                if ($act['enable']) {
                    if (($user['status'] ?? '') === 'disabled') {
                        throw ApiError::upstream('Panel did not enable the service', true);
                    }
                    $repo->setStatusBeforeDisable($inst, $id, null);
                }
                break;

            case 'set_enabled':
                if ($act['enabled'] === false && $status !== 'disabled') {
                    $repo->setStatusBeforeDisable($inst, $id, $status !== '' ? $status : null);
                    $idem->saveProgress($rec, ['modify' => 'sent']);
                    $this->expect($up->modifyUser($username, ['status' => 'disabled']));
                    $user = $this->fetchUser($row);
                    if (($user['status'] ?? '') !== 'disabled') {
                        throw ApiError::upstream('Panel did not disable the service', true);
                    }
                } elseif ($act['enabled'] === true && $status === 'disabled') {
                    $target = $row['status_before_disable'] === 'on_hold' ? 'on_hold' : 'active';
                    $idem->saveProgress($rec, ['modify' => 'sent']);
                    $this->expect($up->modifyUser($username, ['status' => $target]));
                    $user = $this->fetchUser($row);
                    if (($user['status'] ?? '') === 'disabled') {
                        throw ApiError::upstream('Panel did not enable the service', true);
                    }
                    $repo->setStatusBeforeDisable($inst, $id, null);
                }
                break;

            case 'reset_usage':
                $idem->saveProgress($rec, ['reset' => 'sent']);
                $this->expect($up->resetUsage($username));
                $user = $this->fetchUser($row);
                break;

            case 'rotate_configs':
                // New WireGuard keys and subscription link; old files stop working.
                $idem->saveProgress($rec, ['revoke' => 'sent']);
                $this->expect($up->revokeSub($username));
                $user = $this->fetchUser($row);
                break;
        }

        $repo->touch($inst, $id);
        return Response::json(200, ServiceMapper::map($this->c, (array)$repo->find($inst, $id), $user));
    }

    // ------------------------------------------------------------------ delete

    public function delete(Request $r, string $id): Response
    {
        $key = $r->idempotencyKey();
        $rec = $this->c->idem()->begin($this->c->inst, 'DELETE', '/services/' . $id, $key, Idempotency::bodyHash(null));
        if ($rec->replay) {
            return $rec->replayResponse();
        }
        return $this->guarded($rec, $id, fn (): Response => $this->doDelete($id, $rec));
    }

    private function doDelete(string $id, IdemRecord $rec): Response
    {
        $inst = $this->c->inst;
        $repo = $this->c->repo();
        $up = $this->c->upstream();

        $row = $repo->find($inst, $id);
        if ($row === null || in_array($row['state'], ['deleted', 'failed'], true)) {
            $repo->tombstone($inst, $id);
            return Response::noContent();
        }

        $username = (string)$row['upstream_username'];
        $res = $up->getUser($username);
        if ($res->status === 404 || $res->status === 403) {
            $repo->tombstone($inst, $id);
            return Response::noContent();
        }
        if (!$res->ok()) {
            $this->fail($res, false);
        }
        $user = $res->json() ?? [];
        $ours = $row['state'] === 'creating'
            ? ($row['marker'] !== null && str_contains((string)($user['note'] ?? ''), 'fx:' . $row['marker']))
            : self::sameUser($row, $user);

        if ($ours) {
            $this->c->idem()->saveProgress($rec, ['delete' => 'sent']);
            $del = $up->deleteUser($username);
            if (!$del->ok() && $del->status !== 404) {
                $this->fail($del, true);
            }
        }
        $repo->tombstone($inst, $id);
        return Response::noContent();
    }

    // ----------------------------------------------------------------- helpers

    /**
     * Runs a write under the per-service lock and records its idempotent outcome.
     * Final results are stored and replayed; uncertain ones stay pending so the
     * next retry with the same key reconciles; untouched ones are forgotten.
     */
    private function guarded(IdemRecord $rec, string $id, callable $fn): Response
    {
        $idem = $this->c->idem();
        try {
            /** @var Response $response */
            $response = $this->c->withServiceLock($id, $fn);
        } catch (UpstreamException $e) {
            if ($e->maybeApplied) {
                $idem->markPending($rec);
                throw ApiError::pending();
            }
            $idem->abandon($rec);
            throw ApiError::upstream('Panel API did not respond');
        } catch (ApiError $e) {
            if ($e->isTransient()) {
                $e->uncertain ? $idem->markPending($rec) : $idem->abandon($rec);
            } else {
                $idem->finish($rec, Response::fromError($e));
            }
            throw $e;
        } catch (\Throwable $e) {
            $idem->markPending($rec);
            throw $e;
        }
        $idem->finish($rec, $response);
        return $response;
    }

    private function expect(UpstreamResponse $res): void
    {
        if (!$res->ok()) {
            $this->fail($res, true);
        }
    }

    /** Maps a panel error to a contract error without exposing the panel body. */
    public function fail(UpstreamResponse $res, bool $write): never
    {
        switch (true) {
            case $res->status === 429:
                throw ApiError::rateLimited($res->retryAfter(30));
            case $res->status === 404:
                throw ApiError::notFound();
            case $res->status === 403:
                throw new ApiError(403, 'forbidden', 'Panel refused this operation');
            case $res->status === 400 || $res->status === 422:
                throw ApiError::validation('Panel rejected the request parameters');
            case $res->status === 401:
                throw ApiError::upstream('Panel rejected the connector login');
        }
        Log::error('unexpected panel status', ['status' => $res->status]);
        throw ApiError::upstream('Panel API error', $write && $res->status >= 500);
    }

    private static function str(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? mb_substr($value, 0, 40) : null;
    }
}
