<?php
declare(strict_types=1);

namespace Dalm\Projects;

use Dalm\Audit\AuditService;
use Dalm\Core\Config;
use Dalm\Core\DalmException;
use Dalm\Core\Database;
use Dalm\Core\FileOps;
use Dalm\Core\Ids;
use Dalm\Core\KeyValueFile;
use Dalm\Core\Logger;
use Dalm\Core\Paths;
use Dalm\Core\Validate;
use Dalm\DirectAdmin\DaApi;
use Dalm\DirectAdmin\DaUser;
use Dalm\DirectAdmin\DomainOverride;
use Dalm\DirectAdmin\PackageRepository;
use Dalm\DirectAdmin\PhpRuntime;
use Dalm\DirectAdmin\TaskQueue;
use Dalm\DirectAdmin\WebServer;
use Dalm\Jobs\JobService;
use Dalm\Queue\WorkerService;
use Dalm\Schedule\ScheduleService;
use Dalm\Security\Auth;
use Dalm\Security\Secrets;
use Throwable;

final class ProjectService
{
    /**
     * @param array<string,mixed> $user
     * @param array<string,mixed> $input
     * @return array{project:array<string,mixed>,job:array<string,mixed>}
     */
    public static function create(array $user, array $input): array
    {
        Auth::requireActive($user);

        $limits = PackageRepository::effectiveLimits($user);
        $source = (string) ($input['source'] ?? 'new');
        if (!in_array($source, ['new', 'git', 'import'], true)) {
            throw new DalmException('invalid_source', 'Invalid project source.', 400);
        }
        if ($source === 'new' && empty($limits['allow_new'])) {
            throw new DalmException('new_disabled', 'Creating new Laravel projects is disabled for this account.', 403);
        }
        if ($source === 'git' && empty($limits['allow_git'])) {
            throw new DalmException('git_disabled', 'Git installations are disabled for this account.', 403);
        }
        if ($source === 'import' && empty($limits['allow_import'])) {
            throw new DalmException('import_disabled', 'Importing existing projects is disabled for this account.', 403);
        }

        $name = Validate::projectName($input['name'] ?? '');
        $slug = Ids::slug((string) ($input['slug'] ?? $name));
        $slug = Validate::slug($slug);

        $domain = Validate::domain($input['domain'] ?? '');
        $subdomain = Validate::subdomain($input['subdomain'] ?? '', true);
        if (!DaUser::ownsDomain((string) $user['da_username'], $domain, $subdomain)) {
            throw new DalmException('domain_not_owned', 'The selected domain or subdomain does not belong to this account.', 403);
        }

        if (ProjectRepository::domainConflict($domain, $subdomain)) {
            throw new DalmException('domain_in_use', 'A project already uses this domain or subdomain.', 409);
        }

        $selector = Validate::int($input['php_selector'] ?? 0, 'php_selector', 1, 99);
        $runtime = PhpRuntime::forSelector($selector);
        QuotaService::assertAllowedPhp($user, $runtime, $source === 'new');

        $laravelKey = '';
        if ($source === 'new') {
            $laravelKey = (string) ($input['laravel'] ?? '');
            QuotaService::assertAllowedLaravel($user, $laravelKey);
            if (!PhpRuntime::supportsLaravel((string) $runtime['version'], $laravelKey)) {
                throw new DalmException(
                    'php_laravel_incompatible',
                    'This Laravel version is not compatible with the selected PHP version.',
                    400
                );
            }
        }

        $gitUrl = '';
        $gitBranch = '';
        $gitToken = '';
        $appPath = '';
        $publicPath = '';

        if ($source === 'git') {
            $gitUrl = Validate::gitUrl($input['git_url'] ?? '');
            $gitBranch = Validate::branch($input['git_branch'] ?? 'main');
            $gitToken = (string) ($input['git_token'] ?? '');
            if (strlen($gitToken) > 500 || str_contains($gitToken, "\0")) {
                throw new DalmException('invalid_git_token', 'Invalid Git access token.', 400);
            }
            if (!Config::get('git.allow_ssh', false) && str_starts_with($gitUrl, 'git@')) {
                throw new DalmException('git_ssh_disabled', 'SSH Git URLs are not enabled.', 400);
            }
            $appPath = Paths::projectRoot((string) $user['da_username'], $domain, $slug);
            $publicPath = $appPath . '/public';
        } elseif ($source === 'import') {
            $appPath = self::validateImportPath((string) $user['da_username'], $domain, (string) ($input['path'] ?? ''));
            $publicPath = $appPath . '/public';
        } else {
            $appPath = Paths::projectRoot((string) $user['da_username'], $domain, $slug);
            $publicPath = $appPath . '/public';
        }

        if (ProjectRepository::slugConflict($domain, $slug)) {
            throw new DalmException('slug_in_use', 'This project folder is already in use for the domain.', 409);
        }

        $projectId = Ids::uuid();
        $project = [
            'id' => $projectId,
            'user_id' => (int) $user['id'],
            'name' => $name,
            'slug' => $slug,
            'domain' => $domain,
            'subdomain' => $subdomain,
            'docroot_mode' => $subdomain === '' ? 'custom_docroot' : 'subdomain_override',
            'app_path' => $appPath,
            'public_path' => $publicPath,
            'php_selector' => (int) $runtime['selector'],
            'php_version' => (string) $runtime['version'],
            'php_binary' => (string) $runtime['binary'],
            'laravel_version' => $laravelKey,
            'source' => $source,
            'git_url' => $gitUrl,
            'git_branch' => $gitBranch,
            'status' => 'provisioning',
            'quota_counted' => 1,
            'operation_state' => 'idle',
        ];

        try {
            Database::transaction(static function () use ($user, $project): void {
                QuotaService::assertCanCreate($user);
                ProjectRepository::insert($project);
            });
        } catch (\PDOException $e) {
            if (str_contains($e->getMessage(), 'UNIQUE constraint failed')) {
                throw new DalmException('project_conflict', 'This project folder or domain is already in use.', 409);
            }
            throw $e;
        }

        try {
            if ($source === 'git' && $gitToken !== '') {
                Secrets::put($projectId, 'git_token', $gitToken);
            }
        } catch (Throwable $e) {
            ProjectRepository::update($projectId, [
                'status' => 'failed',
                'quota_counted' => 0,
                'last_error' => 'Unable to store Git credentials: ' . $e->getMessage(),
            ]);
            throw $e;
        }

        $jobType = match ($source) {
            'git' => 'provision_git',
            'import' => 'provision_import',
            default => 'provision_new',
        };

        try {
            $job = JobService::submit($user, $projectId, $jobType, [
                'source' => $source,
            ], 'create:' . $projectId);
        } catch (Throwable $e) {
            ProjectRepository::update($projectId, [
                'status' => 'failed',
                'quota_counted' => 0,
                'last_error' => 'Unable to queue provisioning: ' . $e->getMessage(),
            ]);
            throw $e;
        }

        AuditService::log($user, 'project.create', 'project', $projectId, 'ok', [
            'source' => $source,
            'domain' => $domain,
            'subdomain' => $subdomain,
            'php' => $runtime['version'],
            'laravel' => $laravelKey,
        ]);

        return [
            'project' => ProjectRepository::findForUser($projectId, (int) $user['id']),
            'job' => $job,
        ];
    }

