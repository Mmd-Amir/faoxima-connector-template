<?php
declare(strict_types=1);

namespace Faoxima\Setup;

/**
 * Writes config.php as a plain data literal (var_export), atomically, mode 600.
 * Form values are only ever stored as data, never evaluated as PHP.
 */
final class ConfigWriter
{
    public static function load(string $appDir): ?array
    {
        $file = $appDir . '/config.php';
        if (!is_file($file)) {
            return null;
        }
        $data = (static fn (string $f): mixed => require $f)($file);
        return is_array($data) ? $data : null;
    }

    public static function defaults(string $appDir): array
    {
        $data = (static fn (string $f): mixed => require $f)($appDir . '/config.example.php');
        return is_array($data) ? $data : [];
    }

    public static function save(string $appDir, array $config): void
    {
        $file = $appDir . '/config.php';
        $code = "<?php\n"
            . "// Faoxima connector configuration, written by the setup wizard on " . gmdate('Y-m-d H:i') . " UTC.\n"
            . "// PRIVATE: contains database and panel credentials. Keep outside the web root (mode 600).\n"
            . "return " . var_export($config, true) . ";\n";
        $tmp = $file . '.tmp-' . bin2hex(random_bytes(4));
        if (file_put_contents($tmp, $code, LOCK_EX) === false) {
            throw new \RuntimeException('config.php could not be written');
        }
        @chmod($tmp, 0600);
        if (!rename($tmp, $file)) {
            @unlink($tmp);
            throw new \RuntimeException('config.php could not be written');
        }
        if (function_exists('opcache_invalidate')) {
            @opcache_invalidate($file, true);
        }
    }
}
