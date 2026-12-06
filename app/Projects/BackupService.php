<?php
declare(strict_types=1);

namespace Dalm\Projects;

use Dalm\Audit\AuditService;
use Dalm\Core\DalmException;
use Dalm\Core\FileOps;
use Dalm\Core\Paths;
use Dalm\Core\ProcessRunner;

final class BackupService
{
    /**
     * @param array<string,mixed> $project
     * @param array<string,mixed> $user
     * @return array<string,mixed>
     */
    public static function create(array $project, array $user): array
    {
        $limits = \Dalm\DirectAdmin\PackageRepository::effectiveLimits($user);
        if (empty($limits['allow_backup'])) {
            throw new DalmException('backup_disabled', 'Backups are disabled for this account.', 403);
        }

        $username = (string) ($user['da_username'] ?? $user['username'] ?? '');
        $dir = Paths::backupDir($username);
        FileOps::mkdirAsUser($username, $dir, 0700);

        $max = (int) $limits['max_backups'];
        $existing = self::list($username);
        if ($max > 0 && count($existing) >= $max) {
            throw new DalmException('backup_quota', 'The maximum number of backups has been reached.', 403);
        }

        $name = preg_replace('/[^a-z0-9-]+/i', '-', (string) $project['slug']) . '-' . date('Ymd-His') . '.tar.gz';
        $path = $dir . '/' . $name;

        $result = ProcessRunner::runAsUser(
            $username,
            ['tar', '-czf', $path, '-C', (string) $project['app_path'], '--exclude=vendor', '--exclude=node_modules', '--exclude=.git', '.'],
            $dir,
            600
        );

        if ($result['exit_code'] !== 0) {
            @unlink($path);
            throw new DalmException('backup_failed', 'Backup failed: ' . trim($result['stderr']), 500);
        }

        @chmod($path, 0600);
        AuditService::log($user, 'backup.create', 'project', (string) $project['id'], 'ok', ['file' => $name]);

        return [
            'name' => $name,
            'size' => is_file($path) ? filesize($path) : 0,
            'created_at' => time(),
        ];
    }

    /**
     * @return list<array<string,mixed>>
     */
    public static function list(string $username): array
    {
        $dir = Paths::backupDir($username);
        if (!is_dir($dir)) {
            return [];
        }
        $out = [];
        foreach (glob($dir . '/*.tar.gz') ?: [] as $file) {
            if (!is_file($file) || is_link($file)) {
                continue;
            }
            $out[] = [
                'name' => basename($file),
                'size' => filesize($file) ?: 0,
                'created_at' => filemtime($file) ?: 0,
            ];
        }
        usort($out, static fn (array $a, array $b): int => $b['created_at'] <=> $a['created_at']);
        return $out;
    }

    public static function delete(string $username, string $name): void
    {
        if (!preg_match('/^[A-Za-z0-9._-]+\.tar\.gz$/', $name)) {
            throw new DalmException('invalid_backup', 'Invalid backup name.', 400);
        }
        $dir = Paths::backupDir($username);
        $path = $dir . '/' . $name;
        Paths::assertInside($path, $dir);
        if (!is_file($path) || is_link($path)) {
            throw new DalmException('backup_missing', 'Backup not found.', 404);
        }
        if (!@unlink($path)) {
            throw new DalmException('backup_delete', 'Unable to delete the backup.', 500);
        }
    }
}