    /**
     * @param array<string,mixed> $user
     * @param array<string,mixed> $input
     * @return array{project:array<string,mixed>,job:array<string,mixed>}
     */
    public static function import(array $user, array $input): array
    {
        $input['source'] = 'import';
        return self::create($user, $input);
    }

    /**
     * @param array<string,mixed> $user
     * @return array<string,mixed>
     */
    public static function delete(array $user, string $projectId, string $confirmName): array
    {
        $project = ProjectRepository::findForUser($projectId, (int) $user['id']);
        if (!hash_equals((string) $project['name'], $confirmName)) {
            throw new DalmException('confirm_mismatch', 'Type the project name exactly to confirm deletion.', 400);
        }
        if (in_array((string) $project['status'], ['deleting', 'deleted'], true)) {
            throw new DalmException('already_deleting', 'This project is already being deleted.', 400);
        }

        WorkerService::stopForProject($projectId);
        ScheduleService::stopForProject($projectId);
        ProjectRepository::update($projectId, ['status' => 'deleting', 'last_error' => '']);

        $job = JobService::submit($user, $projectId, 'delete_project', [], 'delete:' . $projectId);
        AuditService::log($user, 'project.delete.request', 'project', $projectId, 'ok');

        return ['project' => ProjectRepository::findForUser($projectId, (int) $user['id']), 'job' => $job];
    }

