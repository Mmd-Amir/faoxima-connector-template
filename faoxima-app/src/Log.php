<?php
declare(strict_types=1);

namespace Faoxima;

/**
 * Minimal private log. Callers pass only safe values: never the Authorization
 * header, keys, tokens, passwords, configuration contents or panel bodies.
 */
final class Log
{
    private static ?string $file = null;

    public static function init(?string $file): void
    {
        self::$file = $file;
    }

    public static function info(string $message, array $context = []): void
    {
        self::write('INFO', $message, $context);
    }

    public static function error(string $message, array $context = []): void
    {
        self::write('ERROR', $message, $context);
    }

    private static function write(string $level, string $message, array $context): void
    {
        if (self::$file === null || self::$file === '') {
            return;
        }
        $dir = dirname(self::$file);
        if (!is_dir($dir)) {
            @mkdir($dir, 0750, true);
        }
        $parts = [];
        foreach ($context as $key => $value) {
            $value = is_scalar($value) || $value === null ? (string)$value : (string)json_encode($value);
            $value = preg_replace('/\s+/', '_', mb_substr($value, 0, 200));
            $parts[] = $key . '=' . $value;
        }
        $line = gmdate('Y-m-d\TH:i:s\Z') . ' ' . $level . ' '
            . preg_replace('/[\r\n]+/', ' ', $message)
            . ($parts ? ' ' . implode(' ', $parts) : '') . "\n";
        @file_put_contents(self::$file, $line, FILE_APPEND | LOCK_EX);
    }
}
