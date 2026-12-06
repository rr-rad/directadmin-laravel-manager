<?php
declare(strict_types=1);

namespace Dalm\Admin;

use Dalm\Audit\AuditService;
use Dalm\Core\Config;
use Dalm\Core\DalmException;
use Dalm\Core\Database;
use Dalm\Core\ProcessRunner;
use Dalm\DirectAdmin\DaUser;
use Dalm\DirectAdmin\PackageRepository;
use Dalm\DirectAdmin\PhpRuntime;
use Dalm\DirectAdmin\WebServer;
use Dalm\Jobs\JobService;
use Dalm\Projects\ProjectRepository;
use Dalm\Queue\WorkerService;
use Dalm\Schedule\ScheduleService;
use Dalm\Security\Auth;

final class AdminService
{
    /**
     * @return array<string,mixed>
     */
    public static function overview(): array
    {
        $pdo = Database::pdo();
        $users = (int) $pdo->query('SELECT COUNT(*) FROM users WHERE status <> "deleted"')->fetchColumn();
        $projects = (int) $pdo->query('SELECT COUNT(*) FROM projects WHERE deleted_at IS NULL')->fetchColumn();
        $byStatus = $pdo->query(
            'SELECT status, COUNT(*) AS c FROM projects WHERE deleted_at IS NULL GROUP BY status'
        )->fetchAll();
        $jobs = $pdo->query(
            "SELECT status, COUNT(*) AS c FROM jobs WHERE created_at > strftime('%s','now','-1 day') GROUP BY status"
        )->fetchAll();

        return [
            'users' => $users,
            'projects' => $projects,
            'projects_by_status' => $byStatus,
            'jobs_24h' => $jobs,
            'php_versions' => PhpRuntime::publicList(),
            'webserver' => WebServer::detect(),
            'daemon' => [
                'version' => (string) Config::get('plugin.version'),
                'socket' => (string) Config::get('daemon.socket'),
                'db' => (string) Config::get('daemon.db'),
            ],
        ];
    }

    /**
     * @return list<array<string,mixed>>
     */
    public static function users(): array
    {
        $pdo = Database::pdo();
        $out = [];
        foreach (DaUser::listAll() as $item) {
            $stmt = $pdo->prepare('SELECT id FROM users WHERE da_username = ?');
            $stmt->execute([$item['username']]);
            $id = (int) ($stmt->fetchColumn() ?: 0);
            $count = $id > 0 ? ProjectRepository::countForUser($id) : 0;
            $da = DaUser::load($item['username']);
            $limits = PackageRepository::effectiveLimits($da);
            $out[] = [
                'username' => $item['username'],
                'usertype' => $item['usertype'],
                'package' => $item['package'],
                'status' => $item['status'],
                'project_count' => $count,
                'max_projects' => (int) $limits['max_projects'],
                'plugin_enabled' => DaUser::pluginAllowed($item['username'], (string) Config::get('plugin.name')),
            ];
        }
        return $out;
    }

    /**
     * @return list<array<string,mixed>>
     */
    public static function projects(): array
    {
        return ProjectRepository::listAll(1000);
    }

    /**
     * @return array<string,mixed>
     */
    public static function limits(): array
    {
        $packages = DaUser::packages();
        foreach ($packages as &$package) {
            $package['limits'] = PackageRepository::rawLimits('package', $package['name']);
            $package['effective'] = self::packageEffective($package['name']);
        }

        $users = [];
        foreach (DaUser::listAll() as $item) {
            $raw = PackageRepository::rawLimits('user', $item['username']);
            if ($raw !== []) {
                $da = DaUser::load($item['username']);
                $users[] = [
                    'username' => $item['username'],
                    'raw' => $raw,
                    'effective' => PackageRepository::effectiveLimits($da),
                ];
            }
        }

        return [
            'defaults' => (array) Config::get('limits.default', []),
            'global' => PackageRepository::rawLimits('global'),
            'packages' => $packages,
            'users' => $users,
        ];
    }

    /**
     * @return array<string,mixed>
     */
    private static function packageEffective(string $package): array
    {
        $base = (array) Config::get('limits.default', []);
        $global = PackageRepository::rawLimits('global');
        $limits = array_merge($base, $global, PackageRepository::rawLimits('package', $package));
        return $limits;
    }

    public static function setLimit(string $scope, string $scopeKey, string $key, mixed $value, string $actor): void
    {
        PackageRepository::setLimit($scope, $scopeKey, $key, $value, $actor);
    }

