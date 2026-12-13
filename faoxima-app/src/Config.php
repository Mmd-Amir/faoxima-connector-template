<?php
declare(strict_types=1);

namespace Faoxima;

final class Config
{
    private static ?Config $instance = null;

    /** @param array<string,mixed> $data */
    private function __construct(private array $data)
    {
    }

    public static function load(): self
    {
        if (self::$instance === null) {
            $file = FX_APP_DIR . '/config.php';
            if (!is_file($file)) {
                throw new \RuntimeException('config.php is missing');
            }
            $data = require $file;
            if (!is_array($data)) {
                throw new \RuntimeException('config.php must return an array');
            }
            self::$instance = new self($data);
        }
        return self::$instance;
    }

    /** For tests and CLI tools. */
    public static function fromArray(array $data): self
    {
        return self::$instance = new self($data);
    }

    public function get(string $path, mixed $default = null): mixed
    {
        $cur = $this->data;
        foreach (explode('.', $path) as $part) {
            if (!is_array($cur) || !array_key_exists($part, $cur)) {
                return $default;
            }
            $cur = $cur[$part];
        }
        return $cur;
    }
}
