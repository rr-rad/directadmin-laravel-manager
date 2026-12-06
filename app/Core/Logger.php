<?php
declare(strict_types=1);

namespace Dalm\Core;

final class Logger
{
    public static function system(string $level, string $message, array $context = []): void
    {
        $path = (string) Config::get('daemon.log');
        $dir = dirname($path);
        if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
            return;
        }

        if (is_file($path) && filesize($path) > 10 * 1024 * 1024) {
            @rename($path, $path . '.1');
        }

        $line = json_encode([
            'ts' => date('c'),
            'level' => $level,
            'message' => Redactor::text($message),
            'context' => Redactor::redact($context),
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        if ($line !== false) {
            @file_put_contents($path, $line . PHP_EOL, FILE_APPEND | LOCK_EX);
            @chmod($path, 0600);
        }
    }

    public static function appendUserLog(string $username, string $path, string $content): void
    {
        $home = Paths::home($username);
        $stateDir = $home . '/' . ltrim((string) Config::get('paths.user_state_dir'), '/');
        if (!Paths::isInside($path, $stateDir)) {
            return;
        }

        $dir = dirname($path);
        $realDir = realpath($dir);
        if ($realDir !== false && !Paths::isInside($realDir, $home)) {
            return;
        }
        try {
            FileOps::mkdirAsUser($username, $dir, 0750);
        } catch (\Throwable) {
            return;
        }

        if (is_link($path)) {
            return;
        }
        $pw = posix_getpwnam($username);
        if (is_file($path) && (!is_array($pw) || fileowner($path) !== (int) $pw['uid'])) {
            return;
        }

        if (is_file($path) && filesize($path) > 5 * 1024 * 1024) {
            @rename($path, $path . '.1');
        }

        $content = Redactor::text($content);
        @file_put_contents($path, $content, FILE_APPEND | LOCK_EX);

        if (is_file($path)) {
            $pw = posix_getpwnam($username);
            if (is_array($pw)) {
                @chown($path, (int) $pw['uid']);
                @chgrp($path, (int) $pw['gid']);
            }
            @chmod($path, 0640);
        }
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

        $start = max(0, $size - $bytes);
        fseek($handle, $start);
        $data = (string) stream_get_contents($handle);
        fclose($handle);

        return Redactor::text($data);
    }
}
