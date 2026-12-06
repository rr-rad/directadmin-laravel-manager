<?php
declare(strict_types=1);

namespace Dalm\Schedule;

use Dalm\Audit\AuditService;
use Dalm\Core\Config;
use Dalm\Core\DalmException;
use Dalm\Core\Database;
use Dalm\Core\FileOps;
use Dalm\Core\Logger;
use Dalm\Core\Paths;
use Dalm\Core\ProcessRunner;

final class ScheduleService
{
    /**
     * @return array<string,mixed>
     */
    public static function get(string $projectId): array
    {
        $stmt = Database::pdo()->prepare('SELECT * FROM schedules WHERE project_id = ? LIMIT 1');
        $stmt->execute([$projectId]);
        $row = $stmt->fetch();
        if (!$row) {
            return [
                'project_id' => $projectId,
                'enabled' => 0,
                'unit_name' => self::unitName($projectId),
                'active_state' => 'inactive',
            ];
        }
        $row['active_state'] = self::show((string) $row['unit_name'] . '.timer', 'ActiveState');
        $row['last_trigger'] = null;
        return $row;
    }

    /**
     * @param array<string,mixed> $project
     * @param array<string,mixed> $user
     * @return array<string,mixed>
     */
    public static function set(array $project, array $user, bool $enabled): array
    {
        $limits = \Dalm\DirectAdmin\PackageRepository::effectiveLimits($user);
        if ($enabled && empty($limits['allow_schedule'])) {
            throw new DalmException('schedule_disabled', 'Laravel scheduler is disabled for this account.', 403);
        }

        $base = self::unitName((string) $project['id']);
        $service = $base . '.service';
        $timer = $base . '.timer';
        $log = Paths::logDir((string) ($user['da_username'] ?? $user['username'] ?? '')) . '/' . $project['id'] . '/scheduler.log';
        self::ensureLog($user, $log);

        $servicePath = rtrim((string) Config::get('paths.systemd'), '/') . '/' . $service;
        $timerPath = rtrim((string) Config::get('paths.systemd'), '/') . '/' . $timer;

        if ($enabled) {
            $serviceContent = self::serviceContent($project, $user, $log);
            $timerContent = self::timerContent($service);
            FileOps::writeRootFile($servicePath, $serviceContent, 0, 0, 0644);
            FileOps::writeRootFile($timerPath, $timerContent, 0, 0, 0644);

            ProcessRunner::runRoot(['systemctl', 'daemon-reload'], 30);
            $result = ProcessRunner::runRoot(['systemctl', 'enable', '--now', $timer], 60);
            if ($result['exit_code'] !== 0) {
                throw new DalmException('schedule_start', 'Unable to enable the scheduler: ' . trim($result['stderr']), 500);
            }
        } else {
            ProcessRunner::runRoot(['systemctl', 'disable', '--now', $timer], 60);
        }

        $now = time();
        $stmt = Database::pdo()->prepare(
            'INSERT INTO schedules(project_id, mode, unit_name, enabled, created_at, updated_at)
             VALUES(?, ?, ?, ?, ?, ?)
             ON CONFLICT(project_id) DO UPDATE SET enabled = excluded.enabled, updated_at = excluded.updated_at'
        );
        $stmt->execute([(string) $project['id'], 'systemd', $base, $enabled ? 1 : 0, $now, $now]);

        AuditService::log($user, 'schedule.' . ($enabled ? 'enable' : 'disable'), 'project', (string) $project['id']);

        return self::get((string) $project['id']);
    }

    /**
     * @param array<string,mixed> $project
     * @param array<string,mixed> $user
     */
    public static function rewriteForProject(array $project, array $user): void
    {
        $stmt = Database::pdo()->prepare('SELECT * FROM schedules WHERE project_id = ?');
        $stmt->execute([(string) $project['id']]);
        $row = $stmt->fetch();
        if (!$row) {
            return;
        }

        $base = self::unitName((string) $project['id']);
        $log = Paths::logDir((string) ($user['da_username'] ?? $user['username'] ?? '')) . '/' . $project['id'] . '/scheduler.log';
        self::ensureLog($user, $log);
        FileOps::writeRootFile(
            rtrim((string) Config::get('paths.systemd'), '/') . '/' . $base . '.service',
            self::serviceContent($project, $user, $log),
            0,
            0,
            0644
        );
        ProcessRunner::runRoot(['systemctl', 'daemon-reload'], 30);
        if ((int) $row['enabled'] === 1) {
            ProcessRunner::runRoot(['systemctl', 'restart', $base . '.timer'], 60);
        }
    }

