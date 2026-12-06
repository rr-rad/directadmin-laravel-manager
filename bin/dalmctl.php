#!/usr/local/bin/php
<?php
declare(strict_types=1);

require dirname(__DIR__) . '/app/bootstrap.php';

use Dalm\Admin\AdminService;
use Dalm\Core\Config;
use Dalm\Core\DalmException;
use Dalm\Core\Database;
use Dalm\Core\Logger;
use Dalm\Core\ProcessRunner;
use Dalm\DirectAdmin\DaUser;
use Dalm\DirectAdmin\WebServer;
use Dalm\Jobs\JobService;
use Dalm\Projects\ProjectRepository;
use Dalm\Projects\ProjectService;
use Dalm\Queue\WorkerService;
use Dalm\Schedule\ScheduleService;
use Dalm\Security\Auth;

if (function_exists('posix_geteuid') && posix_geteuid() !== 0) {
    fwrite(STDERR, "dalmctl must run as root.\n");
    exit(1);
}

$command = $argv[1] ?? 'help';
$args = array_slice($argv, 2);

try {
    switch ($command) {
        case 'init':
        case 'migrate':
            Database::init();
            echo "Database initialized.\n";
            break;

        case 'ensure-user':
            $username = $args[0] ?? '';
            $result = Auth::ensureUser($username);
            echo "Token ensured for {$result['user']['da_username']}.\n";
            break;

        case 'ensure-all':
            $count = 0;
            foreach (DaUser::listAll() as $item) {
                try {
                    Auth::ensureUser($item['username']);
                    $count++;
                } catch (Throwable $e) {
                    Logger::system('warning', 'Unable to initialize user token', [
                        'user' => $item['username'], 'error' => $e->getMessage(),
                    ]);
                }
            }
            echo "Initialized {$count} users.\n";
            break;

        case 'revoke-user':
            $username = $args[0] ?? '';
            Auth::revokeUser($username);
            echo "Token revoked for {$username}.\n";
            break;

        case 'token':
            $username = $args[0] ?? '';
            $path = \Dalm\Core\Paths::tokenPath($username);
            if (!is_file($path)) {
                throw new DalmException('token_missing', 'Token file is missing.', 404);
            }
            echo trim((string) file_get_contents($path)) . "\n";
            break;

        case 'user-remove':
            $username = $args[0] ?? '';
            $user = self::loadUser($username);
            ProjectService::suspendOrphanForUser($user);
            WorkerService::stopForUser($username);
            Auth::revokeUser($username);
            echo "User {$username} orphaned and token revoked.\n";
            break;

        case 'user-suspend':
            $username = $args[0] ?? '';
            $user = self::loadUser($username);
            WorkerService::stopForUser($username);
            foreach (ProjectRepository::listForUser((int) $user['id']) as $project) {
                ScheduleService::stopForProject((string) $project['id']);
            }
            echo "Workers and schedulers stopped for {$username}.\n";
            break;

        case 'user-activate':
            $username = $args[0] ?? '';
            $user = self::loadUser($username);
            Auth::ensureUser($username);
            foreach (ProjectRepository::listForUser((int) $user['id']) as $project) {
                if ((string) $project['status'] === 'active') {
                    WorkerService::startEnabledForProject((string) $project['id']);
                    ScheduleService::startIfEnabled((string) $project['id']);
                }
            }
            echo "Workers and schedulers started for {$username}.\n";
            break;

        case 'user-refresh':
            $username = $args[0] ?? '';
            Auth::ensureUser($username);
            echo "User refreshed: {$username}.\n";
            break;

        case 'user-repair':
            $username = $args[0] ?? '';
            $user = self::loadUser($username);
            Auth::ensureUser($username);
            $jobs = 0;
            foreach (ProjectRepository::listForUser((int) $user['id']) as $project) {
                ProjectRepository::update((string) $project['id'], ['status' => 'repairing']);
                JobService::submit($user, (string) $project['id'], 'repair_project', [], 'cli-repair:' . $project['id'] . ':' . time());
                $jobs++;
            }
            echo "Repair queued for {$jobs} projects.\n";
            break;

        case 'domain-remove':
            $username = $args[0] ?? '';
            $domain = $args[1] ?? '';
            ProjectService::removeForDomain($username, $domain);
            echo "Projects for {$domain} marked orphaned.\n";
            break;

        case 'domain-rename':
            $username = $args[0] ?? '';
            $old = $args[1] ?? '';
            $new = $args[2] ?? '';
            ProjectService::renameDomain($username, $old, $new);
            echo "Domain rename processed: {$old} -> {$new}.\n";
            break;

        case 'subdomain-remove':
            $username = $args[0] ?? '';
            $domain = $args[1] ?? '';
            $sub = $args[2] ?? '';
            ProjectService::removeSubdomain($username, $domain, $sub);
            try {
                WebServer::applyDomain($domain, $username);
            } catch (Throwable $e) {
                Logger::system('warning', 'Unable to rebuild domain after subdomain removal', [
                    'domain' => $domain, 'subdomain' => $sub, 'error' => $e->getMessage(),
                ]);
            }
            echo "Subdomain {$sub}.{$domain} processed.\n";
            break;

        case 'package-rename':
            $old = $args[0] ?? '';
            $new = $args[1] ?? '';
            Database::pdo()->prepare("UPDATE limits SET scope_key = ?, updated_at = ? WHERE scope = 'package' AND scope_key = ?")
                ->execute([$new, time(), $old]);
            echo "Package limits renamed: {$old} -> {$new}.\n";
            break;

        case 'package-delete':
            $name = $args[0] ?? '';
            Database::pdo()->prepare("DELETE FROM limits WHERE scope = 'package' AND scope_key = ?")->execute([$name]);
            echo "Package limits removed: {$name}.\n";
            break;

        case 'diagnose':
            echo json_encode(AdminService::diagnostics(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
            break;

        case 'status':
            $socket = (string) Config::get('daemon.socket');
            echo 'Daemon socket: ' . $socket . (file_exists($socket) ? ' (present)' : ' (missing)') . "\n";
            echo 'Database: ' . (string) Config::get('daemon.db') . "\n";
            $result = ProcessRunner::runRoot(['systemctl', 'is-active', 'dalmd'], 20);
            echo 'Service: ' . trim($result['stdout']) . "\n";
            break;

        case 'repair-units':
            $units = glob('/etc/systemd/system/dalm-*.service') ?: [];
            $known = [];
            foreach (ProjectRepository::listAll(2000) as $project) {
                $known[(string) $project['id']] = true;
            }
            $removed = 0;
            foreach ($units as $unit) {
                if (!preg_match('/dalm-worker-([a-f0-9-]{36})-\d+\.service$/', basename($unit), $m)) {
                    continue;
                }
                if (!isset($known[$m[1]])) {
                    @unlink($unit);
                    $removed++;
                }
            }
            ProcessRunner::runRoot(['systemctl', 'daemon-reload'], 30);
            echo "Removed {$removed} orphan worker units.\n";
            break;

        case 'purge':
            if (($args[0] ?? '') !== '--yes') {
                echo "Refusing to purge. Re-run with: dalmctl purge --yes\n";
                break;
            }
            $db = (string) Config::get('daemon.db');
            foreach ([$db, $db . '-wal', $db . '-shm'] as $file) {
                if (is_file($file)) {
                    @unlink($file);
                }
            }
            echo "Manager database purged. Project files were not touched.\n";
            break;

        default:
            echo <<<TXT
DirectAdmin Laravel Manager control utility

Usage:
  dalmctl.php init
  dalmctl.php ensure-user USER
  dalmctl.php ensure-all
  dalmctl.php revoke-user USER
  dalmctl.php token USER
  dalmctl.php user-remove USER
  dalmctl.php user-suspend USER
  dalmctl.php user-activate USER
  dalmctl.php user-refresh USER
  dalmctl.php user-repair USER
  dalmctl.php domain-remove USER DOMAIN
  dalmctl.php domain-rename USER OLD NEW
  dalmctl.php subdomain-remove USER DOMAIN SUB
  dalmctl.php package-rename OLD NEW
  dalmctl.php package-delete NAME
  dalmctl.php diagnose
  dalmctl.php status
  dalmctl.php repair-units
  dalmctl.php purge --yes
TXT;
            echo "\n";
    }
} catch (DalmException $e) {
    fwrite(STDERR, 'Error: ' . $e->getMessage() . ' (' . $e->errorCode() . ")\n");
    exit(1);
} catch (Throwable $e) {
    fwrite(STDERR, 'Error: ' . $e->getMessage() . "\n");
    exit(1);
}

/**
 * @return array<string,mixed>
 */
function loadUser(string $username): array
{
    $stmt = Database::pdo()->prepare('SELECT * FROM users WHERE da_username = ? LIMIT 1');
    $stmt->execute([$username]);
    $user = $stmt->fetch();
    if (!$user) {
        $ensured = Auth::ensureUser($username);
        $user = $ensured['user'];
    }
    $da = DaUser::load($username);
    $user['home'] = (string) $da['home'];
    $user['uid'] = (int) $da['uid'];
    $user['gid'] = (int) $da['gid'];
    $user['usertype'] = (string) $da['usertype'];
    $user['package'] = (string) $da['package'];
    $user['limits'] = \Dalm\DirectAdmin\PackageRepository::effectiveLimits($user);
    return $user;
}
