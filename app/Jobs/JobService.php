<?php
declare(strict_types=1);

namespace Dalm\Jobs;

use Dalm\Audit\AuditService;
use Dalm\Core\DalmException;
use Dalm\Core\Database;
use Dalm\Core\Ids;
use Dalm\Core\Logger;
use Dalm\Core\Paths;
use Dalm\Projects\ProjectRepository;

final class JobService
{
    public const TYPES = [
        'provision_new', 'provision_git', 'provision_import', 'repair_project',
        'delete_project', 'composer_install', 'composer_update', 'composer_require',
        'composer_dump', 'artisan', 'git_deploy', 'backup_create',
    ];

    /**
     * @param array<string,mixed> $user
     * @param array<string,mixed> $payload
     * @return array<string,mixed>
     */
    public static function submit(
        array $user,
        ?string $projectId,
        string $type,
        array $payload = [],
        string $idempotencyKey = ''
    ): array {
        if (!in_array($type, self::TYPES, true)) {
            throw new DalmException('invalid_job', 'Unknown job type.', 400);
        }

        if ($projectId !== null && $projectId !== '') {
            $project = ($user['usertype'] ?? 'user') === 'admin'
                ? ProjectRepository::find($projectId)
                : ProjectRepository::findForUser($projectId, (int) $user['id']);
            if (in_array((string) $project['status'], ['deleted', 'orphaned'], true)) {
                throw new DalmException('project_inactive', 'This project cannot accept new jobs.', 400);
            }
        }

        if ($idempotencyKey !== '') {
            $stmt = Database::pdo()->prepare('SELECT * FROM jobs WHERE idempotency_key = ? LIMIT 1');
            $stmt->execute([$idempotencyKey]);
            $existing = $stmt->fetch();
            if ($existing) {
                return ['id' => $existing['id'], 'status' => $existing['status'], 'reused' => true];
            }
        }

        $id = Ids::uuid();
        $now = time();
        $stmt = Database::pdo()->prepare(
            'INSERT INTO jobs(id, user_id, project_id, type, payload, status, available_at, idempotency_key, created_at)
             VALUES(?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([
            $id,
            (int) $user['id'],
            $projectId,
            $type,
            json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '{}',
            'queued',
            $now,
            $idempotencyKey,
            $now,
        ]);

        AuditService::log($user, 'job.submit', 'project', (string) ($projectId ?? ''), 'ok', [
            'job' => $id,
            'type' => $type,
        ]);

        return ['id' => $id, 'status' => 'queued', 'reused' => false];
    }

    /**
     * @param array<string,mixed> $user
     * @return array<string,mixed>
     */
    public static function status(array $user, string $jobId): array
    {
        $job = self::findForUser($jobId, $user);
        $log = '';
        if ((string) $job['log_path'] !== '') {
            $log = Logger::tail((string) $job['log_path'], (int) \Dalm\Core\Config::get('security.job_log_tail_bytes', 131072));
        }

        $job['log'] = $log;
        $job['payload'] = json_decode((string) $job['payload'], true) ?: [];
        return $job;
    }

    /**
     * @param array<string,mixed> $user
     * @return array<string,mixed>
     */
    public static function findForUser(string $jobId, array $user): array
    {
        $stmt = Database::pdo()->prepare('SELECT * FROM jobs WHERE id = ? LIMIT 1');
        $stmt->execute([$jobId]);
        $job = $stmt->fetch();
        if (!$job) {
            throw new DalmException('job_missing', 'Job not found.', 404);
        }
        if ((int) $job['user_id'] !== (int) $user['id'] && ($user['usertype'] ?? '') !== 'admin') {
            throw new DalmException('job_forbidden', 'You do not have access to this job.', 403);
        }
        return $job;
    }

    /**
     * @return list<array<string,mixed>>
     */
    public static function claimNext(int $limit = 1): array
    {
        $limit = max(1, min(10, $limit));
        $stmt = Database::pdo()->prepare(
            "SELECT * FROM jobs
             WHERE status = 'queued' AND available_at <= ?
               AND (project_id IS NULL OR project_id NOT IN (
                   SELECT project_id FROM jobs WHERE status IN ('starting','running') AND project_id IS NOT NULL
               ))
             ORDER BY created_at ASC LIMIT ?"
        );
        $stmt->execute([time(), $limit]);
        return $stmt->fetchAll();
    }

    public static function markDispatched(string $jobId): bool
    {
        $stmt = Database::pdo()->prepare(
            "UPDATE jobs SET status = 'starting', started_at = ? WHERE id = ? AND status = 'queued'"
        );
        $stmt->execute([time(), $jobId]);
        return $stmt->rowCount() === 1;
    }

    public static function markRunning(string $jobId, string $logPath): void
    {
        Database::pdo()->prepare(
            "UPDATE jobs SET status = 'running', started_at = COALESCE(started_at, ?), log_path = ? WHERE id = ? AND status IN ('queued','starting')"
        )->execute([time(), $logPath, $jobId]);
    }

    public static function markFinished(string $jobId, string $status, int $exitCode, string $error = ''): void
    {
        Database::pdo()->prepare(
            'UPDATE jobs SET status = ?, exit_code = ?, finished_at = ?, error = ? WHERE id = ?'
        )->execute([$status, $exitCode, time(), $error, $jobId]);
    }

    public static function requeue(string $jobId, int $delay = 10): void
    {
        Database::pdo()->prepare(
            "UPDATE jobs SET status = 'queued', available_at = ? WHERE id = ?"
        )->execute([time() + max(1, $delay), $jobId]);
    }

    /**
     * @return array{log_path:string}
     */
    public static function prepareLog(string $jobId, array $project, array $user): array
    {
        $dir = Paths::logDir((string) $user['da_username']) . '/' . $project['id'];
        if (!is_dir($dir)) {
            \Dalm\Core\FileOps::mkdirAsUser((string) $user['da_username'], $dir, 0750);
        }
        $path = $dir . '/job-' . $jobId . '.log';
        if (!is_file($path)) {
            \Dalm\Core\FileOps::writeUserFile((string) $user['da_username'], $path, '', 0640);
        }
        return ['log_path' => $path];
    }

    public static function recoverStale(): void
    {
        $stale = time() - 7200;
        Database::pdo()->prepare(
            "UPDATE jobs SET status = 'failed', exit_code = 1, finished_at = ?, error = 'Stale job recovered'
             WHERE status IN ('starting','running') AND started_at IS NOT NULL AND started_at < ?"
        )->execute([time(), $stale]);

        Database::pdo()->prepare(
            "UPDATE projects SET status = 'failed', quota_counted = 0, last_error = 'Provisioning timed out; run repair or delete the project.', updated_at = ?
             WHERE status = 'provisioning' AND created_at < ?
               AND id NOT IN (SELECT project_id FROM jobs WHERE status IN ('queued','running') AND project_id IS NOT NULL)"
        )->execute([time(), $stale]);
    }

    /**
     * @return list<array<string,mixed>>
     */
    public static function recentForProject(string $projectId, int $limit = 20): array
    {
        $stmt = Database::pdo()->prepare('SELECT * FROM jobs WHERE project_id = ? ORDER BY created_at DESC LIMIT ?');
        $stmt->execute([$projectId, max(1, min(100, $limit))]);
        return $stmt->fetchAll();
    }
}
