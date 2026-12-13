<?php
declare(strict_types=1);

namespace Faoxima;

/**
 * Reference WireGuard provider API client.
 *  - base URL pinned in config, HTTPS only, certificate and host name verified
 *  - redirects are never followed
 *  - token cached encrypted in MySQL; one re-login on 401
 */
final class UpstreamClient
{
    private const ACCOUNT = 'default';
    private const MAX_BODY = 4194304;

    private string $base;
    private bool $allowHttp;
    private ?string $token = null;
    private bool $tokenLoaded = false;

    /** @param array<string,mixed> $cfg */
    public function __construct(private array $cfg, private Db $db, private Crypto $crypto)
    {
        $base = rtrim((string)($cfg['base_url'] ?? ''), '/');
        $this->allowHttp = (bool)($cfg['allow_http_for_testing'] ?? false);
        $scheme = strtolower((string)parse_url($base, PHP_URL_SCHEME));
        $host = parse_url($base, PHP_URL_HOST);
        if (!is_string($host) || $host === '' || str_contains($base, 'PANEL.EXAMPLE.COM')
            || !($scheme === 'https' || ($this->allowHttp && $scheme === 'http'))) {
            throw new \RuntimeException('upstream.base_url must be the https:// address of the panel');
        }
        $this->base = $base;
    }

    public function publicUrl(): string
    {
        $url = (string)($this->cfg['public_url'] ?? '');
        return rtrim($url !== '' ? $url : $this->base, '/');
    }

    // ---- the upstream panel operations -------------------------------------------------

    public function admin(bool $relogin = true): UpstreamResponse
    {
        return $this->call('GET', '/api/admin', null, [], $relogin);
    }

    public function getUser(string $username): UpstreamResponse
    {
        return $this->call('GET', '/api/user/' . rawurlencode($username));
    }

    public function createUser(array $body): UpstreamResponse
    {
        return $this->call('POST', '/api/user', $body);
    }

    public function modifyUser(string $username, array $body): UpstreamResponse
    {
        return $this->call('PUT', '/api/user/' . rawurlencode($username), $body);
    }

    public function deleteUser(string $username): UpstreamResponse
    {
        return $this->call('DELETE', '/api/user/' . rawurlencode($username));
    }

    public function resetUsage(string $username): UpstreamResponse
    {
        return $this->call('POST', '/api/user/' . rawurlencode($username) . '/reset');
    }

    public function revokeSub(string $username): UpstreamResponse
    {
        return $this->call('POST', '/api/user/' . rawurlencode($username) . '/revoke_sub');
    }

    public function listUsers(array $query): UpstreamResponse
    {
        return $this->call('GET', '/api/users', null, $query);
    }

    public function wgConfigs(string $username): UpstreamResponse
    {
        return $this->call('GET', '/api/wg/user/' . rawurlencode($username) . '/configs');
    }

    /** Unauthenticated reachability probe (any HTTP answer means reachable). */
    public function probe(): UpstreamResponse
    {
        return $this->exec('GET', '/api/system', null, [], null, null, false);
    }

    // ---- token handling --------------------------------------------------------

    public function cachedToken(): ?string
    {
        if (!$this->tokenLoaded) {
            $this->tokenLoaded = true;
            $row = $this->db->one('SELECT token_enc FROM fx_upstream_token WHERE account = ?', [self::ACCOUNT]);
            if ($row !== null) {
                $token = $this->crypto->decrypt((string)$row['token_enc']);
                if ($token !== null && $token !== '') {
                    $this->token = $token;
                }
            }
        }
        return $this->token;
    }

    private function token(): string
    {
        $token = $this->cachedToken();
        if ($token === null) {
            $this->login();
            $token = (string)$this->token;
        }
        return $token;
    }

    public function login(): void
    {
        $form = http_build_query([
            'username' => (string)($this->cfg['username'] ?? ''),
            'password' => (string)($this->cfg['password'] ?? ''),
        ]);
        $res = $this->exec('POST', '/api/admin/token', null, [], null, $form, false);
        if ($res->status === 429) {
            throw ApiError::rateLimited($res->retryAfter(60));
        }
        $token = $res->ok() ? (($res->json() ?? [])['access_token'] ?? null) : null;
        if (!is_string($token) || $token === '') {
            $twoFactor = $res->headers['x-two-factor'] ?? '';
            Log::error('panel login failed', ['status' => $res->status, 'two_factor' => $twoFactor]);
            $reason = match (true) {
                $twoFactor !== '' => 'two-step login is on, use an app password',
                $res->status === 401 || $res->status === 403 => 'wrong username or password',
                default => 'HTTP ' . $res->status,
            };
            throw ApiError::upstream('Panel login failed: ' . $reason);
        }
        $this->token = $token;
        $this->tokenLoaded = true;
        $this->db->run(
            'INSERT INTO fx_upstream_token (account, token_enc, updated_at) VALUES (?, ?, ?)
             ON DUPLICATE KEY UPDATE token_enc = VALUES(token_enc), updated_at = VALUES(updated_at)',
            [self::ACCOUNT, $this->crypto->encrypt($token), time()]
        );
    }

    // ---- HTTP ------------------------------------------------------------------

    public function call(string $method, string $path, ?array $json = null, array $query = [], bool $relogin = true): UpstreamResponse
    {
        $res = $this->exec($method, $path, $json, $query, $this->token(), null, true);
        if ($res->status === 401 && $relogin) {
            // A 401 means the panel refused the request, so repeating it is safe.
            $this->login();
            $res = $this->exec($method, $path, $json, $query, $this->token, null, true);
        }
        return $res;
    }

