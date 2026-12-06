<?php
declare(strict_types=1);

namespace Dalm\DirectAdmin;

use Dalm\Core\Config;
use Dalm\Core\Database;
use Dalm\Core\Validate;

final class PackageRepository
{
    /**
     * @param array<string,mixed> $user
     * @return array<string,mixed>
     */
    public static function effectiveLimits(array $user): array
    {
        $limits = (array) Config::get('limits.default', []);
        $username = (string) ($user['da_username'] ?? $user['username'] ?? '');
        $package = (string) ($user['package'] ?? '');

        $global = Database::pdo()->query("SELECT key, value FROM limits WHERE scope = 'global'")->fetchAll();
        foreach ($global as $row) {
            $limits[$row['key']] = self::decode((string) $row['value']);
        }

        if ($package !== '') {
            $stmt = Database::pdo()->prepare("SELECT key, value FROM limits WHERE scope = 'package' AND scope_key = ?");
            $stmt->execute([$package]);
            foreach ($stmt->fetchAll() as $row) {
                $limits[$row['key']] = self::decode((string) $row['value']);
            }
        }

        $stmt = Database::pdo()->prepare("SELECT key, value FROM limits WHERE scope = 'user' AND scope_key = ?");
        $stmt->execute([$username]);
        foreach ($stmt->fetchAll() as $row) {
            $limits[$row['key']] = self::decode((string) $row['value']);
        }

        return self::normalize($limits);
    }

    /**
     * @param array<string,mixed> $limits
     * @return array<string,mixed>
     */
    private static function normalize(array $limits): array
    {
        foreach (['allowed_php', 'allowed_laravel'] as $key) {
            if (isset($limits[$key]) && is_string($limits[$key])) {
                $limits[$key] = array_values(array_filter(array_map('trim', explode(',', $limits[$key]))));
            }
            if (!isset($limits[$key]) || !is_array($limits[$key])) {
                $limits[$key] = [];
            }
        }

        foreach (['allow_new', 'allow_git', 'allow_import', 'allow_queue', 'allow_schedule', 'allow_backup'] as $key) {
            $limits[$key] = Validate::bool($limits[$key] ?? false);
        }

        foreach (['max_projects', 'max_workers_per_project', 'max_workers_per_user', 'max_queue_tries', 'max_queue_timeout', 'worker_memory_mb', 'max_backups', 'max_deploy_per_day'] as $key) {
            $limits[$key] = (int) ($limits[$key] ?? 0);
        }

        return $limits;
    }

    private static function decode(string $value): mixed
    {
        $decoded = json_decode($value, true);
        return $decoded === null && $value !== 'null' ? $value : $decoded;
    }

    public static function encode(mixed $value): string
    {
        return json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: 'null';
    }

    public static function setLimit(string $scope, string $scopeKey, string $key, mixed $value, string $actor): void
    {
        if (!in_array($scope, ['global', 'package', 'user'], true)) {
            throw new \Dalm\Core\DalmException('invalid_scope', 'Invalid limit scope.');
        }
        $key = Validate::limitKey($key);
        $scopeKey = $scope === 'global' ? '' : $scopeKey;

        $stmt = Database::pdo()->prepare(
            'INSERT INTO limits(scope, scope_key, key, value, updated_by, updated_at)
             VALUES(?, ?, ?, ?, ?, ?)
             ON CONFLICT(scope, scope_key, key)
             DO UPDATE SET value = excluded.value, updated_by = excluded.updated_by, updated_at = excluded.updated_at'
        );
        $stmt->execute([$scope, $scopeKey, $key, self::encode($value), $actor, time()]);
    }

    /**
     * @return array<string,mixed>
     */
    public static function rawLimits(string $scope, string $scopeKey = ''): array
    {
        $stmt = Database::pdo()->prepare('SELECT key, value FROM limits WHERE scope = ? AND scope_key = ?');
        $stmt->execute([$scope, $scope === 'global' ? '' : $scopeKey]);
        $out = [];
        foreach ($stmt->fetchAll() as $row) {
            $out[$row['key']] = self::decode((string) $row['value']);
        }
        return $out;
    }

    /**
     * @return array<string,mixed>
     */
    public static function userView(array $user): array
    {
        $limits = self::effectiveLimits($user);
        $limits['_package'] = (string) ($user['package'] ?? '');
        $limits['_plugin_enabled'] = DaUser::pluginAllowed(
            (string) ($user['da_username'] ?? $user['username'] ?? ''),
            (string) Config::get('plugin.name')
        );
        return $limits;
    }
}
