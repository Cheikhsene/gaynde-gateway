<?php

namespace Gaynde;

class Config
{
    private static array $data = [];

    public static function load(string $path): void
    {
        if (!file_exists($path)) {
            throw new \RuntimeException(".env file not found at: $path");
        }

        $lines = file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        foreach ($lines as $line) {
            $line = trim($line);
            if ($line === '' || str_starts_with($line, '#')) continue;
            if (!str_contains($line, '=')) continue;

            [$key, $value] = explode('=', $line, 2);
            $key = trim($key);
            $value = trim($value);

            if (preg_match('/^["\'](.*)["\']\s*$/', $value, $m)) {
                $value = $m[1];
            }

            self::$data[$key] = $value;
            if (!isset($_ENV[$key])) {
                $_ENV[$key] = $value;
            }
        }
    }

    public static function get(string $key, string $default = ''): string
    {
        return $_ENV[$key] ?? self::$data[$key] ?? $default;
    }

    public static function require(string $key): string
    {
        $val = self::get($key);
        if ($val === '') {
            throw new \RuntimeException("Missing required config: $key");
        }
        return $val;
    }

    public static function isDebug(): bool
    {
        return self::get('APP_DEBUG', 'false') === 'true';
    }
}
