<?php
declare(strict_types=1);

namespace Dalm\Api;

use Dalm\Admin\AdminService;
use Dalm\Audit\AuditService;
use Dalm\Core\DalmException;
use Dalm\Core\Database;
use Dalm\Core\Logger;
use Dalm\Core\Validate;
use Dalm\DirectAdmin\DaUser;
use Dalm\DirectAdmin\PackageRepository;
use Dalm\DirectAdmin\PhpRuntime;
use Dalm\Jobs\JobService;
use Dalm\Projects\BackupService;
use Dalm\Projects\ProjectRepository;
use Dalm\Projects\ProjectService;
use Dalm\Queue\WorkerService;
use Dalm\Schedule\ScheduleService;
use Dalm\Security\Auth;
use Throwable;

final class Dispatcher
{
    /**
     * @param array<string,mixed> $request
     * @return array<string,mixed>
     */
    public function handle(array $request): array
    {
        $method = (string) ($request['method'] ?? '');
        $params = is_array($request['params'] ?? null) ? $request['params'] : [];
        $token = (string) ($request['token'] ?? '');

        if (!preg_match('/^[a-z][a-z0-9_.]*$/', $method)) {
            throw new DalmException('invalid_method', 'Invalid method.', 400);
        }

        $user = Auth::authenticate($token);

        if ($method === 'auth.whoami') {
            return ProjectService::userView($user);
        }

        if (str_starts_with($method, 'admin.')) {
            Auth::requireAdmin($user);
        } elseif (!Auth::isAdmin($user)) {
            Auth::requireActive($user);
        }

        return match ($method) {
            'project.list' => $this->projectList($user),
            'project.get' => $this->projectGet($user, (string) ($params['id'] ?? '')),
            'project.create' => ProjectService::create($user, $params),
            'project.import' => ProjectService::import($user, $params),
            'project.delete' => ProjectService::delete($user, (string) ($params['id'] ?? ''), (string) ($params['confirm'] ?? '')),
            'project.repair' => ProjectService::repair($user, (string) ($params['id'] ?? '')),
            'project.set_php' => ProjectService::setPhp(
                $user,
                (string) ($params['id'] ?? ''),
                Validate::int($params['selector'] ?? 0, 'selector', 1, 99)
            ),
            'project.env.get' => ProjectService::envGet(
                $user,
                (string) ($params['id'] ?? ''),
                Validate::bool($params['reveal'] ?? false)
            ),
            'project.env.save' => $this->envSave($user, $params),
            'project.logs.list' => ProjectService::logsList($user, (string) ($params['id'] ?? '')),
            'project.logs.tail' => ProjectService::logTail(
                $user,
                (string) ($params['id'] ?? ''),
                (string) ($params['area'] ?? 'app'),
                (string) ($params['file'] ?? ''),
                (int) ($params['bytes'] ?? 131072)
            ),
            'job.submit' => $this->jobSubmit($user, $params),
            'job.status' => JobService::status($user, (string) ($params['id'] ?? '')),
            'job.list' => JobService::recentForProject(
                $this->ownedProjectId($user, (string) ($params['project_id'] ?? '')),
                (int) ($params['limit'] ?? 20)
            ),
            'worker.list' => WorkerService::listForProject($this->ownedProjectId($user, (string) ($params['project_id'] ?? ''))),
            'worker.create' => $this->workerCreate($user, $params),
            'worker.action' => WorkerService::action(
                ProjectRepository::findForUser($this->ownedProjectId($user, (string) ($params['project_id'] ?? '')), (int) $user['id']),
                $user,
                Validate::int($params['idx'] ?? 0, 'idx', 1, 100),
                (string) ($params['action'] ?? '')
            ),
            'schedule.get' => ScheduleService::get($this->ownedProjectId($user, (string) ($params['project_id'] ?? ''))),
            'schedule.set' => $this->scheduleSet($user, $params),
            'backup.list' => BackupService::list((string) $user['da_username']),
            'backup.create' => $this->backupCreate($user, $params),
            'backup.delete' => $this->backupDelete($user, $params),
            'admin.overview' => AdminService::overview(),
            'admin.users' => AdminService::users(),
            'admin.projects' => AdminService::projects(),
            'admin.limits' => AdminService::limits(),
            'admin.limit.set' => $this->adminSetLimit($user, $params),
            'admin.audit' => AuditService::list(
                (int) ($params['limit'] ?? 100),
                (int) ($params['offset'] ?? 0),
                (string) ($params['action'] ?? '')
            ),
            'admin.diagnostics' => AdminService::diagnostics(),
            'admin.project.action' => AdminService::projectAction(
                $user,
                (string) ($params['id'] ?? ''),
                (string) ($params['action'] ?? '')
            ),
            'admin.project.get' => $this->adminProjectGet((string) ($params['id'] ?? '')),
            'admin.user.repair' => AdminService::repairUser($user, (string) ($params['username'] ?? '')),
            'admin.user.get' => AdminService::systemUser((string) ($params['username'] ?? '')),
            default => throw new DalmException('method_not_found', 'Unknown method.', 404),
        };
    }

