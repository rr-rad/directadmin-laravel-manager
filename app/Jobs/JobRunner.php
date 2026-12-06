<?php
declare(strict_types=1);

namespace Dalm\Jobs;

use Dalm\Audit\AuditService;
use Dalm\Core\Config;
use Dalm\Core\DalmException;
use Dalm\Core\Database;
use Dalm\Core\FileOps;
use Dalm\Core\Logger;
use Dalm\Core\Paths;
use Dalm\Core\ProcessRunner;
use Dalm\Core\Validate;
use Dalm\DirectAdmin\DaApi;
use Dalm\DirectAdmin\DaUser;
use Dalm\DirectAdmin\PackageRepository;
use Dalm\DirectAdmin\PhpRuntime;
use Dalm\DirectAdmin\WebServer;
use Dalm\Git\GitService;
use Dalm\Projects\BackupService;
use Dalm\Projects\EnvFile;
use Dalm\Projects\Permissions;
use Dalm\Projects\ProjectRepository;
use Dalm\Queue\WorkerService;
use Dalm\Schedule\ScheduleService;
use Dalm\Security\Secrets;
use Throwable;

final class JobRunner
{
    public function run(string $jobId): void
    {
        Database::reset();

        $stmt = Database::pdo()->prepare('SELECT * FROM jobs WHERE id = ? LIMIT 1');
        $stmt->execute([$jobId]);
        $job = $stmt->fetch();
        if (!$job || !in_array((string) $job['status'], ['queued', 'starting'], true)) {
            return;
        }

        $project = null;
        if (!empty($job['project_id'])) {
            try {
                $project = ProjectRepository::find((string) $job['project_id']);
            } catch (Throwable) {
                JobService::markFinished($jobId, 'failed', 1, 'Project no longer exists.');
                return;
            }
        }

        $lock = null;
        if ($project !== null) {
            $lockDir = (string) Config::get('daemon.lock_dir');
            if (!is_dir($lockDir)) {
                @mkdir($lockDir, 0700, true);
            }
            $lockPath = $lockDir . '/project-' . $project['id'] . '.lock';
            $lock = @fopen($lockPath, 'c');
            if (!is_resource($lock) || !flock($lock, LOCK_EX | LOCK_NB)) {
                if (is_resource($lock)) {
                    fclose($lock);
                }
                JobService::requeue($jobId, 15);
                return;
            }
        }

        // Jobs are always executed as the project owner. Administrators may
        // enqueue a repair for another user, but never run commands as admin.
        $user = $this->loadUser($project !== null ? (int) $project['user_id'] : (int) $job['user_id']);
        $logPath = '';
        if ($project !== null) {
            $prepared = JobService::prepareLog($jobId, $project, $user);
            $logPath = $prepared['log_path'];
        } else {
            $logPath = Paths::logDir((string) $user['da_username']) . '/system-' . $jobId . '.log';
            if (!is_dir(dirname($logPath))) {
                FileOps::mkdirAsUser((string) $user['da_username'], dirname($logPath), 0750);
            }
            if (!is_file($logPath)) {
                FileOps::writeUserFile((string) $user['da_username'], $logPath, '', 0640);
            }
        }

        JobService::markRunning($jobId, $logPath);
        $this->log($user, $logPath, '[' . date('c') . '] Job ' . $job['type'] . ' started');

        $exit = 0;
        try {
            $this->dispatch($job, $project, $user, $logPath);
            JobService::markFinished($jobId, 'succeeded', 0);
            $this->log($user, $logPath, '[' . date('c') . '] Job succeeded');
            AuditService::log($user, 'job.succeeded', 'project', (string) ($job['project_id'] ?? ''), 'ok', [
                'job' => $jobId,
                'type' => $job['type'],
            ]);
        } catch (Throwable $e) {
            $exit = 1;
            $message = $e instanceof DalmException
                ? $e->getMessage()
                : 'Internal error: ' . $e->getMessage();
            $this->log($user, $logPath, '[' . date('c') . '] ERROR: ' . $message);
            Logger::system('error', 'Job failed', [
                'job' => $jobId,
                'type' => $job['type'],
                'error' => $e->getMessage(),
            ]);
            JobService::markFinished($jobId, 'failed', 1, $message);
            if ($project !== null) {
                $this->markProjectFailure($project, $message, (string) $job['type']);
            }
            AuditService::log($user, 'job.failed', 'project', (string) ($job['project_id'] ?? ''), 'error', [
                'job' => $jobId,
                'type' => $job['type'],
                'error' => $message,
            ]);
        } finally {
            if (is_resource($lock)) {
                flock($lock, LOCK_UN);
                fclose($lock);
            }
        }
    }

