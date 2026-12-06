<?php
declare(strict_types=1);

namespace Dalm\Projects;

use Dalm\Core\Database;
use Dalm\Core\DalmException;

final class ProjectRepository
{
    /**
     * @return array<string,mixed>
     */
    public static function find(string $id): array
    {
        $stmt = Database::pdo()->prepare(
            'SELECT p.*, u.da_username AS user_name, u.home AS user_home, u.uid AS user_uid, u.gid AS user_gid
             FROM projects p JOIN users u ON u.id = p.user_id WHERE p.id = ? LIMIT 1'
        );
        $stmt->execute([$id]);
        $row = $stmt->fetch();
        if (!$row) {
            throw new DalmException('project_missing', 'Project not found.', 404);
        }
        return $row;
    }

    /**
     * @return array<string,mixed>
     */
    public static function findForUser(string $id, int $userId): array
    {
        $project = self::find($id);
        if ((int) $project['user_id'] !== $userId) {
            throw new DalmException('project_forbidden', 'You do not own this project.', 403);
        }
        return $project;
    }

    /**
     * @return list<array<string,mixed>>
     */
    public static function listForUser(int $userId): array
    {
        $stmt = Database::pdo()->prepare(
            "SELECT p.*, u.da_username AS user_name
             FROM projects p JOIN users u ON u.id = p.user_id
             WHERE p.user_id = ? AND p.deleted_at IS NULL
             ORDER BY p.created_at DESC"
        );
        $stmt->execute([$userId]);
        return $stmt->fetchAll();
    }

    /**
     * @return list<array<string,mixed>>
     */
    public static function listAll(int $limit = 500): array
    {
        $limit = max(1, min(2000, $limit));
        $stmt = Database::pdo()->prepare(
            "SELECT p.*, u.da_username AS user_name
             FROM projects p JOIN users u ON u.id = p.user_id
             WHERE p.deleted_at IS NULL
             ORDER BY p.created_at DESC LIMIT ?"
        );
        $stmt->execute([$limit]);
        return $stmt->fetchAll();
    }

    public static function countForUser(int $userId): int
    {
        $stmt = Database::pdo()->prepare(
            "SELECT COUNT(*) FROM projects
             WHERE user_id = ? AND deleted_at IS NULL
               AND quota_counted = 1
               AND status IN ('provisioning','active','disabled','repairing')"
        );
        $stmt->execute([$userId]);
        return (int) $stmt->fetchColumn();
    }

    public static function domainConflict(string $domain, string $subdomain, ?string $excludeId = null): bool
    {
        $sql = 'SELECT COUNT(*) FROM projects WHERE domain = ? AND subdomain = ? AND deleted_at IS NULL';
        $params = [$domain, $subdomain];
        if ($excludeId !== null) {
            $sql .= ' AND id <> ?';
            $params[] = $excludeId;
        }
        $stmt = Database::pdo()->prepare($sql);
        $stmt->execute($params);
        return (int) $stmt->fetchColumn() > 0;
    }

    public static function slugConflict(string $domain, string $slug, ?string $excludeId = null): bool
    {
        $sql = 'SELECT COUNT(*) FROM projects WHERE domain = ? AND slug = ? AND deleted_at IS NULL';
        $params = [$domain, $slug];
        if ($excludeId !== null) {
            $sql .= ' AND id <> ?';
            $params[] = $excludeId;
        }
        $stmt = Database::pdo()->prepare($sql);
        $stmt->execute($params);
        return (int) $stmt->fetchColumn() > 0;
    }

    /**
     * @param array<string,mixed> $data
     */
    public static function insert(array $data): void
    {
        $stmt = Database::pdo()->prepare(
            'INSERT INTO projects(
                id, user_id, name, slug, domain, subdomain, docroot_mode, app_path, public_path,
                php_selector, php_version, php_binary, laravel_version, source, git_url, git_branch,
                status, quota_counted, operation_state, created_at, updated_at
             ) VALUES(?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([
            $data['id'],
            $data['user_id'],
            $data['name'],
            $data['slug'],
            $data['domain'],
            $data['subdomain'] ?? '',
            $data['docroot_mode'] ?? 'custom',
            $data['app_path'],
            $data['public_path'],
            $data['php_selector'],
            $data['php_version'],
            $data['php_binary'],
            $data['laravel_version'] ?? '',
            $data['source'] ?? 'new',
            $data['git_url'] ?? '',
            $data['git_branch'] ?? '',
            $data['status'] ?? 'provisioning',
            $data['quota_counted'] ?? 1,
            $data['operation_state'] ?? 'idle',
            time(),
            time(),
        ]);
    }

    /**
     * @param array<string,mixed> $fields
     */
    public static function update(string $id, array $fields): void
    {
        if ($fields === []) {
            return;
        }
        $sets = [];
        $params = [];
        foreach ($fields as $key => $value) {
            if (!preg_match('/^[a-z_]+$/', $key)) {
                continue;
            }
            $sets[] = $key . ' = ?';
            $params[] = $value;
        }
        if ($sets === []) {
            return;
        }
        $sets[] = 'updated_at = ?';
        $params[] = time();
        $params[] = $id;
        $stmt = Database::pdo()->prepare('UPDATE projects SET ' . implode(', ', $sets) . ' WHERE id = ?');
        $stmt->execute($params);
    }

    public static function setStatus(string $id, string $status, string $error = ''): void
    {
        self::update($id, ['status' => $status, 'last_error' => $error]);
    }

    public static function softDelete(string $id): void
    {
        self::update($id, ['status' => 'deleted', 'quota_counted' => 0, 'deleted_at' => time()]);
    }

    /**
     * @return list<array<string,mixed>>
     */
    public static function forDomain(string $domain): array
    {
        $stmt = Database::pdo()->prepare(
            "SELECT p.*, u.da_username AS user_name FROM projects p JOIN users u ON u.id = p.user_id
             WHERE p.domain = ? AND p.deleted_at IS NULL
             ORDER BY CASE WHEN p.subdomain = '' THEN 0 ELSE 1 END, p.subdomain"
        );
        $stmt->execute([$domain]);
        return $stmt->fetchAll();
    }

    /**
     * @return list<array<string,mixed>>
     */
    public static function forUser(string $username): array
    {
        $stmt = Database::pdo()->prepare(
            "SELECT p.*, u.da_username AS user_name FROM projects p JOIN users u ON u.id = p.user_id
             WHERE u.da_username = ? AND p.deleted_at IS NULL
             ORDER BY p.created_at DESC"
        );
        $stmt->execute([$username]);
        return $stmt->fetchAll();
    }
}
