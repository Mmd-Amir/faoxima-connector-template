<?php
/*
 * Housekeeping (CLI only): removes expired idempotency records and old rate
 * limit counters. Service mappings and tombstones are never removed.
 * Suggested cron (daily): php /home/CPANELUSER/faoxima-app/bin/cleanup.php
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require dirname(__DIR__) . '/bootstrap.php';

use Faoxima\Config;
use Faoxima\Db;
use Faoxima\Idempotency;
use Faoxima\RateLimiter;

$cfg = Config::load();
$db = new Db((array)$cfg->get('db', []));
$removed = (new Idempotency($db, 604800))->cleanup();
(new RateLimiter($db))->cleanup();
echo "Removed $removed expired idempotency records.\n";