    /**
     * @param array<string,mixed> $job
     * @param array<string,mixed>|null $project
     * @param array<string,mixed> $user
     */
    private function dispatch(array $job, ?array $project, array $user, string $logPath): void
    {
        $type = (string) $job['type'];
        $payload = json_decode((string) $job['payload'], true);
        if (!is_array($payload)) {
            $payload = [];
        }

        if ($project === null && !in_array($type, ['backup_create'], true)) {
            throw new DalmException('project_required', 'This job requires a project.', 400);
        }

        switch ($type) {
            case 'provision_new':
                $this->provisionNew($project, $user, $logPath);
                break;
            case 'provision_git':
                $this->provisionGit($project, $user, $logPath);
                break;
            case 'provision_import':
                $this->provisionImport($project, $user, $logPath);
                break;
            case 'repair_project':
                $this->repair($project, $user, $logPath);
                break;
            case 'delete_project':
                $this->delete($project, $user, $logPath);
                break;
            case 'backup_create':
                $backup = BackupService::create($project, $user);
                $this->log($user, $logPath, 'Backup created: ' . $backup['name']);
                break;
            case 'composer_install':
            case 'composer_update':
            case 'composer_require':
            case 'composer_dump':
                $this->composerJob($project, $user, $logPath, $type, $payload);
                break;
            case 'artisan':
                $this->artisanJob($project, $user, $logPath, $payload);
                break;
            case 'git_deploy':
                $this->gitDeploy($project, $user, $logPath);
                break;
            default:
                throw new DalmException('invalid_job', 'Unknown job type.', 400);
        }
    }

    /**
     * @param array<string,mixed> $project
     * @param array<string,mixed> $user
     */
    private function provisionNew(array $project, array $user, string $logPath): void
    {
        $app = (string) $project['app_path'];
        $parent = dirname($app);
        FileOps::mkdirAsUser((string) $user['da_username'], $parent, 0711);
        @chmod($parent, 0711);

        if (is_dir($app)) {
            if (is_link($app)) {
                throw new DalmException('target_symlink', 'The application directory must not be a symbolic link.', 400);
            }
            if (count(scandir($app) ?: []) > 2) {
                throw new DalmException('target_exists', 'The application directory already exists and is not empty.', 400);
            }
            @rmdir($app);
        }

        $laravel = (string) $project['laravel_version'];
        $catalog = PhpRuntime::laravelCatalog();
        if (!isset($catalog[$laravel])) {
            throw new DalmException('laravel_unknown', 'Unknown Laravel version.', 400);
        }

        $constraint = (string) $catalog[$laravel]['constraint'];
        $this->log($user, $logPath, 'Creating Laravel ' . $laravel . ' project.');

        $this->composerRun($project, $user, [
            'create-project',
            'laravel/laravel:' . $constraint,
            $app,
            '--no-interaction',
            '--prefer-dist',
            '--no-progress',
        ], $logPath, 900, $parent);

        $this->finalizeApp($project, $user, $logPath, true);
        $this->markActive($project, $user);
    }

