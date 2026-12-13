<?php
declare(strict_types=1);

namespace Faoxima\Handlers;

use Faoxima\ApiError;
use Faoxima\Context;
use Faoxima\Log;
use Faoxima\Response;
use Faoxima\ServiceMapper;
use Faoxima\UpstreamException;
use Faoxima\WgConfig;

/**
 * GET /services/{id}/configs
 * One validated .conf file per WireGuard location (stable id "wg-<location id>",
 * stable file name and content until rotate_configs) plus the subscription page.
 */
final class Configs
{
    private const MAX_FILE_BYTES = 1048576;

    public function __construct(private Context $c, private Services $services)
    {
    }

    public function handle(string $id): Response
    {
        $row = $this->services->resolve($id);
        $user = $this->services->fetchUser($row);
        $username = (string)$row['upstream_username'];
        $up = $this->c->upstream();

        $res = $up->wgConfigs($username);
        if ($res->status === 503) {
            throw new ApiError(503, 'config_pending', 'Configuration is being generated', $res->retryAfter(15));
        }
        if ($res->status === 404 || $res->status === 403) {
            throw ApiError::notFound();
        }
        if ($res->status === 400) {
            Log::error('panel answered 400 to a WireGuard config request: check that the panel core is wireguard');
            throw new ApiError(500, 'internal_error', 'Panel core does not match the connector');
        }
        if (!$res->ok()) {
            $this->services->fail($res, false);
        }

        $endpoints = ($res->json() ?? [])['endpoints'] ?? [];
        $selectedHosts = $this->c->samplePlanHosts($row);
        $hasUnverifiedEndpoint = !is_array($endpoints);
        $maxFiles = max(1, min(31, (int)$this->c->cfg->get('configs.max_files', 31)));
        $paths = [];
        $names = [];
        foreach (is_array($endpoints) ? $endpoints : [] as $endpoint) {
            $hostId = is_array($endpoint) ? ServiceMapper::int($endpoint['id'] ?? null) : null;
            if ($hostId === null || $hostId < 0 || ($selectedHosts !== null && !in_array($hostId, $selectedHosts, true))) {
                $hasUnverifiedEndpoint = true;
                continue;
            }
            if (isset($paths[$hostId]) || count($paths) >= $maxFiles) {
                continue;
            }
            // Bind the file request to the resolved account and location.
            $paths[$hostId] = '/api/wg/user/' . rawurlencode($username) . '/config?host=' . $hostId;
            $names[$hostId] = is_string($endpoint['name'] ?? null) ? $endpoint['name'] : '';
        }

        $files = [];
        $pending = false;
        $failures = 0;
        $results = $paths !== [] ? $up->fetchMany($paths) : [];
        $order = 1;
        foreach ($paths as $hostId => $path) {
            $result = $results[$hostId] ?? null;
            if ($result === null || $result instanceof UpstreamException) {
                $failures++;
                continue;
            }
            if ($result->status === 503) {
                $pending = true;
                continue;
            }
            if (!$result->ok()) {
                Log::info('location file skipped', ['host' => $hostId, 'status' => $result->status]);
                continue;
            }
            $conf = WgConfig::normalize($result->body);
            $protocol = WgConfig::protocol($conf);
            if ($protocol === null || strlen($conf) > self::MAX_FILE_BYTES) {
                Log::error('incomplete WireGuard file omitted', ['host' => $hostId]);
                continue;
            }
            $files[] = [
                'id' => 'wg-' . $hostId,
                'kind' => 'file',
                'name' => WgConfig::displayName($names[$hostId], $hostId),
                'protocol' => $protocol,
                'filename' => WgConfig::filename($names[$hostId], $hostId),
                'encoding' => 'utf-8',
                'content' => $conf,
                'sha256' => hash('sha256', $conf),
                'order' => $order++,
            ];
        }

        if ($selectedHosts !== null && ($selectedHosts === [] || count($files) !== count($selectedHosts))) {
            throw new ApiError(503, 'config_pending', 'Selected WireGuard files are not ready', 15);
        }

        if ($files === [] && $paths !== []) {
            if ($failures === count($paths)) {
                throw ApiError::upstream('Panel API did not respond');
            }
            throw new ApiError(503, 'config_pending', 'Configuration is being generated', 15);
        }

        $configs = [];
        $rawUrl = $user['subscription_url'] ?? null;
        $url = ServiceMapper::absoluteUrl($this->c, is_string($rawUrl) ? trim($rawUrl) : $rawUrl);
        $subscriptionIssue = match (true) {
            !(bool)$this->c->cfg->get('configs.include_subscription', true) => 'disabled_in_settings',
            $selectedHosts !== null && !(bool)$this->c->cfg->get('configs.include_sample_subscription', false) => 'sample_disabled_in_settings',
            $selectedHosts !== null && $hasUnverifiedEndpoint => 'sample_locations_mismatch',
            $rawUrl === null || (is_string($rawUrl) && trim($rawUrl) === '') => 'panel_link_missing',
            $url === null || ($selectedHosts !== null && !str_starts_with(strtolower($url), 'https://')) => 'panel_link_invalid',
            default => null,
        };
        if ($subscriptionIssue === null) {
            $configs[] = ['id' => 'sub', 'kind' => 'subscription', 'name' => 'Subscription', 'url' => $url, 'order' => 0];
        } else {
            Log::info('subscription link omitted', ['service' => $id, 'reason' => $subscriptionIssue]);
        }
        array_push($configs, ...$files);

        $fingerprint = array_map(
            static fn (array $e): string => $e['id'] . ':' . ($e['sha256'] ?? hash('sha256', (string)($e['url'] ?? ''))),
            $configs
        );
        $body = ['revision' => substr(hash('sha256', implode('|', $fingerprint)), 0, 16), 'configs' => $configs];
        if ($pending) {
            Log::info('some locations are not ready yet', ['service' => $id]);
        }
        return Response::json(200, $body, ['Cache-Control' => 'no-store']);
    }
}
