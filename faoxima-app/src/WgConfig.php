<?php
declare(strict_types=1);

namespace Faoxima;

/** Normalises and validates WireGuard / AmneziaWG client files before delivery. */
final class WgConfig
{
    private const AWG_KEYS = ['jc', 'jmin', 'jmax', 's1', 's2', 'h1', 'h2', 'h3', 'h4'];

    /**
     * Stable text: LF line endings, no comment lines, no trailing spaces.
     * Comments are dropped so a per-download comment cannot change the hash.
     */
    public static function normalize(string $raw): string
    {
        $raw = (string)preg_replace('/^\xEF\xBB\xBF/', '', $raw);
        $lines = [];
        foreach ((array)preg_split('/\r\n|\r|\n/', $raw) as $line) {
            $line = rtrim((string)$line);
            $trimmed = ltrim($line);
            if (str_starts_with($trimmed, '#') || str_starts_with($trimmed, ';')) {
                continue;
            }
            $lines[] = $line;
        }
        $text = trim(implode("\n", $lines));
        $text = (string)preg_replace("/\n{3,}/", "\n\n", $text);
        return $text . "\n";
    }

    /** @return 'wireguard'|'amneziawg'|null null when the file is incomplete */
    public static function protocol(string $conf): ?string
    {
        $sections = [];
        foreach (explode("\n", $conf) as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            if (preg_match('/^\[([A-Za-z]+)\]$/', $line, $m)) {
                $sections[] = ['name' => strtolower($m[1]), 'kv' => []];
                continue;
            }
            if ($sections === []) {
                return null;
            }
            $pos = strpos($line, '=');
            if ($pos === false) {
                return null;
            }
            $key = strtolower(trim(substr($line, 0, $pos)));
            $sections[count($sections) - 1]['kv'][$key] = trim(substr($line, $pos + 1));
        }

        $interface = null;
        $peers = [];
        foreach ($sections as $section) {
            if ($section['name'] === 'interface') {
                if ($interface !== null) {
                    return null;
                }
                $interface = $section['kv'];
            } elseif ($section['name'] === 'peer') {
                $peers[] = $section['kv'];
            }
        }
        if ($interface === null || $peers === []) {
            return null;
        }
        if (!self::isKey($interface['privatekey'] ?? '') || ($interface['address'] ?? '') === '') {
            return null;
        }
        foreach ($peers as $peer) {
            if (!self::isKey($peer['publickey'] ?? '')
                || ($peer['allowedips'] ?? '') === ''
                || !preg_match('/^\S+:\d{1,5}$/', $peer['endpoint'] ?? '')) {
                return null;
            }
            if (isset($peer['presharedkey']) && !self::isKey($peer['presharedkey'])) {
                return null;
            }
        }
        foreach (self::AWG_KEYS as $key) {
            if (isset($interface[$key])) {
                return 'amneziawg';
            }
        }
        return 'wireguard';
    }

    private static function isKey(string $value): bool
    {
        if (strlen($value) !== 44) {
            return false;
        }
        $raw = base64_decode($value, true);
        return $raw !== false && strlen($raw) === 32;
    }

    /**
     * Stable, import-safe file name: WireGuard apps accept tunnel names of at
     * most 15 characters from [A-Za-z0-9_=+.-], so "Germany-3.conf", "wg-3.conf".
     */
    public static function filename(string $name, int $hostId): string
    {
        $suffix = '-' . $hostId;
        $base = (string)preg_replace('/[^A-Za-z0-9]+/', '', $name);
        if ($base === '') {
            $base = 'wg';
        }
        $base = substr($base, 0, max(1, 15 - strlen($suffix)));
        return $base . $suffix . '.conf';
    }

    public static function displayName(string $name, int $hostId): string
    {
        $name = trim((string)preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $name));
        if ($name === '') {
            $name = 'WireGuard ' . $hostId;
        }
        return mb_substr($name, 0, 64);
    }
}
