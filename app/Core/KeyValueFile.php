<?php
declare(strict_types=1);

namespace Dalm\Core;

final class KeyValueFile
{
    /**
     * @return array<string,string>
     */
    public static function read(string $path): array
    {
        if (!is_file($path) || is_link($path)) {
            return [];
        }

        $out = [];
        $lines = @file($path, FILE_IGNORE_NEW_LINES);
        if (!is_array($lines)) {
            return [];
        }

        foreach ($lines as $line) {
            $line = trim($line);
            if ($line === '' || str_starts_with($line, '#') || str_starts_with($line, ';')) {
                continue;
            }
            $pos = strpos($line, '=');
            if ($pos === false) {
                continue;
            }
            $key = trim(substr($line, 0, $pos));
            $value = trim(substr($line, $pos + 1));
            if ($key !== '') {
                $out[$key] = $value;
            }
        }

        return $out;
    }

    public static function get(string $path, string $key, ?string $default = null): ?string
    {
        $data = self::read($path);
        return $data[$key] ?? $default;
    }

    /**
     * Replace or append a key while preserving comments and ordering.
     */
    public static function setLine(
        string $path,
        string $key,
        string $value,
        ?int $uid = null,
        ?int $gid = null,
        int $mode = 0640
    ): void {
        $lines = is_file($path) ? @file($path, FILE_IGNORE_NEW_LINES) : [];
        if (!is_array($lines)) {
            $lines = [];
        }

        $found = false;
        foreach ($lines as $i => $line) {
            if (preg_match('/^\s*' . preg_quote($key, '/') . '\s*=/', $line)) {
                $lines[$i] = $key . '=' . $value;
                $found = true;
                break;
            }
        }

        if (!$found) {
            $lines[] = $key . '=' . $value;
        }

        FileOps::writeRootFile($path, implode("\n", $lines) . "\n", $uid, $gid, $mode);
    }

    /**
     * @return array<string,string>
     */
    public static function parseQuery(string $query): array
    {
        $data = [];
        parse_str($query, $data);
        $out = [];
        foreach ($data as $k => $v) {
            $out[(string) $k] = is_scalar($v) ? (string) $v : '';
        }
        return $out;
    }

    /**
     * @param array<string,string> $data
     */
    public static function buildQuery(array $data): string
    {
        return http_build_query($data, '', '&', PHP_QUERY_RFC3986);
    }
}