    /**
     * @param array<string,mixed> $project
     * @param array<string,mixed> $user
     */
    private function provisionGit(array $project, array $user, string $logPath): void
    {
        $app = (string) $project['app_path'];
        $parent = dirname($app);
        FileOps::mkdirAsUser((string) $user['da_username'], $parent, 0711);
        @chmod($parent, 0711);

        if (is_dir($app)) {
            if (is_link($app)) {
                throw new DalmException('target_symlink', 'The application directory must not be a symbolic link.', 400);
            }
            if (count(scandir($app) ?: []) > 2) {
                throw new DalmException('target_exists', 'The application directory already exists and is not empty.', 400);
            }
            @rmdir($app);
        }

        $token = Secrets::get((string) $project['id'], 'git_token') ?? '';
        $url = (string) $project['git_url'];
        $branch = (string) ($project['git_branch'] ?: 'main');

        $this->log($user, $logPath, 'Cloning ' . $url . ' (' . $branch . ').');
        $result = GitService::clone(
            (string) $user['da_username'],
            $url,
            $branch,
            $app,
            $token,
            900
        );
        if ($result['exit_code'] !== 0) {
            throw new DalmException('git_clone_failed', 'Git clone failed: ' . trim($result['stderr']), 500);
        }

        GitService::sanitizeRemote((string) $user['da_username'], $app, $url);

        if (!is_file($app . '/composer.json')) {
            throw new DalmException('composer_json_missing', 'The repository does not contain composer.json.', 400);
        }

        $this->log($user, $logPath, 'Installing Composer dependencies.');
        $this->composerRun($project, $user, [
            'install', '--no-interaction', '--prefer-dist', '--no-progress',
        ], $logPath, 900, $app);

        $this->finalizeApp($project, $user, $logPath, false);
        $this->markActive($project, $user);
    }

    /**
     * @param array<string,mixed> $project
     * @param array<string,mixed> $user
     */
    private function provisionImport(array $project, array $user, string $logPath): void
    {
        $app = (string) $project['app_path'];
        $home = Paths::home((string) $user['da_username']);
        $app = Paths::assertInside($app, $home . '/domains');
        if (!is_dir($app) || is_link($app)) {
            throw new DalmException('import_path', 'The import path is not a valid directory.', 400);
        }
        foreach (['artisan', 'composer.json', 'public/index.php'] as $required) {
            if (!is_file($app . '/' . $required)) {
                throw new DalmException('import_invalid', 'The import path is missing ' . $required . '.', 400);
            }
        }

        $pw = posix_getpwnam((string) $user['da_username']);
        if (!is_array($pw) || fileowner($app) !== (int) $pw['uid']) {
            throw new DalmException('import_owner', 'The import path must be owned by the hosting account.', 403);
        }

        if (!is_file($app . '/vendor/autoload.php')) {
            $this->log($user, $logPath, 'Installing Composer dependencies.');
            $this->composerRun($project, $user, [
                'install', '--no-interaction', '--prefer-dist', '--no-progress',
            ], $logPath, 900, $app);
        }

        $this->finalizeApp($project, $user, $logPath, false);
        $this->markActive($project, $user);
    }

    /**
     * @param array<string,mixed> $project
     * @param array<string,mixed> $user
     */
    private function repair(array $project, array $user, string $logPath): void
    {
        $this->log($user, $logPath, 'Repairing project permissions, .env, storage link and document root.');
        $this->finalizeApp($project, $user, $logPath, false);
        WorkerService::startEnabledForProject((string) $project['id']);
        ScheduleService::startIfEnabled((string) $project['id']);

        $current = ProjectRepository::find((string) $project['id']);
        $status = (string) $current['status'] === 'repairing' ? 'active' : (string) $current['status'];
        ProjectRepository::update((string) $project['id'], [
            'status' => $status,
            'last_error' => '',
            'last_health_at' => time(),
        ]);
    }