    /**
     * @param array<string,mixed> $user
     * @return array<string,mixed>
     */
    private function projectList(array $user): array
    {
        $projects = ProjectRepository::listForUser((int) $user['id']);
        $limits = PackageRepository::effectiveLimits($user);
        return [
            'projects' => $projects,
            'count' => count($projects),
            'limits' => $limits,
        ];
    }

    /**
     * @param array<string,mixed> $user
     * @return array<string,mixed>
     */
    private function projectGet(array $user, string $id): array
    {
        $project = ProjectRepository::findForUser($id, (int) $user['id']);
        return $this->projectDetail($project, $user, true);
    }

    /**
     * @param array<string,mixed> $project
     * @param array<string,mixed> $user
     * @return array<string,mixed>
     */
    private function projectDetail(array $project, array $user, bool $includeUserData): array
    {
        $id = (string) $project['id'];
        $limits = PackageRepository::effectiveLimits($user);
        $out = [
            'project' => $project,
            'workers' => WorkerService::listForProject($id),
            'schedule' => ScheduleService::get($id),
            'jobs' => JobService::recentForProject($id, 15),
            'php_versions' => PhpRuntime::publicList((array) ($limits['allowed_php'] ?? [])),
        ];

        if ($includeUserData) {
            $out['backups'] = BackupService::list((string) $user['da_username']);
            $out['logs'] = ProjectService::logsList($user, $id);
            $out['env_keys'] = array_keys(ProjectService::envGet($user, $id, false));
        }

        return $out;
    }

    /**
     * @param array<string,mixed> $user
     * @param array<string,mixed> $params
     * @return array<string,mixed>
     */
    private function envSave(array $user, array $params): array
    {
        $id = (string) ($params['id'] ?? '');
        $entries = is_array($params['entries'] ?? null) ? $params['entries'] : [];
        $remove = is_array($params['remove'] ?? null) ? array_values(array_map('strval', $params['remove'])) : [];
        ProjectService::envSave($user, $id, $entries, $remove);
        return ['saved' => true, 'keys' => array_keys($entries)];
    }

    /**
     * @param array<string,mixed> $user
     * @param array<string,mixed> $params
     * @return array<string,mixed>
     */
    private function jobSubmit(array $user, array $params): array
    {
        $projectId = $this->ownedProjectId($user, (string) ($params['project_id'] ?? ''));
        $project = ProjectRepository::findForUser($projectId, (int) $user['id']);
        $action = (string) ($params['action'] ?? '');
        $payload = is_array($params['payload'] ?? null) ? $params['payload'] : [];

        $type = match ($action) {
            'composer_install' => 'composer_install',
            'composer_update' => 'composer_update',
            'composer_require' => 'composer_require',
            'composer_dump' => 'composer_dump',
            'artisan' => 'artisan',
            'git_deploy' => 'git_deploy',
            'backup_create' => 'backup_create',
            default => throw new DalmException('invalid_action', 'Invalid action.', 400),
        };

        if ($type === 'git_deploy' && (string) $project['git_url'] === '') {
            throw new DalmException('not_a_git_project', 'This project was not created from Git.', 400);
        }

        if ($type === 'backup_create') {
            $limits = PackageRepository::effectiveLimits($user);
            if (empty($limits['allow_backup'])) {
                throw new DalmException('backup_disabled', 'Backups are disabled for this account.', 403);
            }
        }

        if ($type === 'artisan') {
            $command = (string) ($payload['command'] ?? '');
            $allowed = [
                'migrate', 'migrate_status', 'cache_clear', 'config_clear', 'config_cache',
                'route_clear', 'route_cache', 'view_clear', 'optimize', 'optimize_clear',
                'storage_link', 'queue_restart',
            ];
            if (!in_array($command, $allowed, true)) {
                throw new DalmException('invalid_artisan', 'This Artisan command is not allowed.', 400);
            }
            if ($command === 'migrate' && !Validate::bool($params['confirm'] ?? false)) {
                throw new DalmException('migration_confirm', 'Confirm the database migration first.', 400);
            }
            $payload = ['command' => $command];
        }

        if ($type === 'composer_require') {
            $payload = [
                'package' => (string) ($payload['package'] ?? ''),
                'constraint' => (string) ($payload['constraint'] ?? ''),
            ];
        }

        $job = JobService::submit($user, $projectId, $type, $payload, (string) ($params['idempotency_key'] ?? ''));
        return ['job' => $job];
    }

