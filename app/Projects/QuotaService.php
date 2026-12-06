<?php
declare(strict_types=1);

namespace Dalm\Projects;

use Dalm\Core\DalmException;
use Dalm\Core\Database;
use Dalm\DirectAdmin\PackageRepository;
use Dalm\DirectAdmin\PhpRuntime;

final class QuotaService
{
    /**
     * Must be called inside a write transaction when creating a project.
     *
     * @param array<string,mixed> $user
     */
    public static function assertCanCreate(array $user): void
    {
        $limits = PackageRepository::effectiveLimits($user);
        $max = (int) $limits['max_projects'];

        if ($max === 0) {
            throw new DalmException('quota_disabled', 'Project creation is disabled for this account.', 403);
        }
        if ($max < 0) {
            return;
        }

        $count = ProjectRepository::countForUser((int) $user['id']);
        if ($count >= $max) {
            throw new DalmException('quota_projects', 'The maximum number of Laravel projects has been reached.', 403);
        }
    }

    /**
     * @param array<string,mixed> $user
     */
    public static function assertCanCreateWorker(array $user, string $projectId): void
    {
        $limits = PackageRepository::effectiveLimits($user);
        $perProject = (int) $limits['max_workers_per_project'];
        $perUser = (int) $limits['max_workers_per_user'];

        $stmt = Database::pdo()->prepare('SELECT COUNT(*) FROM workers WHERE project_id = ?');
        $stmt->execute([$projectId]);
        $projectCount = (int) $stmt->fetchColumn();
        if ($projectCount >= $perProject) {
            throw new DalmException('quota_workers_project', 'The maximum number of workers for this project has been reached.', 403);
        }

        $stmt = Database::pdo()->prepare(
            'SELECT COUNT(*) FROM workers w JOIN projects p ON p.id = w.project_id WHERE p.user_id = ? AND p.deleted_at IS NULL'
        );
        $stmt->execute([(int) $user['id']]);
        $userCount = (int) $stmt->fetchColumn();
        if ($userCount >= $perUser) {
            throw new DalmException('quota_workers_user', 'The maximum number of workers for this account has been reached.', 403);
        }
    }

    /**
     * @param array<string,mixed> $user
     */
    public static function assertAllowedPhp(array $user, array $runtime, bool $forNew = true): void
    {
        $limits = PackageRepository::effectiveLimits($user);
        $allowed = array_map('strval', (array) $limits['allowed_php']);
        if ($allowed !== [] && !in_array((string) $runtime['version'], $allowed, true)) {
            throw new DalmException('php_not_allowed', 'This PHP version is not allowed for the account.', 403);
        }

        if ($forNew && version_compare((string) $runtime['version'], '8.2.0', '<')) {
            throw new DalmException('php_too_old', 'PHP 8.2 or newer is required for new Laravel projects.', 403);
        }

        $missing = PhpRuntime::missingExtensions($runtime);
        if ($missing !== []) {
            throw new DalmException(
                'php_extensions_missing',
                'The selected PHP version is missing required extensions: ' . implode(', ', $missing),
                400
            );
        }
    }

    /**
     * @param array<string,mixed> $user
     */
    public static function assertAllowedLaravel(array $user, string $laravel): void
    {
        $limits = PackageRepository::effectiveLimits($user);
        $allowed = array_map('strval', (array) $limits['allowed_laravel']);
        $catalog = PhpRuntime::laravelCatalog();
        if (!isset($catalog[$laravel]) || ($allowed !== [] && !in_array($laravel, $allowed, true))) {
            throw new DalmException('laravel_not_allowed', 'This Laravel version is not allowed for the account.', 403);
        }
    }
}
