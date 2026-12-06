<?php
declare(strict_types=1);

namespace Dalm\Core;

final class FileOps
{
    public static function readUserFile(string $username, string $path, int $maxBytes = 1048576): string
    {
        $home = Paths::home($username);
        $path = Paths::assertInside($path, $home);
        Paths::assertNotSymlink($path);

        if (!is_file($path)) {
            throw new DalmException('file_missing', 'The requested file does not exist.', 404);
        }

        $pw = posix_getpwnam($username);
        if (!is_array($pw) || fileowner($path) !== (int) $pw['uid']) {
            throw new DalmException('file_owner', 'The requested file is not owned by the account.', 403);
        }

        $real = realpath($path);
        if ($real === false || !Paths::isInside($real, $home)) {
            throw new DalmException('path_outside', 'The requested path resolves outside the account home.', 403);
        }

        $size = filesize($path);
        if ($size !== false && $size > $maxBytes) {
            throw new DalmException('file_too_large', 'The requested file is too large.', 413);
        }

        $data = @file_get_contents($path);
        if ($data === false) {
            throw new DalmException('file_read', 'Unable to read the file.', 500);
        }

        return $data;
    }

    public static function writeUserFile(string $username, string $path, string $content, int $mode = 0600): void
    {
        $home = Paths::home($username);
        $path = Paths::assertInside($path, $home);
        $dir = dirname($path);

        if (!is_dir($dir)) {
            throw new DalmException('dir_missing', 'The target directory does not exist.', 400);
        }

        Paths::assertNotSymlink($path);

        $tmp = $path . '.tmp.' . bin2hex(random_bytes(4));
        if (@file_put_contents($tmp, $content, LOCK_EX) === false) {
            throw new DalmException('file_write', 'Unable to write the file.', 500);
        }

        $pw = posix_getpwnam($username);
        if (is_array($pw)) {
            @chown($tmp, (int) $pw['uid']);
            @chgrp($tmp, (int) $pw['gid']);
        }
        @chmod($tmp, $mode);

        if (!@rename($tmp, $path)) {
            @unlink($tmp);
            throw new DalmException('file_rename', 'Unable to replace the file.', 500);
        }
    }

    /**
     * Atomic write for a root-owned DirectAdmin data file.
     */
    public static function writeRootFile(string $path, string $content, ?int $uid = null, ?int $gid = null, int $mode = 0640): void
    {
        $dir = dirname($path);
        if (!is_dir($dir)) {
            throw new DalmException('dir_missing', 'The target directory does not exist.', 500);
        }

        if (is_link($path)) {
            throw new DalmException('symlink_rejected', 'Refusing to replace a symbolic link.', 403);
        }

        $tmp = $path . '.tmp.' . bin2hex(random_bytes(4));
        if (@file_put_contents($tmp, $content, LOCK_EX) === false) {
            throw new DalmException('file_write', 'Unable to write the file.', 500);
        }

        if ($uid !== null) {
            @chown($tmp, $uid);
        }
        if ($gid !== null) {
            @chgrp($tmp, $gid);
        }
        @chmod($tmp, $mode);

        if (!@rename($tmp, $path)) {
            @unlink($tmp);
            throw new DalmException('file_rename', 'Unable to replace the file.', 500);
        }
    }

    public static function backupFile(string $path): ?string
    {
        if (!is_file($path) || is_link($path)) {
            return null;
        }
        $backup = $path . '.dalm-' . date('YmdHis') . '.bak';
        if (!@copy($path, $backup)) {
            return null;
        }
        return $backup;
    }

    public static function restoreFile(string $path, ?string $backup): void
    {
        if ($backup !== null && is_file($backup)) {
            @rename($backup, $path);
        }
    }

    public static function deleteTree(string $path, string $allowedRoot): void
    {
        $path = Paths::assertInside($path, $allowedRoot);
        if (!file_exists($path) && !is_link($path)) {
            return;
        }

        if (is_link($path)) {
            @unlink($path);
            return;
        }

        if (is_file($path)) {
            @unlink($path);
            return;
        }

        if (!is_dir($path)) {
            return;
        }

        $items = @scandir($path);
        if (!is_array($items)) {
            throw new DalmException('dir_read', 'Unable to read the directory.', 500);
        }

        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $child = $path . '/' . $item;
            if (is_link($child)) {
                @unlink($child);
            } elseif (is_dir($child)) {
                self::deleteTree($child, $allowedRoot);
            } else {
                @unlink($child);
            }
        }

        @rmdir($path);
    }

    public static function mkdirAsUser(string $username, string $path, int $mode = 0750): void
    {
        $home = Paths::home($username);
        $path = Paths::assertInside($path, $home);
        if (is_link($path)) {
            throw new DalmException('symlink_rejected', 'Directory path must not be a symbolic link.', 403);
        }
        if (is_dir($path)) {
            $pw = posix_getpwnam($username);
            if (is_array($pw)) {
                @chown($path, (int) $pw['uid']);
                @chgrp($path, (int) $pw['gid']);
            }
            return;
        }
        if (!@mkdir($path, $mode, true) && !is_dir($path)) {
            throw new DalmException('mkdir_failed', 'Unable to create the directory.', 500);
        }
        $pw = posix_getpwnam($username);
        if (is_array($pw)) {
            @chown($path, (int) $pw['uid']);
            @chgrp($path, (int) $pw['gid']);
        }
        @chmod($path, $mode);
    }

    public static function tail(string $path, int $bytes): string
    {
        if (!is_file($path) || is_link($path)) {
            return '';
        }
        $size = filesize($path);
        if ($size === false || $size <= 0) {
            return '';
        }
        $handle = @fopen($path, 'rb');
        if (!is_resource($handle)) {
            return '';
        }
        fseek($handle, max(0, $size - $bytes));
        $data = (string) stream_get_contents($handle);
        fclose($handle);
        return Redactor::text($data);
    }
}