    /**
     * @param array<string,mixed> $project
     * @param array<string,mixed> $user
     */
    private function delete(array $project, array $user, string $logPath): void
    {
        $this->log($user, $logPath, 'Stopping workers and scheduler.');
        WorkerService::removeForProject((string) $project['id']);
        ScheduleService::removeForProject((string) $project['id']);

        $this->log($user, $logPath, 'Removing managed document root configuration.');
        WebServer::removeProject($project);

        $app = (string) $project['app_path'];
        $home = Paths::home((string) $user['da_username']);
        $app = Paths::assertInside($app, $home . '/domains');
        $domainRoot = Paths::domainRoot((string) $user['da_username'], (string) $project['domain']);
        $publicHtml = $domainRoot . '/public_html';
        if (
            Paths::normalize($app) === Paths::normalize($domainRoot)
            || Paths::normalize($app) === Paths::normalize($publicHtml)
            || Paths::normalize($app) === Paths::normalize($domainRoot . '/private_html')
            || Paths::isInside($publicHtml, $app)
        ) {
            throw new DalmException(
                'delete_path_overlap',
                'The project path overlaps the domain root or public_html; refusing to quarantine it.',
                400
            );
        }

        if (file_exists($app)) {
            if (is_link($app)) {
                @unlink($app);
            } else {
                $trash = Paths::trashDir((string) $user['da_username']);
                FileOps::mkdirAsUser((string) $user['da_username'], $trash, 0700);
                $target = $trash . '/' . $project['id'] . '-' . date('YmdHis');
                $this->log($user, $logPath, 'Quarantining application files.');
                if (!@rename($app, $target)) {
                    throw new DalmException('delete_quarantine', 'Unable to quarantine the application directory.', 500);
                }
            }
        }

        Secrets::delete((string) $project['id'], 'git_token');
        ProjectRepository::softDelete((string) $project['id']);
        $this->log($user, $logPath, 'Project deleted. Files are kept in quarantine.');
    }

    /**
     * @param array<string,mixed> $project
     * @param array<string,mixed> $user
     * @param array<string,mixed> $payload
     */
    private function composerJob(array $project, array $user, string $logPath, string $type, array $payload): void
    {
        $app = (string) $project['app_path'];
        $args = match ($type) {
            'composer_install' => ['install', '--no-interaction', '--prefer-dist', '--no-progress'],
            'composer_update' => ['update', '--no-interaction', '--prefer-dist', '--no-progress'],
            'composer_dump' => ['dump-autoload', '--optimize'],
            'composer_require' => $this->composerRequireArgs($payload),
            default => throw new DalmException('invalid_job', 'Invalid Composer job.', 400),
        };

        $timeout = (int) Config::get('jobs.timeouts.' . $type, 900);
        $this->log($user, $logPath, 'Running composer ' . implode(' ', $args));
        $this->composerRun($project, $user, $args, $logPath, $timeout, $app);
        $this->health($project, $user, $logPath);
        ProjectRepository::update((string) $project['id'], ['last_health_at' => time(), 'last_error' => '']);
    }

    /**
     * @param array<string,mixed> $payload
     * @return list<string>
     */
    private function composerRequireArgs(array $payload): array
    {
        $package = (string) ($payload['package'] ?? '');
        $constraint = (string) ($payload['constraint'] ?? '');
        if (!preg_match('#^[a-z0-9]([_.-]?[a-z0-9]+)*/[a-z0-9](([_.]?|-{0,2})[a-z0-9]+)*$#i', $package)) {
            throw new DalmException('invalid_package', 'Invalid Composer package name.', 400);
        }
        if ($constraint !== '' && !preg_match('/^[A-Za-z0-9\\^~<>=.*| ,_-]{1,80}$/', $constraint)) {
            throw new DalmException('invalid_constraint', 'Invalid Composer version constraint.', 400);
        }

        $target = $constraint === '' ? $package : $package . ':' . $constraint;
        return ['require', $target, '--no-interaction', '--no-progress'];
    }

