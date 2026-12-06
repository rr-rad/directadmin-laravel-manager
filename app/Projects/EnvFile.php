<?php
declare(strict_types=1);

namespace Dalm\Projects;

use Dalm\Core\DalmException;
use Dalm\Core\FileOps;
use Dalm\Core\Paths;
use Dalm\Core\Validate;

final class EnvFile
{
    private const SENSITIVE = [
        'APP_KEY', 'DB_PASSWORD', 'REDIS_PASSWORD', 'MAIL_PASSWORD',
        'AWS_SECRET_ACCESS_KEY', 'AWS_ACCESS_KEY_ID', 'PUSHER_APP_SECRET',
        'STRIPE_SECRET', 'JWT_SECRET',
    ];

    /**
     * @return array<string,string>
     */
    public static function read(string $path): array
    {
        if (!is_file($path) || is_link($path)) {
            return [];
        }
        $lines = @file($path, FILE_IGNORE_NEW_LINES) ?: [];
        $out = [];
        foreach ($lines as $line) {
            $line = trim($line);
            if ($line === '' || str_starts_with($line, '#') || !str_contains($line, '=')) {
                continue;
            }
            [$key, $value] = explode('=', $line, 2);
            $key = trim($key);
            if (preg_match('/^[A-Z][A-Z0-9_]*$/', $key)) {
                $out[$key] = self::unquote(trim($value));
            }
        }
        return $out;
    }

    /**
     * @return array<string,string>
     */
    public static function masked(string $path): array
    {
        $data = self::read($path);
        foreach ($data as $key => $value) {
            if (self::isSensitive($key)) {
                $data[$key] = $value === '' ? '' : '********';
            }
        }
        return $data;
    }

    /**
     * @param array<string,string> $entries
     * @param list<string> $remove
     */
    public static function save(string $username, string $path, array $entries, array $remove = []): void
    {
        $home = Paths::home($username);
        $path = Paths::assertInside($path, $home);
        Paths::assertNotSymlink($path);

        $lines = is_file($path) ? (@file($path, FILE_IGNORE_NEW_LINES) ?: []) : [];
        $seen = [];
        $removeSet = array_fill_keys(array_map('strval', $remove), true);

        foreach ($entries as $key => $value) {
            $key = Validate::envKey($key);
            $value = Validate::envValue($value);
            $entries[$key] = $value;
        }

        foreach ($lines as $i => $line) {
            $trimmed = ltrim($line);
            if ($trimmed === '' || str_starts_with($trimmed, '#') || !str_contains($trimmed, '=')) {
                continue;
            }
            $pos = strpos($trimmed, '=');
            $key = trim(substr($trimmed, 0, $pos));
            if (!preg_match('/^[A-Z][A-Z0-9_]*$/', $key)) {
                continue;
            }
            if (isset($removeSet[$key])) {
                $lines[$i] = null;
                continue;
            }
            if (array_key_exists($key, $entries)) {
                $lines[$i] = $key . '=' . self::quote($entries[$key]);
                $seen[$key] = true;
            }
        }

        foreach ($entries as $key => $value) {
            if (!isset($seen[$key])) {
                $lines[] = $key . '=' . self::quote($value);
            }
        }

        $lines = array_values(array_filter($lines, static fn ($line): bool => $line !== null));
        foreach ($lines as $i => $line) {
            $lines[$i] = str_replace(["\r", "\n"], '', (string) $line);
        }

        $content = implode("\n", $lines) . "\n";
        if (strlen($content) > (int) \Dalm\Core\Config::get('security.max_env_bytes', 262144)) {
            throw new DalmException('env_too_large', 'The .env file is too large.', 413);
        }

        FileOps::writeUserFile($username, $path, $content, 0600);
    }

    public static function isSensitive(string $key): bool
    {
        $key = strtoupper($key);
        if (in_array($key, self::SENSITIVE, true)) {
            return true;
        }
        foreach (['PASSWORD', 'SECRET', 'TOKEN', 'PRIVATE_KEY', 'APP_KEY'] as $needle) {
            if (str_contains($key, $needle)) {
                return true;
            }
        }
        return false;
    }

    private static function unquote(string $value): string
    {
        if (strlen($value) >= 2) {
            $first = $value[0];
            $last = $value[strlen($value) - 1];
            if (($first === '"' && $last === '"') || ($first === "'" && $last === "'")) {
                return stripcslashes(substr($value, 1, -1));
            }
        }
        return $value;
    }

    private static function quote(string $value): string
    {
        if ($value === '') {
            return '';
        }
        if (preg_match('/^[A-Za-z0-9_.:\/@%^~+=,-]+$/', $value)) {
            return $value;
        }
        return '"' . str_replace(['\\', '"', "\n", "\r"], ['\\\\', '\\"', '', ''], $value) . '"';
    }
}