    /**
     * @return array<string,mixed>
     */
    public static function diagnostics(): array
    {
        $php = [];
        foreach (PhpRuntime::discover()['versions'] as $version) {
            $php[] = [
                'selector' => $version['selector'],
                'version' => $version['version'],
                'binary' => $version['binary'],
                'mode' => $version['mode'],
                'extensions' => $version['extensions'],
                'missing_required' => PhpRuntime::missingExtensions($version),
                'composer' => PhpRuntime::composerVersion((string) $version['binary']),
            ];
        }

        $nginx = ProcessRunner::runRoot(['nginx', '-t'], 30);
        $daemon = ProcessRunner::runRoot(['systemctl', 'is-active', 'dalmd'], 20);
        $system = ProcessRunner::runRoot(['systemctl', 'is-system-running'], 20);
        $disk = ProcessRunner::runRoot(['df', '-h', '/', '/home'], 20);
        $daVersion = ProcessRunner::runRoot(['/usr/local/directadmin/directadmin', 'v'], 20);

        return [
            'php' => $php,
            'composer' => (string) Config::get('php.composer'),
            'webserver' => WebServer::detect(),
            'nginx_test' => [
                'exit_code' => $nginx['exit_code'],
                'output' => trim($nginx['stdout'] . ' ' . $nginx['stderr']),
            ],
            'daemon_active' => trim($daemon['stdout']),
            'system_state' => trim($system['stdout']),
            'disk' => trim($disk['stdout']),
            'directadmin' => trim($daVersion['stdout'] . ' ' . $daVersion['stderr']),
        ];
    }

    /**
     * @param array<string,mixed> $admin
     */
    public static function projectAction(array $admin, string $projectId, string $action): array
    {
        $project = ProjectRepository::find($projectId);
        switch ($action) {
            case 'disable':
                WorkerService::stopForProject($projectId);
                ScheduleService::stopForProject($projectId);
                ProjectRepository::update($projectId, ['status' => 'disabled', 'last_error' => '']);
                break;
            case 'enable':
                ProjectRepository::update($projectId, ['status' => 'active', 'last_error' => '']);
                WorkerService::startEnabledForProject($projectId);
                ScheduleService::startIfEnabled($projectId);
                break;
            case 'repair':
                ProjectRepository::update($projectId, ['status' => 'repairing']);
                $job = JobService::submit($admin, $projectId, 'repair_project', [], 'admin-repair:' . $projectId . ':' . time());
                AuditService::log($admin, 'admin.project.repair', 'project', $projectId, 'ok');
                return ['project' => ProjectRepository::find($projectId), 'job' => $job];
            default:
                throw new DalmException('invalid_action', 'Invalid project action.', 400);
        }

        AuditService::log($admin, 'admin.project.' . $action, 'project', $projectId, 'ok');
        return ['project' => ProjectRepository::find($projectId)];
    }

    /**
     * @param array<string,mixed> $admin
     * @return array<string,mixed>
     */
    public static function repairUser(array $admin, string $username): array
    {
        $result = Auth::ensureUser($username);
        $user = $result['user'];
        $jobs = [];
        foreach (ProjectRepository::listForUser((int) $user['id']) as $project) {
            ProjectRepository::update((string) $project['id'], ['status' => 'repairing']);
            $jobs[] = JobService::submit(
                $admin,
                (string) $project['id'],
                'repair_project',
                [],
                'admin-user-repair:' . $project['id'] . ':' . time()
            );
        }
        AuditService::log($admin, 'admin.user.repair', 'user', $username, 'ok', ['jobs' => count($jobs)]);
        return ['user' => $username, 'jobs' => $jobs];
    }

    /**
     * @return array<string,mixed>
     */
    public static function systemUser(string $username): array
    {
        $stmt = Database::pdo()->prepare('SELECT * FROM users WHERE da_username = ? LIMIT 1');
        $stmt->execute([$username]);
        $row = $stmt->fetch();
        if (!$row) {
            throw new DalmException('user_missing', 'User not found in the manager database.', 404);
        }
        $da = DaUser::load($username);
        $row['home'] = (string) $da['home'];
        $row['package'] = (string) $da['package'];
        $row['usertype'] = (string) $da['usertype'];
        $row['limits'] = PackageRepository::effectiveLimits($row);
        return $row;
    }
}
