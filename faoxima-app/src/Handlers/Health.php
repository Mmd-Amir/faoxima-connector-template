<?php
declare(strict_types=1);

namespace Faoxima\Handlers;

use Faoxima\ApiError;
use Faoxima\Context;
use Faoxima\Response;
use Faoxima\UpstreamException;

/**
 * GET /health: never creates, changes or deletes anything (it does not even
 * log in to the panel, since every panel login is recorded as a device).
 */
final class Health
{
    public function __construct(private Context $c)
    {
    }

    public function handle(): Response
    {
        $status = 'ok';
        $upstream = ['reachable' => false];
        $panel = ['name' => mb_substr((string)$this->c->cfg->get('panel.name', 'WireGuard Reference'), 0, 60)];
        $version = $this->c->cfg->get('panel.version');

        $started = microtime(true);
        try {
            $up = $this->c->upstream();
            if ($up->cachedToken() === null) {
                $up->probe();
                $upstream['reachable'] = true;
                $upstream['latency_ms'] = self::ms($started);
                $status = 'degraded';
                $upstream['message'] = 'Panel login not verified yet; run bin/upstream-login.php';
            } else {
                $res = $up->admin(false);
                $upstream['reachable'] = true;
                $upstream['latency_ms'] = self::ms($started);
                if ($res->ok()) {
                    $core = ($res->json() ?? [])['core'] ?? null;
                    $expected = (string)$this->c->cfg->get('upstream.expected_core', 'wireguard');
                    if ($core !== $expected) {
                        $status = 'degraded';
                        $upstream['message'] = 'Panel core is ' . (is_string($core) ? mb_substr($core, 0, 20) : 'unknown')
                            . ', expected ' . $expected;
                    }
                    if ($version === null) {
                        $system = $up->call('GET', '/api/system', null, [], false);
                        if ($system->ok()) {
                            $version = self::versionFrom($system->json() ?? []);
                        }
                    }
                } elseif ($res->status === 401) {
                    $status = 'degraded';
                    $upstream['message'] = 'Panel rejected the stored login; run bin/upstream-login.php';
                } else {
                    $status = 'degraded';
                    $upstream['message'] = 'Panel API answered HTTP ' . $res->status;
                }
            }
        } catch (UpstreamException $e) {
            $status = 'degraded';
            $upstream = ['reachable' => false, 'message' => $e->getMessage()];
        } catch (ApiError $e) {
            $status = 'degraded';
            $upstream['message'] = mb_substr($e->getMessage(), 0, 160);
        } catch (\RuntimeException $e) {
            $status = 'degraded';
            $upstream = ['reachable' => false, 'message' => 'Connector panel settings are incomplete'];
        }

        if (is_string($version) && $version !== '') {
            $panel['version'] = mb_substr($version, 0, 60);
        }
        $includeSub = (bool)$this->c->cfg->get('configs.include_subscription', true);
        $maxFiles = max(1, min(31, (int)$this->c->cfg->get('configs.max_files', 31)));

        return Response::json(200, [
            'version' => '1',
            'status' => $status,
            'upstream' => $upstream,
            'panel' => $panel,
            'capabilities' => $this->c->capabilities(),
            'config_kinds' => $includeSub ? ['file', 'subscription'] : ['file'],
            'limits' => [
                'max_file_bytes' => 1048576,
                'max_configs' => min(32, $maxFiles + ($includeSub ? 1 : 0)),
                'rate_limit_per_minute' => max(1, (int)$this->c->cfg->get('rate_limit_per_minute', 120)),
                'idempotency_retention_seconds' => max(604800, (int)$this->c->cfg->get('idempotency_retention_seconds', 1209600)),
                'max_label_length' => max(16, (int)$this->c->cfg->get('upstream.max_label_length', 32)),
            ],
        ]);
    }

    private static function ms(float $started): int
    {
        return max(0, (int)round((microtime(true) - $started) * 1000));
    }

    private static function versionFrom(array $system): ?string
    {
        foreach (['version', 'panel_version', 'app_version'] as $key) {
            if (isset($system[$key]) && is_scalar($system[$key]) && (string)$system[$key] !== '') {
                return (string)$system[$key];
            }
        }
        return null;
    }
}