    /**
     * Parallel GETs (per-location WireGuard files).
     * @param array<int|string,string> $paths
     * @return array<int|string, UpstreamResponse|UpstreamException>
     */
    public function fetchMany(array $paths, int $concurrency = 6): array
    {
        $out = [];
        $token = $this->token();
        foreach (array_chunk($paths, max(1, $concurrency), true) as $chunk) {
            $mh = curl_multi_init();
            $handles = [];
            foreach ($chunk as $key => $path) {
                [$ch, $hold] = $this->prepare('GET', $path, null, [], $token, null);
                $handles[$key] = [$ch, $hold];
                curl_multi_add_handle($mh, $ch);
            }
            do {
                $status = curl_multi_exec($mh, $running);
                if ($running > 0) {
                    curl_multi_select($mh, 1.0);
                }
            } while ($running > 0 && $status === CURLM_OK);

            $codes = [];
            while (($info = curl_multi_info_read($mh)) !== false) {
                $codes[spl_object_id($info['handle'])] = (int)$info['result'];
            }
            foreach ($handles as $key => [$ch, $hold]) {
                $errno = $codes[spl_object_id($ch)] ?? 0;
                $body = curl_multi_getcontent($ch);
                try {
                    $out[$key] = $this->finish($ch, $hold, $errno, $body, 'GET', false);
                } catch (UpstreamException $e) {
                    $out[$key] = $e;
                }
                curl_multi_remove_handle($mh, $ch);
            }
            curl_multi_close($mh);
        }
        // Token revoked meanwhile: log in once and repeat the refused ones.
        foreach ($out as $key => $res) {
            if ($res instanceof UpstreamResponse && $res->status === 401) {
                try {
                    $out[$key] = $this->call('GET', $paths[$key]);
                } catch (UpstreamException $e) {
                    $out[$key] = $e;
                }
            }
        }
        return $out;
    }

    private function exec(string $method, string $path, ?array $json, array $query, ?string $token, ?string $form, bool $isWrite): UpstreamResponse
    {
        [$ch, $hold] = $this->prepare($method, $path, $json, $query, $token, $form);
        $body = curl_exec($ch);
        return $this->finish($ch, $hold, curl_errno($ch), is_string($body) ? $body : null, $method, $isWrite);
    }

    /** @return array{0:\CurlHandle, 1:\ArrayObject} */
    private function prepare(string $method, string $path, ?array $json, array $query, ?string $token, ?string $form): array
    {
        if (!str_starts_with($path, '/api/') || str_contains($path, '..') || preg_match('/[\s#\\\\]/', $path)) {
            throw new \InvalidArgumentException('invalid panel path');
        }
        $url = $this->base . $path;
        if ($query !== []) {
            $url .= (str_contains($path, '?') ? '&' : '?') . http_build_query($query);
        }

        $headers = ['Accept: application/json', 'Expect:'];
        $payload = null;
        if ($form !== null) {
            $headers[] = 'Content-Type: application/x-www-form-urlencoded';
            $payload = $form;
        } elseif ($json !== null) {
            $headers[] = 'Content-Type: application/json';
            $payload = Response::encode($json);
        } elseif (in_array($method, ['POST', 'PUT', 'PATCH'], true)) {
            $payload = '';
        }
        if ($token !== null) {
            $headers[] = 'Authorization: Bearer ' . $token;
        }

        $hold = new \ArrayObject();
        $protocols = $this->allowHttp ? (CURLPROTO_HTTPS | CURLPROTO_HTTP) : CURLPROTO_HTTPS;
        $ch = curl_init($url);
        $options = [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HEADER => false,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS => $protocols,
            CURLOPT_REDIR_PROTOCOLS => $protocols,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_CONNECTTIMEOUT => max(1, (int)($this->cfg['connect_timeout'] ?? 5)),
            CURLOPT_TIMEOUT => max(2, (int)($this->cfg['timeout'] ?? 12)),
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_USERAGENT => 'Faoxima-Connector-Reference/1.0',
            CURLOPT_MAXFILESIZE => self::MAX_BODY,
            CURLOPT_HEADERFUNCTION => static function ($handle, string $line) use ($hold): int {
                $pos = strpos($line, ':');
                if ($pos !== false) {
                    $hold[strtolower(trim(substr($line, 0, $pos)))] = trim(substr($line, $pos + 1));
                }
                return strlen($line);
            },
        ];
        if (!empty($this->cfg['ca_file'])) {
            $options[CURLOPT_CAINFO] = (string)$this->cfg['ca_file'];
        }
        if ($payload !== null) {
            $options[CURLOPT_POSTFIELDS] = $payload;
        }
        curl_setopt_array($ch, $options);
        return [$ch, $hold];
    }

    private function finish(\CurlHandle $ch, \ArrayObject $hold, int $errno, ?string $body, string $method, bool $isWrite): UpstreamResponse
    {
        if ($errno !== 0 || $body === null) {
            // Errors before the request left this host cannot have changed anything.
            $notSent = in_array($errno, [1, 3, 5, 6, 7, 35, 51, 53, 58, 59, 60, 77, 83, 90, 91], true)
                || (float)curl_getinfo($ch, CURLINFO_PRETRANSFER_TIME) <= 0.0;
            Log::error('panel request failed', ['curl' => $errno, 'method' => $method]);
            throw new UpstreamException(
                $errno === 28 ? 'Panel API timeout' : 'Panel API connection failed',
                $isWrite && $method !== 'GET' && !$notSent
            );
        }
        $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        if (strlen($body) > self::MAX_BODY) {
            throw new UpstreamException('Panel response too large', $isWrite && $method !== 'GET');
        }
        return new UpstreamResponse($status, $body, $hold->getArrayCopy());
    }
}