    /**
     * @param array<string,mixed> $user
     * @param array<string,mixed> $params
     * @return array<string,mixed>
     */
    private function workerCreate(array $user, array $params): array
    {
        $projectId = $this->ownedProjectId($user, (string) ($params['project_id'] ?? ''));
        $project = ProjectRepository::findForUser($projectId, (int) $user['id']);
        return WorkerService::create($project, $user, $params);
    }

    /**
     * @param array<string,mixed> $user
     * @param array<string,mixed> $params
     * @return array<string,mixed>
     */
    private function scheduleSet(array $user, array $params): array
    {
        $projectId = $this->ownedProjectId($user, (string) ($params['project_id'] ?? ''));
        $project = ProjectRepository::findForUser($projectId, (int) $user['id']);
        return ScheduleService::set($project, $user, Validate::bool($params['enabled'] ?? false));
    }

    /**
     * @param array<string,mixed> $user
     * @param array<string,mixed> $params
     * @return array<string,mixed>
     */
    private function backupCreate(array $user, array $params): array
    {
        $projectId = $this->ownedProjectId($user, (string) ($params['project_id'] ?? ''));
        $project = ProjectRepository::findForUser($projectId, (int) $user['id']);
        return BackupService::create($project, $user);
    }

    /**
     * @param array<string,mixed> $user
     * @param array<string,mixed> $params
     * @return array<string,mixed>
     */
    private function backupDelete(array $user, array $params): array
    {
        BackupService::delete((string) $user['da_username'], (string) ($params['name'] ?? ''));
        AuditService::log($user, 'backup.delete', 'project', (string) ($params['project_id'] ?? ''), 'ok', [
            'file' => (string) ($params['name'] ?? ''),
        ]);
        return ['deleted' => true];
    }

    /**
     * @param array<string,mixed> $admin
     * @param array<string,mixed> $params
     * @return array<string,mixed>
     */
    private function adminSetLimit(array $admin, array $params): array
    {
        $scope = (string) ($params['scope'] ?? 'global');
        $scopeKey = (string) ($params['scope_key'] ?? '');
        $key = (string) ($params['key'] ?? '');
        $value = $params['value'] ?? null;

        if (in_array($key, ['allowed_php', 'allowed_laravel'], true)) {
            if (is_string($value)) {
                $decoded = json_decode($value, true);
                $value = is_array($decoded) ? $decoded : array_values(array_filter(array_map('trim', explode(',', $value))));
            }
            if (!is_array($value)) {
                throw new DalmException('invalid_limit_value', 'This limit must be a list.', 400);
            }
            $value = array_values(array_map('strval', $value));
        } elseif (in_array($key, ['allow_new', 'allow_git', 'allow_import', 'allow_queue', 'allow_schedule', 'allow_backup'], true)) {
            $value = Validate::bool($value);
        } else {
            $value = Validate::int($value, 'value', -1, 100000);
        }

        AdminService::setLimit($scope, $scopeKey, $key, $value, (string) $admin['da_username']);
        AuditService::log($admin, 'admin.limit.set', 'limit', $scope . ':' . $scopeKey, 'ok', [
            'key' => $key, 'value' => $value,
        ]);
        return ['saved' => true];
    }

    /**
     * @return array<string,mixed>
     */
    private function adminProjectGet(string $id): array
    {
        $project = ProjectRepository::find($id);
        $stmt = Database::pdo()->prepare('SELECT * FROM users WHERE id = ? LIMIT 1');
        $stmt->execute([(int) $project['user_id']]);
        $user = $stmt->fetch();
        if (!$user) {
            throw new DalmException('user_missing', 'Owner not found.', 404);
        }
        $da = DaUser::load((string) $user['da_username']);
        $user['home'] = (string) $da['home'];
        $user['limits'] = PackageRepository::effectiveLimits($user);
        return $this->projectDetail($project, $user, false);
    }

    /**
     * @param array<string,mixed> $user
     */
    private function ownedProjectId(array $user, string $projectId): string
    {
        if (!preg_match('/^[a-f0-9-]{36}$/', $projectId)) {
            throw new DalmException('invalid_project', 'Invalid project identifier.', 400);
        }
        ProjectRepository::findForUser($projectId, (int) $user['id']);
        return $projectId;
    }
}
