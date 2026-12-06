<?php
declare(strict_types=1);

namespace Dalm\Projects;

use Dalm\Core\DalmException;
use Dalm\Core\Paths;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

final class Permissions
{
    public static function apply(string $username, string $appPath): void
    {
        $home = Paths::home($username);
        $appPath = Paths::assertInside($appPath, $home);
        $pw = posix_getpwnam($username);
        if (!is_array($pw)) {
            throw new DalmException('user_missing', 'The UNIX user does not exist.', 404);
        }

        $uid = (int) $pw['uid'];
        $gid = (int) $pw['gid'];

        if (is_link($appPath)) {
            throw new DalmException('app_symlink', 'The application directory must not be a symbolic link.', 403);
        }
        if (!is_dir($appPath)) {
            throw new DalmException('app_missing', 'The application directory does not exist.', 404);
        }

        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($appPath, RecursiveDirectoryIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );

        /** @var SplFileInfo $item */
        foreach ($iterator as $item) {
            $path = $item->getPathname();
            if (is_link($path)) {
                @lchown($path, $uid);
                @lchgrp($path, $gid);
                continue;
            }

            @chown($path, $uid);
            @chgrp($path, $gid);

            $relative = substr($path, strlen($appPath) + 1);
            $isPublic = $relative === 'public' || str_starts_with($relative, 'public/');
            $isPublicStorage = $relative === 'storage'
                || $relative === 'storage/app'
                || str_starts_with($relative, 'storage/app/public');
            $isWritable = $relative === 'storage' || str_starts_with($relative, 'storage/')
                || $relative === 'bootstrap/cache' || str_starts_with($relative, 'bootstrap/cache/');

            if ($item->isDir()) {
                $mode = 0750;
                if ($isPublic || $isPublicStorage) {
                    $mode = 0755;
                } elseif ($isWritable) {
                    $mode = 0770;
                }
                @chmod($path, $mode);
            } else {
                $mode = 0640;
                if ($isPublic || $isPublicStorage) {
                    $mode = 0644;
                }
                if ($relative === '.env') {
                    $mode = 0600;
                }
                @chmod($path, $mode);
            }
        }

        @chown($appPath, $uid);
        @chgrp($appPath, $gid);
        @chmod($appPath, 0711);

        $public = $appPath . '/public';
        if (is_dir($public)) {
            @chmod($public, 0755);
        }

        $env = $appPath . '/.env';
        if (is_file($env)) {
            @chmod($env, 0600);
        }
    }
}
