<?php
declare(strict_types=1);

namespace Dalm\DirectAdmin;

use Dalm\Core\DalmException;
use Dalm\Core\FileOps;
use Dalm\Core\KeyValueFile;
use Dalm\Core\Paths;

final class DomainOverride
{
    public static function path(string $username, string $domain): string
    {
        return Paths::subdomainOverride($username, $domain);
    }

    /**
     * @return array<string,array<string,string>>
     */
    public static function read(string $username, string $domain): array
    {
        $path = self::path($username, $domain);
        if (!is_file($path) || is_link($path)) {
            return [];
        }

        $out = [];
        $lines = @file($path, FILE_IGNORE_NEW_LINES) ?: [];
        foreach ($lines as $line) {
            $line = trim($line);
            if ($line === '' || !str_contains($line, '=')) {
                continue;
            }
            [$sub, $query] = explode('=', $line, 2);
            if (!preg_match('/^[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?$/', $sub)) {
                continue;
            }
            $out[$sub] = KeyValueFile::parseQuery($query);
        }
        return $out;
    }

    /**
     * @param array<string,string> $values
     */
    public static function set(string $username, string $domain, string $subdomain, array $values): void
    {
        if ($subdomain === '') {
            throw new DalmException('override_subdomain_required', 'A subdomain is required for a document root override.', 400);
        }

        $path = self::path($username, $domain);
        $all = self::read($username, $domain);
        $all[$subdomain] = array_merge($all[$subdomain] ?? [], $values);

        self::write($username, $domain, $all);
    }

    public static function remove(string $username, string $domain, string $subdomain): void
    {
        $path = self::path($username, $domain);
        if (!is_file($path)) {
            return;
        }
        $all = self::read($username, $domain);
        if (!isset($all[$subdomain])) {
            return;
        }
        unset($all[$subdomain]);
        self::write($username, $domain, $all);
    }

    /**
     * @param array<string,array<string,string>> $all
     */
    private static function write(string $username, string $domain, array $all): void
    {
        $path = self::path($username, $domain);
        ksort($all);
        $lines = [];
        foreach ($all as $sub => $values) {
            if (!preg_match('/^[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?$/', $sub)) {
                continue;
            }
            ksort($values);
            $lines[] = $sub . '=' . KeyValueFile::buildQuery($values);
        }

        $uid = null;
        $gid = null;
        $mode = 0640;
        if (is_file($path)) {
            $uid = fileowner($path) ?: null;
            $gid = filegroup($path) ?: null;
            $mode = fileperms($path) & 0777;
        } else {
            $dir = posix_getpwnam('diradmin');
            if (is_array($dir)) {
                $uid = (int) $dir['uid'];
                $gid = (int) $dir['gid'];
            }
        }

        if ($lines === []) {
            if (is_file($path)) {
                @unlink($path);
            }
            return;
        }

        FileOps::writeRootFile($path, implode("\n", $lines) . "\n", $uid, $gid, $mode ?: 0640);
    }
}
