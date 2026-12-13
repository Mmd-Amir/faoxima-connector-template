<?php
/*
 * Faoxima connector for the upstream panel: bootstrap (private, outside the web root).
 */
declare(strict_types=1);

if (PHP_VERSION_ID < 80100) {
    http_response_code(500);
    exit;
}

ini_set('display_errors', '0');
ini_set('display_startup_errors', '0');
ini_set('log_errors', '1');
ini_set('error_log', __DIR__ . '/logs/php-error.log');
ini_set('expose_php', '0');
error_reporting(E_ALL);
date_default_timezone_set('UTC');

const FX_APP_DIR = __DIR__;

spl_autoload_register(static function (string $class): void {
    $prefix = 'Faoxima\\';
    if (strncmp($class, $prefix, strlen($prefix)) !== 0) {
        return;
    }
    $relative = str_replace('\\', '/', substr($class, strlen($prefix)));
    $file = __DIR__ . '/src/' . $relative . '.php';
    if (is_file($file)) {
        require $file;
    }
});