    public static function stopForProject(string $projectId): void
    {
        $unit = self::unitName($projectId);
        ProcessRunner::runRoot(['systemctl', 'disable', '--now', $unit . '.timer'], 60);
    }

    public static function startIfEnabled(string $projectId): void
    {
        $stmt = Database::pdo()->prepare('SELECT * FROM schedules WHERE project_id = ? AND enabled = 1');
        $stmt->execute([$projectId]);
        $row = $stmt->fetch();
        if ($row) {
            ProcessRunner::runRoot(['systemctl', 'start', (string) $row['unit_name'] . '.timer'], 60);
        }
    }

    public static function removeForProject(string $projectId): void
    {
        $unit = self::unitName($projectId);
        ProcessRunner::runRoot(['systemctl', 'disable', '--now', $unit . '.timer'], 60);
        foreach ([$unit . '.service', $unit . '.timer'] as $file) {
            $path = rtrim((string) Config::get('paths.systemd'), '/') . '/' . $file;
            if (is_file($path)) {
                @unlink($path);
            }
        }
        ProcessRunner::runRoot(['systemctl', 'daemon-reload'], 30);
        Database::pdo()->prepare('DELETE FROM schedules WHERE project_id = ?')->execute([$projectId]);
    }

    public static function unitName(string $projectId): string
    {
        return 'dalm-schedule-' . $projectId;
    }

    /**
     * @param array<string,mixed> $project
     * @param array<string,mixed> $user
     */
    private static function serviceContent(array $project, array $user, string $log): string
    {
        $username = (string) ($user['da_username'] ?? $user['username'] ?? '');
        $home = (string) ($user['home'] ?? Paths::home($username));
        $group = self::groupName($user, $username);
        $app = (string) $project['app_path'];
        $php = (string) $project['php_binary'];
        $cmd = implode(' ', array_map([self::class, 'q'], [
            $php,
            $app . '/artisan',
            'schedule:run',
            '--no-interaction',
        ]));

        return "[Unit]\n"
            . "Description=DirectAdmin Laravel Manager scheduler {$project['slug']}\n"
            . "After=network.target\n\n"
            . "[Service]\n"
            . "Type=oneshot\n"
            . 'User=' . $username . "\n"
            . 'Group=' . $group . "\n"
            . 'WorkingDirectory=' . self::q($app) . "\n"
            . 'Environment=' . self::q('HOME=' . $home) . "\n"
            . 'Environment=' . self::q('PATH=/usr/local/bin:/usr/bin:/bin') . "\n"
            . 'ExecStart=' . $cmd . "\n"
            . "NoNewPrivileges=yes\n"
            . "PrivateTmp=yes\n"
            . "ProtectSystem=strict\n"
            . "ProtectHome=no\n"
            . 'ReadWritePaths=' . self::q($app . '/storage') . ' ' . self::q($app . '/bootstrap/cache') . "\n"
            . "RestrictAddressFamilies=AF_UNIX AF_INET AF_INET6\n"
            . 'StandardOutput=append:' . $log . "\n"
            . 'StandardError=append:' . $log . "\n";
    }

    private static function timerContent(string $service): string
    {
        return "[Unit]\n"
            . "Description=Run Laravel scheduler every minute\n\n"
            . "[Timer]\n"
            . "OnCalendar=*-*-* *:*:00\n"
            . "AccuracySec=1s\n"
            . "Persistent=false\n"
            . "Unit=" . $service . "\n\n"
            . "[Install]\n"
            . "WantedBy=timers.target\n";
    }

    /**
     * @param array<string,mixed> $user
     */
    private static function ensureLog(array $user, string $log): void
    {
        $username = (string) ($user['da_username'] ?? $user['username'] ?? '');
        FileOps::mkdirAsUser($username, dirname($log), 0750);
        if (!is_file($log)) {
            FileOps::writeUserFile($username, $log, '', 0640);
        }
    }

    private static function show(string $unit, string $property): string
    {
        $result = ProcessRunner::runRoot(['systemctl', 'show', $unit, '--property=' . $property, '--value'], 20);
        return trim($result['stdout']);
    }

    /**
     * @param array<string,mixed> $user
     */
    private static function groupName(array $user, string $username): string
    {
        $gid = (int) ($user['gid'] ?? 0);
        if ($gid > 0 && function_exists('posix_getgrgid')) {
            $group = posix_getgrgid($gid);
            if (is_array($group) && !empty($group['name'])) {
                return (string) $group['name'];
            }
        }
        return $username;
    }

    private static function q(string $value): string
    {
        return '"' . str_replace(['\\', '"', "\n", "\r"], ['\\\\', '\\"', '', ''], $value) . '"';
    }
}
