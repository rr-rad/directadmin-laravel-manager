<?php
declare(strict_types=1);

namespace Dalm\Queue;

use Dalm\Audit\AuditService;
use Dalm\Core\Config;
use Dalm\Core\DalmException;
use Dalm\Core\Database;
use Dalm\Core\FileOps;
use Dalm\Core\Logger;
use Dalm\Core\Paths;
use Dalm\Core\ProcessRunner;
use Dalm\Core\Validate;
use Dalm\Projects\Permissions;
use Dalm\Projects\QuotaService;

final class WorkerService
{
    /**
     * @return list<array<string,mixed>>
     */
    public static function listForProject(string $projectId): array
    {
        $stmt = Database::pdo()->prepare('SELECT * FROM workers WHERE project_id = ? ORDER BY idx');
        $stmt->execute([$projectId]);
        $rows = $stmt->fetchAll();
        foreach ($rows as &$row) {
            $row['active_state'] = self::show((string) $row['unit_name'], 'ActiveState');
            $row['sub_state'] = self::show((string) $row['unit_name'], 'SubState');
            $row['main_pid'] = self::show((string) $row['unit_name'], 'MainPID');
        }
        return $rows;
    }

    /**
     * @param array<string,mixed> $project
     * @param array<string,mixed> $user
     * @param array<string,mixed> $input
     * @return array<string,mixed>
     */
    public static function create(array $project, array $user, array $input): array
    {
        $limits = \Dalm\DirectAdmin\PackageRepository::effectiveLimits($user);
        if (empty($limits['allow_queue'])) {
            throw new DalmException('queue_disabled', 'Queue workers are disabled for this account.', 403);
        }

        $queue = Validate::queueName($input['queue'] ?? 'default');
        $connection = Validate::connection($input['connection'] ?? 'database');
        if ($connection === 'sync') {
            throw new DalmException('invalid_connection', 'The sync queue cannot be run by a worker.', 400);
        }

        $tries = Validate::int($input['tries'] ?? 3, 'tries', 1, (int) $limits['max_queue_tries']);
        $timeout = Validate::int($input['timeout'] ?? 60, 'timeout', 10, (int) $limits['max_queue_timeout']);
        $sleep = Validate::int($input['sleep'] ?? 3, 'sleep', 1, 60);

        // Reserve the slot transactionally before creating the systemd unit, so
        // two simultaneous requests cannot exceed the quota.
        $idx = Database::transaction(static function () use ($user, $project, $queue, $connection, $tries, $timeout): int {
            QuotaService::assertCanCreateWorker($user, (string) $project['id']);
            $stmt = Database::pdo()->prepare('SELECT COALESCE(MAX(idx), 0) FROM workers WHERE project_id = ?');
            $stmt->execute([(string) $project['id']]);
            $idx = (int) $stmt->fetchColumn() + 1;
            $unit = self::unitName((string) $project['id'], $idx);
            $now = time();
            Database::pdo()->prepare(
                'INSERT INTO workers(project_id, idx, unit_name, queue, connection, tries, timeout, status, created_at, updated_at)
                 VALUES(?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
            )->execute([(string) $project['id'], $idx, $unit, $queue, $connection, $tries, $timeout, 'starting', $now, $now]);
            return $idx;
        });

        $username = (string) ($user['da_username'] ?? $user['username'] ?? '');
        $unit = self::unitName((string) $project['id'], $idx);
        $log = Paths::logDir($username) . '/' . $project['id'] . '/worker-' . $idx . '.log';
        $unitPath = rtrim((string) Config::get('paths.systemd'), '/') . '/' . $unit;

        try {
            self::ensureLog($project, $user, $log);
            $content = self::unitContent($project, $user, $queue, $connection, $tries, $timeout, $sleep, $log);
            FileOps::writeRootFile($unitPath, $content, 0, 0, 0644);

            $reload = ProcessRunner::runRoot(['systemctl', 'daemon-reload'], 30);
            if ($reload['exit_code'] !== 0) {
                throw new DalmException('systemd_reload', 'systemd daemon-reload failed.', 500);
            }

            $start = ProcessRunner::runRoot(['systemctl', 'enable', '--now', $unit], 60);
            if ($start['exit_code'] !== 0) {
                throw new DalmException('worker_start', 'Unable to start the queue worker: ' . trim($start['stderr']), 500);
            }

            self::setStatusByProjectIdx((string) $project['id'], $idx, 'running');
        } catch (\Throwable $e) {
            ProcessRunner::runRoot(['systemctl', 'disable', '--now', $unit], 60);
            @unlink($unitPath);
            ProcessRunner::runRoot(['systemctl', 'daemon-reload'], 30);
            Database::pdo()->prepare('DELETE FROM workers WHERE project_id = ? AND idx = ?')->execute([(string) $project['id'], $idx]);
            throw $e;
        }

        AuditService::log($user, 'worker.create', 'project', (string) $project['id'], 'ok', [
            'worker' => $idx, 'queue' => $queue, 'connection' => $connection,
        ]);

        return self::find((string) $project['id'], $idx);
    }

    /**
     * @param array<string,mixed> $project
     * @param array<string,mixed> $user
     * @return array<string,mixed>
     */
    public static function action(array $project, array $user, int $idx, string $action): array
    {
        $worker = self::find((string) $project['id'], $idx);

        switch ($action) {
            case 'start':
                self::systemctl(['start', (string) $worker['unit_name']]);
                self::setStatus((int) $worker['id'], 'running');
                break;
            case 'stop':
                self::systemctl(['stop', (string) $worker['unit_name']]);
                self::setStatus((int) $worker['id'], 'stopped');
                break;
            case 'restart':
                self::systemctl(['restart', (string) $worker['unit_name']]);
                self::setStatus((int) $worker['id'], 'running');
                break;
            case 'delete':
                self::systemctl(['disable', '--now', (string) $worker['unit_name']], false);
                self::removeUnit((string) $worker['unit_name']);
                Database::pdo()->prepare('DELETE FROM workers WHERE id = ?')->execute([(int) $worker['id']]);
                AuditService::log($user, 'worker.delete', 'project', (string) $project['id'], 'ok', ['worker' => $idx]);
                return ['deleted' => true];
            default:
                throw new DalmException('invalid_action', 'Invalid worker action.', 400);
        }

        AuditService::log($user, 'worker.' . $action, 'project', (string) $project['id'], 'ok', ['worker' => $idx]);
        return self::find((string) $project['id'], $idx);
    }

    /**
     * @return array<string,mixed>
     */
    public static function find(string $projectId, int $idx): array
    {
        $stmt = Database::pdo()->prepare('SELECT * FROM workers WHERE project_id = ? AND idx = ? LIMIT 1');
        $stmt->execute([$projectId, $idx]);
        $row = $stmt->fetch();
        if (!$row) {
            throw new DalmException('worker_missing', 'Worker not found.', 404);
        }
        $row['active_state'] = self::show((string) $row['unit_name'], 'ActiveState');
        $row['sub_state'] = self::show((string) $row['unit_name'], 'SubState');
        $row['main_pid'] = self::show((string) $row['unit_name'], 'MainPID');
        return $row;
    }

    /**
     * Rewrite units after a domain rename or PHP change.
     *
     * @param array<string,mixed> $project
     * @param array<string,mixed> $user
     */
    public static function rewriteForProject(array $project, array $user): void
    {
        $stmt = Database::pdo()->prepare('SELECT * FROM workers WHERE project_id = ?');
        $stmt->execute([(string) $project['id']]);
        $workers = $stmt->fetchAll();
        if ($workers === []) {
            return;
        }

        foreach ($workers as $worker) {
            $username = (string) ($user['da_username'] ?? $user['username'] ?? '');
            $log = Paths::logDir($username) . '/' . $project['id'] . '/worker-' . $worker['idx'] . '.log';
            self::ensureLog($project, $user, $log);
            $content = self::unitContent(
                $project,
                $user,
                (string) $worker['queue'],
                (string) $worker['connection'],
                (int) $worker['tries'],
                (int) $worker['timeout'],
                3,
                $log
            );
            FileOps::writeRootFile(
                rtrim((string) Config::get('paths.systemd'), '/') . '/' . $worker['unit_name'],
                $content,
                0,
                0,
                0644
            );
        }

        ProcessRunner::runRoot(['systemctl', 'daemon-reload'], 30);
        foreach ($workers as $worker) {
            self::systemctl(['restart', (string) $worker['unit_name']], false);
        }
    }

    public static function stopForProject(string $projectId): void
    {
        $stmt = Database::pdo()->prepare('SELECT * FROM workers WHERE project_id = ?');
        $stmt->execute([$projectId]);
        foreach ($stmt->fetchAll() as $worker) {
            self::systemctl(['stop', (string) $worker['unit_name']], false);
        }
    }

    public static function startEnabledForProject(string $projectId): void
    {
        $stmt = Database::pdo()->prepare("SELECT * FROM workers WHERE project_id = ? AND status = 'running'");
        $stmt->execute([$projectId]);
        foreach ($stmt->fetchAll() as $worker) {
            self::systemctl(['start', (string) $worker['unit_name']], false);
        }
    }

    public static function removeForProject(string $projectId): void
    {
        $stmt = Database::pdo()->prepare('SELECT * FROM workers WHERE project_id = ?');
        $stmt->execute([$projectId]);
        foreach ($stmt->fetchAll() as $worker) {
            self::systemctl(['disable', '--now', (string) $worker['unit_name']], false);
            self::removeUnit((string) $worker['unit_name']);
        }
        Database::pdo()->prepare('DELETE FROM workers WHERE project_id = ?')->execute([$projectId]);
    }

    public static function stopForUser(string $username): void
    {
        $stmt = Database::pdo()->prepare(
            'SELECT w.* FROM workers w JOIN projects p ON p.id = w.project_id JOIN users u ON u.id = p.user_id WHERE u.da_username = ?'
        );
        $stmt->execute([$username]);
        foreach ($stmt->fetchAll() as $worker) {
            self::systemctl(['stop', (string) $worker['unit_name']], false);
        }
    }

    public static function unitName(string $projectId, int $idx): string
    {
        return 'dalm-worker-' . $projectId . '-' . $idx . '.service';
    }

    /**
     * @param array<string,mixed> $project
     * @param array<string,mixed> $user
     */
    private static function unitContent(
        array $project,
        array $user,
        string $queue,
        string $connection,
        int $tries,
        int $timeout,
        int $sleep,
        string $log
    ): string {
        $username = (string) ($user['da_username'] ?? $user['username'] ?? '');
        $home = (string) ($user['home'] ?? Paths::home($username));
        $group = self::groupName($user, $username);
        $app = (string) $project['app_path'];
        $php = (string) $project['php_binary'];
        $artisan = $app . '/artisan';
        $memory = max(128, (int) \Dalm\DirectAdmin\PackageRepository::effectiveLimits($user)['worker_memory_mb']);

        $cmd = [
            $php,
            $artisan,
            'queue:work',
            $connection,
            '--queue=' . $queue,
            '--sleep=' . $sleep,
            '--tries=' . $tries,
            '--timeout=' . $timeout,
            '--max-time=3600',
            '--no-interaction',
        ];
        $exec = implode(' ', array_map([self::class, 'q'], $cmd));

        return "[Unit]\n"
            . "Description=DirectAdmin Laravel Manager worker {$project['slug']} #{$project['id']}\n"
            . "After=network.target\n\n"
            . "[Service]\n"
            . "Type=simple\n"
            . 'User=' . $username . "\n"
            . 'Group=' . $group . "\n"
            . 'WorkingDirectory=' . self::q($app) . "\n"
            . 'Environment=' . self::q('HOME=' . $home) . "\n"
            . 'Environment=' . self::q('PATH=/usr/local/bin:/usr/bin:/bin') . "\n"
            . 'ExecStart=' . $exec . "\n"
            . "Restart=always\n"
            . "RestartSec=5\n"
            . "KillSignal=SIGTERM\n"
            . "TimeoutStopSec=30\n"
            . "NoNewPrivileges=yes\n"
            . "PrivateTmp=yes\n"
            . "ProtectSystem=strict\n"
            . "ProtectHome=no\n"
            . 'ReadWritePaths=' . self::q($app . '/storage') . ' ' . self::q($app . '/bootstrap/cache') . "\n"
            . "RestrictAddressFamilies=AF_UNIX AF_INET AF_INET6\n"
            . "LockPersonality=yes\n"
            . 'MemoryMax=' . $memory . "M\n"
            . "TasksMax=256\n"
            . 'StandardOutput=append:' . $log . "\n"
            . 'StandardError=append:' . $log . "\n\n"
            . "[Install]\n"
            . "WantedBy=multi-user.target\n";
    }

    /**
     * @param array<string,mixed> $project
     * @param array<string,mixed> $user
     */
    private static function ensureLog(array $project, array $user, string $log): void
    {
        $username = (string) ($user['da_username'] ?? $user['username'] ?? '');
        $dir = dirname($log);
        FileOps::mkdirAsUser($username, $dir, 0750);
        if (!is_file($log)) {
            FileOps::writeUserFile($username, $log, '', 0640);
        }
    }

    private static function setStatus(int $id, string $status): void
    {
        Database::pdo()->prepare('UPDATE workers SET status = ?, updated_at = ? WHERE id = ?')
            ->execute([$status, time(), $id]);
    }

    private static function setStatusByProjectIdx(string $projectId, int $idx, string $status): void
    {
        Database::pdo()->prepare('UPDATE workers SET status = ?, updated_at = ? WHERE project_id = ? AND idx = ?')
            ->execute([$status, time(), $projectId, $idx]);
    }

    private static function show(string $unit, string $property): string
    {
        $result = ProcessRunner::runRoot(['systemctl', 'show', $unit, '--property=' . $property, '--value'], 20);
        return trim($result['stdout']);
    }

    /**
     * @param list<string> $args
     */
    private static function systemctl(array $args, bool $throw = true): void
    {
        $result = ProcessRunner::runRoot(array_merge(['systemctl'], $args), 60);
        if ($throw && $result['exit_code'] !== 0) {
            throw new DalmException('systemctl_failed', 'systemctl failed: ' . trim($result['stderr']), 500);
        }
        if ($result['exit_code'] !== 0) {
            Logger::system('warning', 'systemctl command failed', ['args' => $args, 'stderr' => $result['stderr']]);
        }
    }

    private static function removeUnit(string $unit): void
    {
        $path = rtrim((string) Config::get('paths.systemd'), '/') . '/' . $unit;
        if (is_file($path)) {
            @unlink($path);
        }
        ProcessRunner::runRoot(['systemctl', 'daemon-reload'], 30);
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