    /**
     * @param array<string,mixed> $user
     * @return array<string,mixed>
     */
    public static function repair(array $user, string $projectId): array
    {
        $project = ProjectRepository::findForUser($projectId, (int) $user['id']);
        ProjectRepository::update($projectId, ['status' => 'repairing', 'operation_state' => 'repair']);
        $job = JobService::submit($user, $projectId, 'repair_project', [], 'repair:' . $projectId . ':' . time());
        AuditService::log($user, 'project.repair', 'project', $projectId, 'ok');

        return ['project' => ProjectRepository::findForUser($projectId, (int) $user['id']), 'job' => $job];
    }

    /**
     * @param array<string,mixed> $user
     * @return array<string,mixed>
     */
    public static function setPhp(array $user, string $projectId, int $selector): array
    {
        $project = ProjectRepository::findForUser($projectId, (int) $user['id']);
        $runtime = PhpRuntime::forSelector($selector);
        QuotaService::assertAllowedPhp($user, $runtime, false);

        $major = explode('.', ltrim((string) $project['laravel_version'], 'v'))[0] ?? '';
        $catalog = PhpRuntime::laravelCatalog();
        if ($major !== '' && isset($catalog[$major]) && !PhpRuntime::supportsLaravel((string) $runtime['version'], $major)) {
            throw new DalmException(
                'php_laravel_incompatible',
                'This PHP version is not compatible with the project Laravel version.',
                400
            );
        }

        $username = (string) $user['da_username'];
        $domain = (string) $project['domain'];
        $subdomain = (string) $project['subdomain'];
        $domainConf = Paths::domainConf($username, $domain);
        $backup = null;
        $mode = 0640;
        $uid = null;
        $gid = null;

        if ($subdomain !== '') {
            $overridePath = DomainOverride::path($username, $domain);
            $oldOverride = is_file($overridePath) && !is_link($overridePath)
                ? (string) file_get_contents($overridePath)
                : null;
            try {
                DomainOverride::set($username, $domain, $subdomain, ['php1_select' => (string) $selector]);
                WebServer::applyDomain($domain, $username);
            } catch (Throwable $e) {
                $dir = posix_getpwnam('diradmin');
                $owner = is_array($dir) ? (int) $dir['uid'] : null;
                $group = is_array($dir) ? (int) $dir['gid'] : null;
                if ($oldOverride === null) {
                    @unlink($overridePath);
                } else {
                    FileOps::writeRootFile($overridePath, $oldOverride, $owner, $group, 0640);
                }
                try {
                    WebServer::applyDomain($domain, $username);
                } catch (Throwable) {
                }
                throw $e;
            }
        } else {
            if (is_file($domainConf)) {
                $backup = FileOps::backupFile($domainConf);
                $uid = fileowner($domainConf) ?: null;
                $gid = filegroup($domainConf) ?: null;
                $mode = fileperms($domainConf) & 0777;
            }

            try {
                try {
                    DaApi::setDomainPhp($username, $domain, $selector);
                } catch (Throwable $e) {
                    Logger::system('warning', 'DirectAdmin PHP selector API failed, falling back to domain.conf', [
                        'user' => $username,
                        'domain' => $domain,
                        'error' => $e->getMessage(),
                    ]);
                    KeyValueFile::setLine($domainConf, 'php1_select', (string) $selector, $uid, $gid, $mode ?: 0640);
                }

                WebServer::applyDomain($domain, $username);
            } catch (Throwable $applyError) {
                if ($backup !== null) {
                    FileOps::restoreFile($domainConf, $backup);
                    try {
                        WebServer::applyDomain($domain, $username);
                    } catch (Throwable) {
                    }
                }
                throw new DalmException(
                    'php_change_failed',
                    'Unable to apply the PHP version: ' . $applyError->getMessage(),
                    500
                );
            }

            if ($backup !== null && is_file($backup)) {
                @unlink($backup);
            }
        }

        ProjectRepository::update($projectId, [
            'php_selector' => (int) $runtime['selector'],
            'php_version' => (string) $runtime['version'],
            'php_binary' => (string) $runtime['binary'],
            'last_error' => '',
        ]);

        $fresh = ProjectRepository::findForUser($projectId, (int) $user['id']);
        WorkerService::rewriteForProject($fresh, $user);
        ScheduleService::rewriteForProject($fresh, $user);

        AuditService::log($user, 'project.php_change', 'project', $projectId, 'ok', [
            'php' => $runtime['version'],
            'selector' => $selector,
        ]);

        return ProjectRepository::findForUser($projectId, (int) $user['id']);
    }

