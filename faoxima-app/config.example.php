<?php
/*
 * Faoxima connector for the upstream panel: example configuration.
 *
 * Copy this file to config.php in the same private directory (outside the web
 * root), fill in the placeholders and set its permissions to 600.
 * Never upload config.php into public_html.
 */
declare(strict_types=1);

return [
    // URL path of the API, as Faoxima calls it. For
    // https://connector.example.com/faoxima/v1 this is '/faoxima/v1'.
    'base_path' => '/faoxima/v1',

    // Only set true when TLS ends at a reverse proxy that sets X-Forwarded-Proto.
    // On normal cPanel hosting leave it false.
    'trust_proxy_https' => false,

    // MySQL database created in cPanel > MySQL Databases.
    'db' => [
        'dsn'      => 'mysql:host=localhost;dbname=CPANELUSER_faoxima;charset=utf8mb4',
        'user'     => 'CPANELUSER_fxconn',
        'password' => 'CHANGE_ME_DB_PASSWORD',
    ],

    // Random secret (64 hex characters) that encrypts the cached panel token.
    // Generate: php -r "echo bin2hex(random_bytes(32)), PHP_EOL;"
    'app_secret' => 'CHANGE_ME_64_HEX_CHARACTERS',

    // the upstream panel reseller panel (WireGuard core). The base URL is pinned here and
    // never taken from a request. TLS certificates are always verified.
    'upstream' => [
        'base_url'        => 'https://PANEL.EXAMPLE.COM',
        // Public address used to complete a relative subscription_url
        // (null = base_url).
        'public_url'      => null,
        'username'        => 'RESELLER_USERNAME',
        // Use an app password from Dashboard > Settings > Login security,
        // so two-step login and password changes do not break the connector.
        'password'        => 'CHANGE_ME_APP_PASSWORD',
        // Optional CA bundle path if the host's default bundle is outdated.
        'ca_file'         => null,
        'connect_timeout' => 5,
        'timeout'         => 12,
        'expected_core'   => 'wireguard',
        // Accepted upstream usernames. A label outside the pattern gets a stable generated name.
        'username_pattern' => '/^[A-Za-z0-9_]{3,32}$/',
        'max_label_length' => 32,
    ],

    'panel' => [
        'name'    => 'WireGuard Reference',
        'version' => null, // null = read from GET /api/system when available
    ],

    // Optional capabilities. Set one to false to stop declaring it in /health.
    // ip_limit is not available for the upstream panel resellers.
    'capabilities' => [
        'set_enabled'    => true,
        'reset_usage'    => true,
        'rotate_configs' => true,
        'plans'          => true,
        'lookup'         => true,
        'on_hold'        => true,
        'device_limit'   => true,
    ],

    'configs' => [
        // Also return the panel subscription page as a "subscription" entry.
        'include_subscription' => true,
        // At most this many location files (Faoxima accepts 32 entries in total).
        'max_files' => 31,
    ],

    // Faoxima plan_id => what the connector creates on the panel.
    // Quota and expiry always come from Faoxima; a plan only picks locations.
    //   wg_hosts:      null = every location your tariff sells, or a list of
    //                  location ids from GET /api/wg/available (see bin/upstream-login.php).
    //   device_limit:  default concurrent devices when Faoxima sends none (null = panel default).
    //   on_hold:       false to refuse "start on first connection" for this plan.
    //   capabilities:  optional list that narrows the capabilities for this plan.
    'plans' => [
        'wireguard' => [
            'name'         => 'WireGuard',
            'wg_hosts'     => null,
            'device_limit' => null,
            'on_hold'      => true,
        ],
        // 'wireguard-de' => ['name' => 'WireGuard Germany', 'wg_hosts' => [1]],
    ],

    'rate_limit_per_minute'        => 120,
    'auth_failures_per_minute'     => 30,
    'idempotency_retention_seconds' => 1209600, // 14 days (minimum 7 days)

    // Private log file (no keys, tokens, configs or panel bodies are written).
    'log_file' => __DIR__ . '/logs/connector.log',
];
