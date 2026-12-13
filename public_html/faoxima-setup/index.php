<?php
/*
 * Faoxima connector: web installer entry (for hosts without Terminal).
 * Open https://<your domain>/faoxima-setup/ in a browser.
 * The installer itself lives in the private faoxima-app directory.
 * Delete this folder (or lock the installer) when you are done.
 */
declare(strict_types=1);

ini_set('display_errors', '0');
header('Cache-Control: no-store');
header('X-Robots-Tag: noindex, nofollow');

$candidates = [
    dirname(__DIR__, 2) . '/faoxima-app',   // /home/USER/public_html/faoxima-setup -> /home/USER/faoxima-app
    dirname(__DIR__, 3) . '/faoxima-app',   // document root one level deeper
];
$home = getenv('HOME');
if (is_string($home) && $home !== '') {
    $candidates[] = rtrim($home, '/') . '/faoxima-app';
}

$appDir = null;
foreach ($candidates as $candidate) {
    if (is_file($candidate . '/bootstrap.php') && is_file($candidate . '/src/Setup/Installer.php')) {
        $appDir = str_replace('\\', '/', (string)realpath($candidate));
        break;
    }
}

if ($appDir === null) {
    http_response_code(500);
    header('Content-Type: text/html; charset=utf-8');
    echo '<!doctype html><html lang="fa" dir="rtl"><head><meta charset="utf-8"><title>faoxima-app پیدا نشد</title>'
        . '<meta name="viewport" content="width=device-width,initial-scale=1">'
        . '<link rel="stylesheet" href="../faoxima-ui/interface.css?v=2"></head><body><main class="card narrow">'
        . '<h1>پوشهٔ خصوصی faoxima-app پیدا نشد</h1>'
        . '<p>پوشهٔ <code>faoxima-app</code> را در File Manager کنار <code>public_html</code> آپلود کنید، یعنی در '
        . '<code>/home/USER/faoxima-app</code> (نه داخل public_html). بعد این صفحه را دوباره باز کنید.</p></main></body></html>';
    exit;
}

require $appDir . '/bootstrap.php';
(new Faoxima\Setup\Installer($appDir, str_replace('\\', '/', __DIR__)))->run();
