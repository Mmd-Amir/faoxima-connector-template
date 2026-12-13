<?php
declare(strict_types=1);

namespace Faoxima;

use Faoxima\Handlers\Configs;
use Faoxima\Handlers\Health;
use Faoxima\Handlers\Lookup;
use Faoxima\Handlers\Plans;
use Faoxima\Handlers\Services;

/** Front controller: HTTPS check, key authentication, rate limit, routing. */
final class App
{
    private const MAX_BODY = 65536;

    public function run(): void
    {
        $started = microtime(true);
        $method = (string)($_SERVER['REQUEST_METHOD'] ?? 'GET');
        $route = '-';
        $requestId = '-';
        $cfg = null;
        ignore_user_abort(true); // finish and record a write even if Faoxima disconnects

        try {
            $cfg = Config::load();
            Log::init((string)$cfg->get('log_file', FX_APP_DIR . '/logs/connector.log'));
            @set_time_limit(max(10, (int)$cfg->get('time_limit', 25)));
            $req = Request::fromGlobals((string)$cfg->get('base_path', '/faoxima/v1'), self::MAX_BODY);
            $requestId = $req->requestId;
            $route = $req->path;
            $response = $this->dispatch($cfg, $req);
        } catch (ApiError $e) {
            $response = Response::fromError($e);
        } catch (UpstreamException $e) {
            $response = Response::fromError(ApiError::upstream('Panel API did not respond'));
        } catch (\PDOException $e) {
            Log::error('database error', ['sqlstate' => $e->getCode()]);
            $response = Response::fromError(new ApiError(503, 'internal_error', 'Connector database unavailable', 30));
        } catch (\Throwable $e) {
            Log::error('unhandled error', [
                'type' => get_class($e),
                'at' => basename($e->getFile()) . ':' . $e->getLine(),
            ]);
            $response = Response::fromError(new ApiError(500, 'internal_error', 'Internal error'));
        }

        $response->send();
        Log::info('request', [
            'rid' => $requestId,
            'method' => $method,
            'path' => mb_substr($route, 0, 120),
            'status' => $response->status,
            'code' => $response->body['error']['code'] ?? '',
            'ms' => (int)round((microtime(true) - $started) * 1000),
        ]);

        if (function_exists('fastcgi_finish_request')) {
            fastcgi_finish_request();
        }
        // Occasional housekeeping, in addition to the optional bin/cleanup.php cron.
        if ($cfg !== null && random_int(1, 200) === 1) {
            try {
                $db = new Db((array)$cfg->get('db', []));
                (new Idempotency($db, 604800))->cleanup();
                (new RateLimiter($db))->cleanup();
            } catch (\Throwable) {
            }
        }
    }

    private function dispatch(Config $cfg, Request $req): Response
    {
        if (!$req->isHttps((bool)$cfg->get('trust_proxy_https', false))) {
            throw new ApiError(403, 'forbidden', 'HTTPS is required');
        }

        $db = new Db((array)$cfg->get('db', []));
        $limiter = new RateLimiter($db);
        $auth = (new Auth($db, $limiter, max(1, (int)$cfg->get('auth_failures_per_minute', 30))))->authenticate($req);
        $limiter->hit('key:' . $auth['key_id'], max(1, (int)$cfg->get('rate_limit_per_minute', 120)));

        $ctx = new Context($cfg, $db, $auth['installation_id']);
        $services = new Services($ctx);
        $segments = $req->path === '/' ? [] : array_map('rawurldecode', explode('/', ltrim($req->path, '/')));
        $method = $req->method;

        if ($segments === ['health']) {
            self::allow($method, 'GET');
            return (new Health($ctx))->handle();
        }
        if ($segments === ['plans']) {
            self::allow($method, 'GET');
            return (new Plans($ctx))->handle();
        }
        if ($segments === ['services']) {
            self::allow($method, 'GET');
            return (new Lookup($ctx, $services))->handle($req);
        }
        if (count($segments) === 2 && $segments[0] === 'services') {
            $id = Validator::serviceId($segments[1]);
            return match ($method) {
                'PUT' => $services->create($req, $id),
                'GET' => $services->read($id),
                'PATCH' => $services->change($req, $id),
                'DELETE' => $services->delete($req, $id),
                default => throw new ApiError(405, 'unsupported_capability', 'Method not allowed'),
            };
        }
        if (count($segments) === 3 && $segments[0] === 'services' && $segments[2] === 'configs') {
            self::allow($method, 'GET');
            return (new Configs($ctx, $services))->handle(Validator::serviceId($segments[1]));
        }
        throw new ApiError(404, 'unsupported_capability', 'Unknown route');
    }

    private static function allow(string $method, string $allowed): void
    {
        if ($method !== $allowed) {
            throw new ApiError(405, 'unsupported_capability', 'Method not allowed');
        }
    }
}