    /**
     * @param array<string,mixed> $project
     * @param array<string,mixed> $user
     * @param array<string,mixed> $payload
     */
    private function artisanJob(array $project, array $user, string $logPath, array $payload): void
    {
        $command = (string) ($payload['command'] ?? '');
        $map = [
            'migrate' => ['migrate', '--force'],
            'migrate_status' => ['migrate:status'],
            'cache_clear' => ['cache:clear'],
            'config_clear' => ['config:clear'],
            'config_cache' => ['config:cache'],
            'route_clear' => ['route:clear'],
            'route_cache' => ['route:cache'],
            'view_clear' => ['view:clear'],
            'optimize' => ['optimize'],
            'optimize_clear' => ['optimize:clear'],
            'storage_link' => ['storage:link', '--force'],
            'queue_restart' => ['queue:restart'],
        ];
        if (!isset($map[$command])) {
            throw new DalmException('invalid_artisan', 'This Artisan command is not allowed.', 400);
        }

        $args = array_merge($map[$command], ['--no-interaction']);
        $this->log($user, $logPath, 'Running php artisan ' . implode(' ', $args));
        $result = ProcessRunner::runAsUser(
            (string) $user['da_username'],
            array_merge([(string) $project['php_binary'], $project['app_path'] . '/artisan'], $args),
            (string) $project['app_path'],
            (int) Config::get('jobs.timeouts.artisan', 600),
            $this->baseEnv($user),
            $logPath
        );
        if ($result['exit_code'] !== 0) {
            throw new DalmException('artisan_failed', 'Artisan command failed. See the job log.', 500);
        }

        if ($command === 'queue_restart') {
            WorkerService::startEnabledForProject((string) $project['id']);
        }

        $this->health($project, $user, $logPath);
        ProjectRepository::update((string) $project['id'], ['last_health_at' => time(), 'last_error' => '']);
    }

    /**
     * @param array<string,mixed> $project
     * @param array<string,mixed> $user
     */
    private function gitDeploy(array $project, array $user, string $logPath): void
    {
        $app = (string) $project['app_path'];
        $token = Secrets::get((string) $project['id'], 'git_token') ?? '';
        $url = (string) $project['git_url'];
        if ($url === '') {
            throw new DalmException('git_url_missing', 'This project was not created from Git.', 400);
        }

        $this->log($user, $logPath, 'Pulling the latest Git revision.');
        $result = GitService::pull((string) $user['da_username'], $app, $url, $token, 900);
        if ($result['exit_code'] !== 0) {
            throw new DalmException('git_pull_failed', 'Git pull failed: ' . trim($result['stderr']), 500);
        }

        if (is_file($app . '/composer.json')) {
            $this->log($user, $logPath, 'Installing Composer dependencies.');
            $this->composerRun($project, $user, [
                'install', '--no-interaction', '--prefer-dist', '--no-progress',
            ], $logPath, 900, $app);
        }

        Permissions::apply((string) $user['da_username'], $app);
        $this->health($project, $user, $logPath);
        ProjectRepository::update((string) $project['id'], ['last_health_at' => time(), 'last_error' => '']);
    }

