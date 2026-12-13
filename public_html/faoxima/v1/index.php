<?php
/*
 * Faoxima connector for the upstream panel: public front controller.
 * The only PHP file inside the web root. Everything else lives in the private
 * application directory, which must NOT be inside public_html.
 */
declare(strict_types=1);

ini_set('display_errors', '0');

// Default layout on cPanel:
//   /home/CPANELUSER/public_html/faoxima/v1/index.php   (this file)
//   /home/CPANELUSER/faoxima-app/                   (private application)
// If the domain's document root is deeper (for example
// /home/CPANELUSER/public_html/connector), adjust the path below so it still
// points to the private directory outside every web root.
$appDir = dirname(__DIR__, 3) . '/faoxima-app';

if (!is_file($appDir . '/bootstrap.php')) {
    http_response_code(503);
    header('Content-Type: application/json');
    header('Cache-Control: no-store');
    echo '{"error":{"code":"internal_error","message":"Connector is not installed correctly"}}';
    exit;
}

require $appDir . '/bootstrap.php';
(new Faoxima\App())->run();
