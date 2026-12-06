<?php
declare(strict_types=1);

namespace Dalm\Security;

use Dalm\Core\Config;
use Dalm\Core\DalmException;
use Dalm\Core\Database;
use Dalm\Core\FileOps;
use Dalm\Core\Ids;
use Dalm\Core\Paths;
use Dalm\DirectAdmin\DaUser;
use Dalm\DirectAdmin\PackageRepository;

final class Auth
{
    /**
     * @return array<string,mixed>
     */
    public static function authenticate(string $token): array
    {
        if (!preg_match('/^[a-f0-9]{64}$/', $token)) {
            throw new DalmException('auth_required', 'Authentication required.', 401);
        }

        $hash = hash('sha256', $token);
        $stmt = Database::pdo()->prepare('SELECT * FROM users WHERE token_hash = ? LIMIT 1');
        $stmt->execute([$hash]);
        $row = $stmt->fetch();

        if (!$row) {
            throw new DalmException('auth_failed', 'Invalid authentication token.', 401);
        }

        $username = (string) $row['da_username'];
        if (!DaUser::exists($username)) {
            Database::pdo()->prepare('UPDATE users SET status = ?, updated_at = ? WHERE id = ?')
                ->execute(['deleted', time(), (int) $row['id']]);
            throw new DalmException('da_user_missing', 'The DirectAdmin account no longer exists.', 401);
        }

        $da = DaUser::load($username);
        $now = time();
        Database::pdo()->prepare(
            'UPDATE users SET uid = ?, gid = ?, home = ?, package = ?, creator = ?, usertype = ?, status = ?, last_seen = ?, updated_at = ? WHERE id = ?'
        )->execute([
            (int) $da['uid'],
            (int) $da['gid'],
            (string) $da['home'],
            (string) $da['package'],
            (string) $da['creator'],
            (string) $da['usertype'],
            (string) $da['status'],
            $now,
            $now,
            (int) $row['id'],
        ]);

        $row['username'] = $username;
        $row['uid'] = (int) $da['uid'];
        $row['gid'] = (int) $da['gid'];
        $row['home'] = (string) $da['home'];
        $row['package'] = (string) $da['package'];
        $row['creator'] = (string) $da['creator'];
        $row['usertype'] = (string) $da['usertype'];
        $row['status'] = (string) $da['status'];
        $row['suspended'] = (bool) $da['suspended'];
        $row['limits'] = PackageRepository::effectiveLimits($row);
        $row['plugin_enabled'] = DaUser::pluginAllowed($username, (string) Config::get('plugin.name'));

        return $row;
    }

    /**
     * Create or refresh a user and its client token file.
     *
     * @return array{user:array<string,mixed>,token:string}
     */
    public static function ensureUser(string $username): array
    {
        $da = DaUser::load($username);
        $tokenPath = Paths::tokenPath($username);
        $stateDir = Paths::stateDir($username);

        if (is_link($stateDir)) {
            throw new DalmException('state_symlink', 'The plugin state directory must not be a symbolic link.', 500);
        }
        if (!is_dir($stateDir)) {
            FileOps::mkdirAsUser($username, $stateDir, 0700);
        } else {
            @chown($stateDir, (int) $da['uid']);
            @chgrp($stateDir, (int) $da['gid']);
            @chmod($stateDir, 0700);
        }

        $token = '';
        if (is_file($tokenPath) && !is_link($tokenPath)) {
            $owner = @fileowner($tokenPath);
            $perms = @fileperms($tokenPath);
            if ($owner === (int) $da['uid'] && $perms !== false && ($perms & 0077) === 0) {
                $token = trim((string) file_get_contents($tokenPath));
            }
        }

        if (!preg_match('/^[a-f0-9]{64}$/', $token)) {
            $token = Ids::token();
            FileOps::writeUserFile($username, $tokenPath, $token . "\n", 0600);
        }

        $hash = hash('sha256', $token);
        $now = time();
        $stmt = Database::pdo()->prepare(
            'INSERT INTO users(da_username, uid, gid, home, package, creator, usertype, status, token_hash, created_at, updated_at)
             VALUES(?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
             ON CONFLICT(da_username) DO UPDATE SET
               uid = excluded.uid, gid = excluded.gid, home = excluded.home,
               package = excluded.package, creator = excluded.creator,
               usertype = excluded.usertype, status = excluded.status,
               token_hash = excluded.token_hash, updated_at = excluded.updated_at'
        );
        $stmt->execute([
            $username,
            (int) $da['uid'],
            (int) $da['gid'],
            (string) $da['home'],
            (string) $da['package'],
            (string) $da['creator'],
            (string) $da['usertype'],
            (string) $da['status'],
            $hash,
            $now,
            $now,
        ]);

        $user = self::authenticate($token);
        return ['user' => $user, 'token' => $token];
    }

    public static function revokeUser(string $username): void
    {
        $path = Paths::tokenPath($username);
        if (is_file($path) && !is_link($path)) {
            @unlink($path);
        }
        Database::pdo()->prepare('UPDATE users SET token_hash = NULL, status = ?, updated_at = ? WHERE da_username = ?')
            ->execute(['deleted', time(), $username]);
    }

    /**
     * @param array<string,mixed> $user
     */
    public static function requireActive(array $user): void
    {
        if (($user['status'] ?? '') === 'suspended' || !empty($user['suspended'])) {
            throw new DalmException('account_suspended', 'This hosting account is suspended.', 403);
        }
        if (empty($user['plugin_enabled'])) {
            throw new DalmException('plugin_disabled', 'Laravel Manager is not enabled for this hosting package.', 403);
        }
    }

    /**
     * @param array<string,mixed> $user
     */
    public static function requireAdmin(array $user): void
    {
        if (($user['usertype'] ?? 'user') !== 'admin') {
            throw new DalmException('admin_required', 'Administrator access is required.', 403);
        }
    }

    /**
     * @param array<string,mixed> $user
     */
    public static function isAdmin(array $user): bool
    {
        return ($user['usertype'] ?? 'user') === 'admin';
    }
}