    /**
     * @param array<string,mixed> $project
     * @param array<string,mixed> $user
     */
    private function finalizeApp(array $project, array $user, string $logPath, bool $freshInstall): void
    {
        $app = (string) $project['app_path'];
        $username = (string) $user['da_username'];

        if (is_link($app)) {
            throw new DalmException('app_symlink', 'The application directory must not be a symbolic link.', 403);
        }
        if (!is_file($app . '/artisan') || !is_dir($app . '/public')) {
            throw new DalmException('app_invalid', 'The application does not contain artisan and public/.', 400);
        }

        foreach ([
            'storage',
            'storage/app',
            'storage/app/public',
            'storage/framework',
            'storage/framework/cache',
            'storage/framework/sessions',
            'storage/framework/views',
            'storage/logs',
            'bootstrap/cache',
        ] as $dir) {
            $path = $app . '/' . $dir;
            if (!is_dir($path)) {
                FileOps::mkdirAsUser($username, $path, 0770);
            }
        }

        $env = $app . '/.env';
        if (!is_file($env) && is_file($app . '/.env.example')) {
            FileOps::writeUserFile($username, $env, (string) file_get_contents($app . '/.env.example'), 0600);
        }
        if (!is_file($env)) {
            throw new DalmException('env_missing', 'The application does not contain an .env file.', 400);
        }

        $envData = EnvFile::read($env);
        if (($envData['DB_CONNECTION'] ?? '') === 'sqlite') {
            $dbFile = $app . '/database/database.sqlite';
            if (!is_file($dbFile)) {
                FileOps::writeUserFile($username, $dbFile, '', 0640);
            }
        }
        if (empty($envData['APP_KEY'])) {
            $this->log($user, $logPath, 'Generating APP_KEY.');
            $result = ProcessRunner::runAsUser(
                $username,
                [(string) $project['php_binary'], $app . '/artisan', 'key:generate', '--force', '--no-interaction'],
                $app,
                120,
                $this->baseEnv($user),
                $logPath
            );
            if ($result['exit_code'] !== 0) {
                throw new DalmException('app_key_failed', 'Unable to generate APP_KEY.', 500);
            }
        }

        Permissions::apply($username, $app);

        if (is_dir($app . '/public') && !is_link($app . '/public/storage')) {
            $this->log($user, $logPath, 'Creating public storage link.');
            ProcessRunner::runAsUser(
                $username,
                [(string) $project['php_binary'], $app . '/artisan', 'storage:link', '--force', '--no-interaction'],
                $app,
                120,
                $this->baseEnv($user),
                $logPath
            );
        }

        Permissions::apply($username, $app);

        $this->log($user, $logPath, 'Applying the DirectAdmin document root.');
        WebServer::applyProject([
            'id' => $project['id'],
            'domain' => $project['domain'],
            'subdomain' => $project['subdomain'],
            'slug' => $project['slug'],
            'user_name' => $username,
        ]);

        $this->health($project, $user, $logPath);
    }

    /**
     * @param array<string,mixed> $project
     * @param array<string,mixed> $user
     */
    private function markActive(array $project, array $user): void
    {
        $framework = $this->laravelVersion($project, $user);
        ProjectRepository::update((string) $project['id'], [
            'status' => 'active',
            'last_error' => '',
            'last_health_at' => time(),
            'laravel_version' => $framework !== '' ? $framework : $project['laravel_version'],
            'quota_counted' => 1,
        ]);
    }

    /**
     * @param array<string,mixed> $project
     * @param array<string,mixed> $user
     */
    private function health(array $project, array $user, string $logPath): void
    {
        $app = (string) $project['app_path'];
        if (!is_file($app . '/.env') || !is_file($app . '/public/index.php') || !is_file($app . '/artisan')) {
            throw new DalmException('health_failed', 'Project health check failed: required files are missing.', 500);
        }

        $result = ProcessRunner::runAsUser(
            (string) $user['da_username'],
            [(string) $project['php_binary'], $app . '/artisan', '--version'],
            $app,
            60,
            $this->baseEnv($user),
            $logPath
        );
        if ($result['exit_code'] !== 0) {
            throw new DalmException('health_artisan_failed', 'Project health check failed: artisan did not run.', 500);
        }
    }

    /**
     * @param array<string,mixed> $project
     * @param array<string,mixed> $user
     */
    private function laravelVersion(array $project, array $user): string
    {
        $app = (string) $project['app_path'];
        $result = ProcessRunner::runAsUser(
            (string) $user['da_username'],
            [(string) $project['php_binary'], $app . '/artisan', '--version'],
            $app,
            60,
            $this->baseEnv($user)
        );
        if (preg_match('/(\d+\.\d+(?:\.\d+)?)/', $result['stdout'], $m)) {
            return $m[1];
        }
        return '';
    }

