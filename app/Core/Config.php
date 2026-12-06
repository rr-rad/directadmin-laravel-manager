<?php
declare(strict_types=1);

namespace Dalm\Core;

final class Config
{
    /** @var array<string,mixed>|null */
    private static ?array $data = null;

    /**
     * @return array<string,mixed>
     */
    public static function all(): array
    {
        if (self::$data !== null) {
            return self::$data;
        }

        $base = require DALM_ROOT . '/config/config.php';
        if (!is_array($base)) {
            $base = [];
        }

        $overrideFile = '/etc/directadmin-laravel-manager/config.php';
        if (is_file($overrideFile) && is_readable($overrideFile)) {
            $override = require $overrideFile;
            if (is_array($override)) {
                $base = self::merge($base, $override);
            }
        }

        return self::$data = $base;
    }

    public static function get(string $path, mixed $default = null): mixed
    {
        $value = self::all();
        foreach (explode('.', $path) as $part) {
            if (!is_array($value) || !array_key_exists($part, $value)) {
                return $default;
            }
            $value = $value[$part];
        }

        return $value;
    }

    public static function reset(): void
    {
        self::$data = null;
    }

    /**
     * Recursive merge where scalar/list values from $override win.
     *
     * @param array<string,mixed> $base
     * @param array<string,mixed> $override
     * @return array<string,mixed>
     */
    private static function merge(array $base, array $override): array
    {
        foreach ($override as $key => $value) {
            if (
                is_array($value)
                && isset($base[$key])
                && is_array($base[$key])
                && !array_is_list($value)
                && !array_is_list($base[$key])
            ) {
                $base[$key] = self::merge($base[$key], $value);
            } else {
                $base[$key] = $value;
            }
        }

        return $base;
    }
}