    /**
     * @param array<string,mixed> $user
     * @return array<string,string>
     */
    public static function envGet(array $user, string $projectId, bool $reveal = false): array
    {
        $project = ProjectRepository::findForUser($projectId, (int) $user['id']);
        $path = (string) $project['app_path'] . '/.env';
        Paths::assertNotSymlink($path);
        if (!is_file($path)) {
            return [];
        }
        $pw = posix_getpwnam((string) $user['da_username']);
        if (!is_array($pw) || fileowner($path) !== (int) $pw['uid']) {
            throw new DalmException('env_owner', 'The .env file is not owned by the hosting account.', 403);
        }
        $data = $reveal ? EnvFile::read($path) : EnvFile::masked($path);
        if ($reveal) {
            AuditService::log($user, 'project.env_reveal', 'project', $projectId, 'ok');
        }
        return $data;
    }

    /**
     * @param array<string,mixed> $user
     * @param array<string,string> $entries
     * @param list<string> $remove
     */
    public static function envSave(array $user, string $projectId, array $entries, array $remove = []): void
    {
        $project = ProjectRepository::findForUser($projectId, (int) $user['id']);
        foreach (array_keys($entries) as $key) {
            if (strtoupper((string) $key) === 'APP_KEY') {
                throw new DalmException('app_key_protected', 'APP_KEY cannot be edited directly. Use the repair action to regenerate it.', 403);
            }
        }
        if (in_array('APP_KEY', array_map('strtoupper', $remove), true)) {
            throw new DalmException('app_key_protected', 'APP_KEY cannot be removed directly.', 403);
        }

        EnvFile::save(
            (string) $user['da_username'],
            (string) $project['app_path'] . '/.env',
            $entries,
            $remove
        );

        AuditService::log($user, 'project.env_update', 'project', $projectId, 'ok', [
            'keys' => array_keys($entries),
            'removed' => $remove,
        ]);
    }

    /**
     * @return list<array<string,mixed>>
     */
    public static function logsList(array $user, string $projectId): array
    {
        $project = ProjectRepository::findForUser($projectId, (int) $user['id']);
        $areas = [
            'app' => (string) $project['app_path'] . '/storage/logs',
            'manager' => Paths::logDir((string) $user['da_username']) . '/' . $projectId,
        ];

        $out = [];
        foreach ($areas as $area => $dir) {
            if (!is_dir($dir)) {
                continue;
            }
            foreach (glob($dir . '/*') ?: [] as $file) {
                if (!is_file($file) || is_link($file)) {
                    continue;
                }
                $name = basename($file);
                if (!preg_match('/^[A-Za-z0-9._-]+\.(log|txt)$/', $name)) {
                    continue;
                }
                $out[] = [
                    'area' => $area,
                    'file' => $name,
                    'size' => filesize($file) ?: 0,
                    'modified' => filemtime($file) ?: 0,
                ];
            }
        }

        usort($out, static fn (array $a, array $b): int => $b['modified'] <=> $a['modified']);
        return $out;
    }

