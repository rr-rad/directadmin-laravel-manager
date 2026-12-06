<?php
declare(strict_types=1);

namespace Dalm\Audit;

use Dalm\Core\Database;
use Dalm\Core\Redactor;

final class AuditService
{
    /**
     * @param array<string,mixed>|null $actor
     * @param array<string,mixed> $details
     */
    public static function log(
        ?array $actor,
        string $action,
        string $targetType = '',
        string $targetId = '',
        string $result = 'ok',
        array $details = []
    ): void {
        $pdo = Database::pdo();
        $ts = time();
        $actorId = $actor['id'] ?? null;
        $actorUid = $actor['uid'] ?? null;
        $ip = (string) (getenv('REMOTE_ADDR') ?: '');
        $ua = substr((string) (getenv('HTTP_USER_AGENT') ?: ''), 0, 255);
        $detailsJson = json_encode(Redactor::redact($details), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '{}';

        try {
            $pdo->exec('BEGIN IMMEDIATE');
            $prev = (string) ($pdo->query('SELECT hash FROM audit ORDER BY id DESC LIMIT 1')->fetchColumn() ?: '');
            $hash = hash('sha256', implode('|', [
                $prev,
                (string) $ts,
                (string) ($actorId ?? ''),
                (string) ($actorUid ?? ''),
                $action,
                $targetType,
                $targetId,
                $ip,
                $ua,
                $result,
                $detailsJson,
            ]));

            $stmt = $pdo->prepare(
                'INSERT INTO audit(ts, actor_user_id, actor_uid, action, target_type, target_id, ip, user_agent, result, details, prev_hash, hash)
                 VALUES(?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
            );
            $stmt->execute([
                $ts,
                $actorId,
                $actorUid,
                $action,
                $targetType,
                $targetId,
                $ip,
                $ua,
                $result,
                $detailsJson,
                $prev,
                $hash,
            ]);
            $pdo->exec('COMMIT');
        } catch (\Throwable $e) {
            try {
                $pdo->exec('ROLLBACK');
            } catch (\Throwable) {
            }
            // Audit must never break the operation; write to the system log.
            \Dalm\Core\Logger::system('error', 'Audit insert failed', [
                'action' => $action,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * @return array{items:list<array<string,mixed>>,total:int}
     */
    public static function list(int $limit = 100, int $offset = 0, string $action = ''): array
    {
        $limit = max(1, min(500, $limit));
        $offset = max(0, $offset);
        $pdo = Database::pdo();

        $where = '';
        $params = [];
        if ($action !== '') {
            $where = ' WHERE action LIKE ?';
            $params[] = '%' . $action . '%';
        }

        $totalStmt = $pdo->prepare('SELECT COUNT(*) FROM audit' . $where);
        $totalStmt->execute($params);
        $total = (int) $totalStmt->fetchColumn();

        $stmt = $pdo->prepare('SELECT * FROM audit' . $where . ' ORDER BY id DESC LIMIT ? OFFSET ?');
        $stmt->execute(array_merge($params, [$limit, $offset]));

        return ['items' => $stmt->fetchAll(), 'total' => $total];
    }
}
