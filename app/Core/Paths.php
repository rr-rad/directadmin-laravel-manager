<?php
declare(strict_types=1);

namespace Dalm\Core;

final class Paths
{
    public static function home(string $username): string
    {
        $pw = function_exists('posix_getpwnam') ? posix_getpwnam($username) : false;
        if (!is_array($pw) || empty($pw['dir'])) {
            throw new DalmException('user_home_missing', 'Unable to resolve the user home directory.', 500);
        }

        return rtrim((string) $pw['dir'], '/');
    }

    public static function stateDir(string $username): string
    {
        return self::home($username) . '/' . ltrim((string) Config::get('paths.user_state_dir'), '/');
    }

    public static function tokenPath(string $username): string
    {
        return self::stateDir($username) . '/client.token';
    }

    public static function backupDir(string $username): string
    {
        return self::home($username) . '/' . ltrim((string) Config::get('paths.user_backup_dir'), '/');
    }

    public static function trashDir(string $username): string
    {
        return self::home($username) . '/' . ltrim((string) Config::get('paths.user_trash_dir'), '/');
    }

    public static function logDir(string $username): string
    {
        return self::home($username) . '/' . ltrim((string) Config::get('paths.user_log_dir'), '/');
    }

    public static function domainRoot(string $username, string $domain): string
    {
        return self::home($username) . '/domains/' . $domain;
    }

    public static function projectRoot(string $username, string $domain, string $slug): string
    {
        return self::domainRoot($username, $domain) . '/apps/' . $slug;
    }

    public static function publicPath(string $username, string $domain, string $slug): string
    {
        return self::projectRoot($username, $domain, $slug) . '/public';
    }

    public static function domainConf(string $username, string $domain): string
    {
        return '/usr/local/directadmin/data/users/' . $username . '/domains/' . $domain . '.conf';
    }

    public static function domainList(string $username): string
    {
        return '/usr/local/directadmin/data/users/' . $username . '/domains.list';
    }

    public static function customHttpd(string $username, string $domain, string $suffix): string
    {
        return '/usr/local/directadmin/data/users/' . $username . '/domains/' . $domain . $suffix;
    }

    public static function subdomainOverride(string $username, string $domain): string
    {
        return '/usr/local/directadmin/data/users/' . $username . '/domains/' . $domain . '.subdomains.docroot.override';
    }

    /**
     * Normalize a path for prefix comparisons. Does not resolve symlinks.
     */
    public static function normalize(string $path): string
    {
        $path = str_replace('\\', '/', $path);
        $parts = [];
        foreach (explode('/', $path) as $part) {
            if ($part === '' || $part === '.') {
                continue;
            }
            if ($part === '..') {
                array_pop($parts);
                continue;
            }
            $parts[] = $part;
        }

        return '/' . implode('/', $parts);
    }

    public static function isInside(string $path, string $root): bool
    {
        $path = self::normalize($path);
        $root = rtrim(self::normalize($root), '/');
        return $path === $root || str_starts_with($path . '/', $root . '/');
    }

    public static function assertInside(string $path, string $root, string $code = 'path_outside'): string
    {
        $normalized = self::normalize($path);
        if (!self::isInside($normalized, $root)) {
            throw new DalmException($code, 'The requested path is outside the allowed area.', 403);
        }

        $realRoot = realpath($root);
        if ($realRoot !== false) {
            $parent = realpath(dirname($normalized));
            if ($parent !== false && !self::isInside($parent, $realRoot)) {
                throw new DalmException($code, 'The requested path resolves outside the allowed area.', 403);
            }
        }

        return $normalized;
    }

    public static function assertNotSymlink(string $path): void
    {
        if (is_link($path)) {
            throw new DalmException('symlink_rejected', 'Symbolic links are not allowed for this operation.', 403);
        }
    }
}