    /**
     * @return array{content:string,file:string}
     */
    public static function logTail(array $user, string $projectId, string $area, string $file, int $bytes = 131072): array
    {
        $project = ProjectRepository::findForUser($projectId, (int) $user['id']);
        if (!in_array($area, ['app', 'manager'], true)) {
            throw new DalmException('invalid_log_area', 'Invalid log area.', 400);
        }
        if (!preg_match('/^[A-Za-z0-9._-]+\.(log|txt)$/', $file)) {
            throw new DalmException('invalid_log_file', 'Invalid log file.', 400);
        }

        $base = $area === 'app'
            ? (string) $project['app_path'] . '/storage/logs'
            : Paths::logDir((string) $user['da_username']) . '/' . $projectId;
        $path = $base . '/' . $file;
        Paths::assertInside($path, $base);
        Paths::assertNotSymlink($path);

        $pw = posix_getpwnam((string) $user['da_username']);
        if (!is_file($path) || !is_array($pw) || fileowner($path) !== (int) $pw['uid']) {
            throw new DalmException('log_missing', 'Log file not found.', 404);
        }

        return ['content' => FileOps::tail($path, max(1024, min(1048576, $bytes))), 'file' => $file];
    }

    /**
     * @param array<string,mixed> $user
     * @return array<string,mixed>
     */
    public static function userView(array $user): array
    {
        $limits = PackageRepository::effectiveLimits($user);
        $allowedPhp = PhpRuntime::publicList((array) $limits['allowed_php']);

        return [
            'user' => [
                'username' => (string) $user['da_username'],
                'usertype' => (string) $user['usertype'],
                'package' => (string) $user['package'],
                'status' => (string) $user['status'],
            ],
            'limits' => $limits,
            'plugin_enabled' => DaUser::pluginAllowed((string) $user['da_username'], (string) Config::get('plugin.name')),
            'php_versions' => $allowedPhp,
            'laravel_versions' => PhpRuntime::laravelCatalog(),
            'domains' => DaUser::domains((string) $user['da_username']),
            'project_count' => ProjectRepository::countForUser((int) $user['id']),
            'webserver' => WebServer::detect(),
        ];
    }

    /**
     * @param array<string,mixed> $user
     */
    public static function suspendOrphanForUser(array $user): void
    {
        $projects = ProjectRepository::listForUser((int) $user['id']);
        foreach ($projects as $project) {
            WorkerService::removeForProject((string) $project['id']);
            ScheduleService::removeForProject((string) $project['id']);
            ProjectRepository::update((string) $project['id'], ['status' => 'orphaned', 'quota_counted' => 0]);
        }
    }

    /**
     * @param array<string,mixed> $user
     */
    public static function removeForDomain(string $username, string $domain): void
    {
        foreach (ProjectRepository::forUser($username) as $project) {
            if ((string) $project['domain'] !== $domain) {
                continue;
            }
            WorkerService::removeForProject((string) $project['id']);
            ScheduleService::removeForProject((string) $project['id']);
            ProjectRepository::update((string) $project['id'], ['status' => 'orphaned', 'quota_counted' => 0]);
        }
    }

    /**
     * @param array<string,mixed> $user
     */
    public static function removeSubdomain(string $username, string $domain, string $subdomain): void
    {
        foreach (ProjectRepository::forUser($username) as $project) {
            if ((string) $project['domain'] === $domain && (string) $project['subdomain'] === $subdomain) {
                WorkerService::removeForProject((string) $project['id']);
                ScheduleService::removeForProject((string) $project['id']);
                ProjectRepository::update((string) $project['id'], ['status' => 'orphaned', 'quota_counted' => 0]);
            }
        }
        DomainOverride::remove($username, $domain, $subdomain);
    }