    /**
     * @param array<string,mixed> $project
     * @param array<string,mixed> $user
     * @param list<string> $args
     */
    private function composerRun(
        array $project,
        array $user,
        array $args,
        string $logPath,
        int $timeout,
        string $cwd
    ): void {
        $composer = (string) Config::get('php.composer');
        if (!is_executable($composer)) {
            throw new DalmException('composer_missing', 'Composer was not found at ' . $composer . '.', 500);
        }

        $command = array_merge([(string) $project['php_binary'], $composer], $args);
        $result = ProcessRunner::runAsUser(
            (string) $user['da_username'],
            $command,
            $cwd,
            $timeout,
            $this->composerEnv($user),
            $logPath
        );

        if ($result['exit_code'] !== 0) {
            throw new DalmException(
                'composer_failed',
                'Composer failed with exit code ' . $result['exit_code'] . '. See the job log.',
                500
            );
        }
    }

    /**
     * @param array<string,mixed> $user
     * @return array<string,string>
     */
    private function baseEnv(array $user): array
    {
        return [
            'HOME' => (string) $user['home'],
            'USER' => (string) $user['da_username'],
            'LOGNAME' => (string) $user['da_username'],
            'PATH' => '/usr/local/bin:/usr/bin:/bin',
        ];
    }

    /**
     * @param array<string,mixed> $user
     * @return array<string,string>
     */
    private function composerEnv(array $user): array
    {
        $state = Paths::stateDir((string) $user['da_username']);
        $composerHome = $state . '/composer';
        if (!is_dir($composerHome)) {
            try {
                FileOps::mkdirAsUser((string) $user['da_username'], $composerHome, 0700);
            } catch (Throwable) {
            }
        }

        return array_merge($this->baseEnv($user), [
            'COMPOSER_HOME' => $composerHome,
            'COMPOSER_ALLOW_SUPERUSER' => '0',
            'COMPOSER_NO_INTERACTION' => '1',
            'COMPOSER_MEMORY_LIMIT' => '-1',
            'GIT_TERMINAL_PROMPT' => '0',
        ]);
    }

    /**
     * @param array<string,mixed> $user
     */
    private function log(array $user, string $logPath, string $message): void
    {
        if ($logPath !== '') {
            Logger::appendUserLog((string) $user['da_username'], $logPath, $message . "\n");
        }
    }

    /**
     * @return array<string,mixed>
     */
    private function loadUser(int $userId): array
    {
        $stmt = Database::pdo()->prepare('SELECT * FROM users WHERE id = ? LIMIT 1');
        $stmt->execute([$userId]);
        $user = $stmt->fetch();
        if (!$user) {
            throw new DalmException('user_missing', 'User not found.', 404);
        }

        $da = DaUser::load((string) $user['da_username']);
        $user['home'] = (string) $da['home'];
        $user['uid'] = (int) $da['uid'];
        $user['gid'] = (int) $da['gid'];
        $user['usertype'] = (string) $da['usertype'];
        $user['package'] = (string) $da['package'];
        $user['suspended'] = (bool) $da['suspended'];
        $user['limits'] = PackageRepository::effectiveLimits($user);

        return $user;
    }

    /**
     * @param array<string,mixed> $project
     */
    private function markProjectFailure(array $project, string $error, string $jobType): void
    {
        $fields = ['last_error' => $error];
        if (in_array($jobType, ['provision_new', 'provision_git', 'provision_import'], true)) {
            $fields['status'] = 'failed';
            $fields['quota_counted'] = 0;
        } elseif ($jobType === 'repair_project') {
            $fields['status'] = 'active';
        }
        ProjectRepository::update((string) $project['id'], $fields);
    }
}