    /**
     * @param array<string,mixed> $user
     */
    public static function renameDomain(string $username, string $oldDomain, string $newDomain): void
    {
        foreach (ProjectRepository::forUser($username) as $project) {
            if ((string) $project['domain'] !== $oldDomain) {
                continue;
            }
            $slug = (string) $project['slug'];
            $oldRoot = Paths::normalize(Paths::domainRoot($username, $oldDomain));
            $oldApp = Paths::normalize((string) $project['app_path']);
            if (Paths::isInside($oldApp, $oldRoot)) {
                $suffix = ltrim(substr($oldApp, strlen($oldRoot)), '/');
                $appPath = Paths::domainRoot($username, $newDomain) . ($suffix !== '' ? '/' . $suffix : '');
            } else {
                $appPath = Paths::projectRoot($username, $newDomain, $slug);
            }
            ProjectRepository::update((string) $project['id'], [
                'domain' => $newDomain,
                'app_path' => $appPath,
                'public_path' => $appPath . '/public',
                'status' => 'repairing',
            ]);
            try {
                $fresh = ProjectRepository::find((string) $project['id']);
                $user = self::userByUsername($username);
                WorkerService::rewriteForProject($fresh, $user);
                ScheduleService::rewriteForProject($fresh, $user);
                WebServer::applyDomain($newDomain, $username);
            } catch (Throwable $e) {
                Logger::system('error', 'Domain rename repair failed', [
                    'user' => $username, 'old' => $oldDomain, 'new' => $newDomain, 'error' => $e->getMessage(),
                ]);
            }
        }
    }

    /**
     * @return array<string,mixed>
     */
    private static function userByUsername(string $username): array
    {
        $stmt = Database::pdo()->prepare('SELECT * FROM users WHERE da_username = ? LIMIT 1');
        $stmt->execute([$username]);
        $user = $stmt->fetch();
        if (!$user) {
            throw new DalmException('user_missing', 'User not found.', 404);
        }
        $da = DaUser::load($username);
        $user['home'] = (string) $da['home'];
        $user['uid'] = (int) $da['uid'];
        $user['gid'] = (int) $da['gid'];
        $user['usertype'] = (string) $da['usertype'];
        $user['package'] = (string) $da['package'];
        return $user;
    }

    private static function validateImportPath(string $username, string $domain, string $path): string
    {
        $home = Paths::home($username);
        $domainRoot = Paths::domainRoot($username, $domain);

        if ($path === '') {
            throw new DalmException('import_path_required', 'An import path is required.', 400);
        }

        if (!str_starts_with($path, '/')) {
            $path = $home . '/' . ltrim($path, '/');
        }

        if (is_link($path)) {
            throw new DalmException('import_symlink', 'The import path must not be a symbolic link.', 403);
        }

        $real = realpath($path);
        if ($real === false || !is_dir($real)) {
            throw new DalmException('import_path_missing', 'The import path does not exist.', 404);
        }
        if (!Paths::isInside($real, $domainRoot)) {
            throw new DalmException('import_outside', 'The import path must be inside the selected domain directory.', 403);
        }
        if (!Paths::isInside($real, $home)) {
            throw new DalmException('import_outside', 'The import path is outside the account home.', 403);
        }
        if (in_array(Paths::normalize($real), [
            Paths::normalize($domainRoot),
            Paths::normalize($domainRoot . '/public_html'),
            Paths::normalize($domainRoot . '/private_html'),
        ], true)) {
            throw new DalmException(
                'import_domain_root',
                'Import the Laravel application from a subdirectory; the domain root and public_html cannot be used as the application root.',
                400
            );
        }

        return rtrim($real, '/');
    }
}
