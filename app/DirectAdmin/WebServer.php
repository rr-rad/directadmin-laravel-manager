<?php
declare(strict_types=1);

namespace Dalm\DirectAdmin;

use Dalm\Core\Config;
use Dalm\Core\DalmException;
use Dalm\Core\Database;
use Dalm\Core\FileOps;
use Dalm\Core\KeyValueFile;
use Dalm\Core\Logger;
use Dalm\Core\Paths;
use Dalm\Core\ProcessRunner;

/**
 * Applies the official DirectAdmin Custom HTTPD document-root mechanism.
 *
 * For an apex domain we set the DOCROOT token inside a guarded CUSTOM block.
 * For subdomains we use DOMAIN.COM.subdomains.docroot.override, which is the
 * official DirectAdmin mechanism and also supports php1_select.
 *
 * Generated nginx.conf/httpd.conf files are never edited directly.
 */
final class WebServer
{
    public static function detect(): string
    {
        $options = KeyValueFile::read((string) Config::get('php.options_conf'));
        return strtolower((string) ($options['webserver'] ?? 'nginx'));
    }

    /**
     * @return list<string>
     */
    private static function customSuffixes(): array
    {
        // v1 targets the documented Nginx Standalone + PHP-FPM environment.
        // Do not write Nginx-only directives into Apache custom configs.
        return match (self::detect()) {
            'nginx' => ['.cust_nginx'],
            default => throw new DalmException(
                'webserver_unsupported',
                'This version supports Nginx Standalone only. Disable Laravel Manager on Apache/Nginx+Apache servers or wait for the Apache adapter.',
                500
            ),
        };
    }

    /**
     * @param array<string,mixed> $project
     */
    public static function applyProject(array $project): void
    {
        self::applyDomain((string) $project['domain'], (string) $project['user_name']);
    }

    /**
     * Rebuild the managed block for one domain and apply all subdomain
     * document-root overrides. The operation is snapshot/rollback protected.
     */
    public static function applyDomain(string $domain, string $username, ?string $excludeProjectId = null): void
    {
        $lockDir = (string) Config::get('daemon.lock_dir');
        if (!is_dir($lockDir) && !@mkdir($lockDir, 0700, true) && !is_dir($lockDir)) {
            throw new DalmException('lock_dir', 'Unable to create the lock directory.', 500);
        }

        $lockPath = $lockDir . '/domain-' . hash('sha256', $username . '|' . $domain) . '.lock';
        $lock = @fopen($lockPath, 'c');
        if (!is_resource($lock)) {
            throw new DalmException('domain_lock', 'Unable to create the domain lock.', 500);
        }
        if (!flock($lock, LOCK_EX)) {
            fclose($lock);
            throw new DalmException('domain_lock', 'Unable to acquire the domain lock.', 500);
        }

        try {
            self::applyDomainUnlocked($domain, $username, $excludeProjectId);
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    private static function applyDomainUnlocked(string $domain, string $username, ?string $excludeProjectId = null): void
    {
        $paths = self::managedPaths($username, $domain);
        $snapshot = self::snapshot($paths);

        try {
            self::rebuildDomain($username, $domain, $excludeProjectId);
            TaskQueue::rewriteUser($username);
            self::verifyApplied($username, $domain, $excludeProjectId);
            self::testAndReload();
        } catch (\Throwable $e) {
            self::restoreSnapshot($snapshot);
            try {
                TaskQueue::rewriteUser($username);
                self::testAndReload();
            } catch (\Throwable $rollbackError) {
                Logger::system('error', 'Web server rollback failed', [
                    'domain' => $domain,
                    'user' => $username,
                    'error' => $rollbackError->getMessage(),
                ]);
            }
            throw $e;
        }

        foreach ($snapshot as $path => $data) {
            if (!empty($data['backup']) && is_file($data['backup'])) {
                @unlink($data['backup']);
            }
        }
    }

    /**
     * @return list<string>
     */
    private static function managedPaths(string $username, string $domain): array
    {
        $paths = [DomainOverride::path($username, $domain)];
        foreach (self::customSuffixes() as $suffix) {
            $paths[] = '/usr/local/directadmin/data/users/' . $username . '/domains/' . $domain . $suffix;
        }
        return $paths;
    }

    /**
     * @param list<string> $paths
     * @return array<string,array{content:?string,backup:?string}>
     */
    private static function snapshot(array $paths): array
    {
        $out = [];
        foreach ($paths as $path) {
            $content = is_file($path) && !is_link($path) ? (string) file_get_contents($path) : null;
            $out[$path] = [
                'content' => $content,
                'backup' => FileOps::backupFile($path),
            ];
        }
        return $out;
    }

    /**
     * @param array<string,array{content:?string,backup:?string}> $snapshot
     */
    private static function restoreSnapshot(array $snapshot): void
    {
        foreach ($snapshot as $path => $data) {
            if ($data['content'] === null) {
                if (is_file($path)) {
                    @unlink($path);
                }
                continue;
            }

            $dir = posix_getpwnam('diradmin');
            $uid = is_array($dir) ? (int) $dir['uid'] : null;
            $gid = is_array($dir) ? (int) $dir['gid'] : null;
            FileOps::writeRootFile($path, $data['content'], $uid, $gid, 0640);
        }
    }

    private static function rebuildDomain(string $username, string $domain, ?string $excludeProjectId = null): void
    {
        $sql = "SELECT id, subdomain, slug, app_path, status FROM projects
                WHERE domain = ? AND deleted_at IS NULL
                  AND status IN ('provisioning','active','disabled','repairing')";
        $params = [$domain];
        if ($excludeProjectId !== null) {
            $sql .= ' AND id <> ?';
            $params[] = $excludeProjectId;
        }
        $sql .= " ORDER BY CASE WHEN subdomain = '' THEN 0 ELSE 1 END, subdomain, slug";

        $stmt = Database::pdo()->prepare($sql);
        $stmt->execute($params);
        $projects = $stmt->fetchAll();

        $block = self::renderBlock($projects, $username);
        foreach (self::customSuffixes() as $suffix) {
            self::writeCustomFile($username, $domain, $suffix, $block);
        }

        // Maintain subdomain overrides only for paths managed by this plugin.
        $activeSubdomains = [];
        foreach ($projects as $project) {
            $sub = (string) $project['subdomain'];
            if ($sub === '') {
                continue;
            }
            $activeSubdomains[$sub] = true;
            $relative = self::relativeAppPath($username, (string) $project['app_path']);
            DomainOverride::set($username, $domain, $sub, [
                'public_html' => '/' . $relative . '/public',
                'private_html' => '/' . $relative . '/public',
            ]);
        }

        $overrides = DomainOverride::read($username, $domain);
        foreach ($overrides as $sub => $values) {
            $docroot = (string) ($values['public_html'] ?? '');
            if (str_contains($docroot, '/apps/') && !isset($activeSubdomains[$sub])) {
                DomainOverride::remove($username, $domain, $sub);
            }
        }
    }

    /**
     * @param list<array<string,mixed>> $projects
     */
    private static function renderBlock(array $projects, string $username): string
    {
        if ($projects === []) {
            return '';
        }

        $lines = [
            '# BEGIN DALM MANAGED BLOCK',
            '# Managed by DirectAdmin Laravel Manager. Do not edit this block manually.',
        ];

        $acme = (bool) Config::get('security.acme_compat', true) && !self::templateContains('acme-challenge');
        $symlinks = (bool) Config::get('security.disable_symlinks', true) && !self::templateContains('disable_symlinks');

        foreach ($projects as $project) {
            $sub = (string) $project['subdomain'];
            $relative = self::relativeAppPath($username, (string) $project['app_path']);

            if ($sub === '') {
                $lines[] = '|*if !SUB|';
                $lines[] = '|?DOCROOT=`HOME`/' . $relative . '/public|';
                if ($acme) {
                    $lines[] = 'location ^~ /.well-known/acme-challenge/ {';
                    $lines[] = '    root |HOME|/domains/|DOMAIN|/public_html;';
                    $lines[] = '    try_files $uri @dalm_acme_apex;';
                    $lines[] = '}';
                    $lines[] = 'location @dalm_acme_apex { root |HOME|/' . $relative . '/public; }';
                }
                if ($symlinks) {
                    $lines[] = 'disable_symlinks if_not_owner from=$document_root;';
                }
                $lines[] = '|*endif|';
                continue;
            }

            $lines[] = '|*if SUB="' . $sub . '"|';
            if ($acme) {
                $lines[] = 'location ^~ /.well-known/acme-challenge/ {';
                $lines[] = '    root |HOME|/domains/|DOMAIN|/public_html/|SUB|;';
                $lines[] = '    try_files $uri @dalm_acme_' . $sub . ';';
                $lines[] = '}';
                $lines[] = 'location @dalm_acme_' . $sub . ' { root |HOME|/' . $relative . '/public; }';
            }
            if ($symlinks) {
                $lines[] = 'disable_symlinks if_not_owner from=$document_root;';
            }
            $lines[] = '|*endif|';
        }

        $lines[] = '# END DALM MANAGED BLOCK';
        return implode("\n", $lines) . "\n";
    }

    private static function relativeAppPath(string $username, string $appPath): string
    {
        $home = Paths::home($username);
        $app = Paths::normalize($appPath);
        $homeNorm = rtrim(Paths::normalize($home), '/');
        if (!Paths::isInside($app, $homeNorm)) {
            throw new DalmException('app_outside_home', 'The project path is outside the account home.', 500);
        }

        $relative = ltrim(substr($app, strlen($homeNorm)), '/');
        if ($relative === '' || str_contains($relative, '..')) {
            throw new DalmException('invalid_app_path', 'Invalid project path.', 500);
        }

        return $relative;
    }

    private static function verifyApplied(string $username, string $domain, ?string $excludeProjectId): void
    {
        $sql = "SELECT app_path FROM projects
                WHERE domain = ? AND deleted_at IS NULL
                  AND status IN ('provisioning','active','disabled','repairing')";
        $params = [$domain];
        if ($excludeProjectId !== null) {
            $sql .= ' AND id <> ?';
            $params[] = $excludeProjectId;
        }
        $stmt = Database::pdo()->prepare($sql);
        $stmt->execute($params);
        $paths = $stmt->fetchAll();

        if ($paths === []) {
            return;
        }

        $needles = [];
        foreach ($paths as $row) {
            $relative = self::relativeAppPath($username, (string) $row['app_path']);
            $needles[] = '/' . $relative . '/public';
        }

        $webserver = self::detect();
        $configFiles = match ($webserver) {
            'nginx' => ['/usr/local/directadmin/data/users/' . $username . '/nginx.conf'],
            'apache' => ['/usr/local/directadmin/data/users/' . $username . '/httpd.conf'],
            'nginx_apache' => [
                '/usr/local/directadmin/data/users/' . $username . '/nginx.conf',
                '/usr/local/directadmin/data/users/' . $username . '/httpd.conf',
            ],
            default => [],
        };

        $deadline = time() + 30;
        while (time() <= $deadline) {
            $existing = array_values(array_filter($configFiles, static fn (string $f): bool => is_file($f)));
            if ($existing !== []) {
                $allOk = true;
                foreach ($existing as $file) {
                    $content = (string) file_get_contents($file);
                    foreach ($needles as $needle) {
                        if (!str_contains($content, $needle)) {
                            $allOk = false;
                            break 2;
                        }
                    }
                }
                if ($allOk) {
                    return;
                }
            }
            sleep(1);
        }

        throw new DalmException(
            'rewrite_not_applied',
            'DirectAdmin did not apply the document root to the generated web server configuration. Check the task queue and nginx -t.',
            500
        );
    }

    private static function templateContains(string $needle): bool
    {
        $patterns = [
            '/usr/local/directadmin/data/templates/nginx_server*.conf',
            '/usr/local/directadmin/data/templates/custom/nginx_server*.conf',
            '/usr/local/directadmin/data/templates/custom/cust_*',
        ];
        foreach ($patterns as $pattern) {
            foreach (glob($pattern) ?: [] as $file) {
                if (is_file($file) && str_contains((string) file_get_contents($file), $needle)) {
                    return true;
                }
            }
        }
        return false;
    }

    private static function writeCustomFile(string $username, string $domain, string $suffix, string $block): void
    {
        $path = '/usr/local/directadmin/data/users/' . $username . '/domains/' . $domain . $suffix;
        $existing = is_file($path) && !is_link($path) ? (string) file_get_contents($path) : '';
        $without = preg_replace('/\n?# BEGIN DALM MANAGED BLOCK.*?# END DALM MANAGED BLOCK\n?/s', "\n", $existing) ?? $existing;
        $without = rtrim($without);

        $new = $block === '' ? $without : ($without === '' ? $block : $without . "\n\n" . $block);

        if (trim($new) === '') {
            if (is_file($path)) {
                @unlink($path);
            }
            return;
        }

        $uid = null;
        $gid = null;
        $mode = 0640;
        if (is_file($path)) {
            $uid = fileowner($path) ?: null;
            $gid = filegroup($path) ?: null;
            $mode = fileperms($path) & 0777;
        } else {
            $dir = posix_getpwnam('diradmin');
            if (is_array($dir)) {
                $uid = (int) $dir['uid'];
                $gid = (int) $dir['gid'];
            }
        }

        FileOps::writeRootFile($path, $new . "\n", $uid, $gid, $mode ?: 0640);
    }

    public static function testAndReload(): void
    {
        $webserver = self::detect();

        if (in_array($webserver, ['nginx', 'nginx_apache'], true)) {
            $test = ProcessRunner::runRoot(['nginx', '-t'], 30);
            if ($test['exit_code'] !== 0 || $test['timed_out']) {
                throw new DalmException(
                    'nginx_test_failed',
                    'nginx -t failed: ' . trim($test['stderr'] . ' ' . $test['stdout']),
                    500
                );
            }
        }

        if (in_array($webserver, ['apache', 'nginx_apache'], true)) {
            $test = ProcessRunner::runRoot(['apachectl', 'configtest'], 30);
            if ($test['exit_code'] !== 0 || $test['timed_out']) {
                $test = ProcessRunner::runRoot(['httpd', '-t'], 30);
            }
            if ($test['exit_code'] !== 0 || $test['timed_out']) {
                throw new DalmException(
                    'apache_test_failed',
                    'Apache configtest failed: ' . trim($test['stderr'] . ' ' . $test['stdout']),
                    500
                );
            }
        }

        if (in_array($webserver, ['nginx', 'nginx_apache'], true)) {
            $reload = ProcessRunner::runRoot(['systemctl', 'reload', 'nginx'], 30);
            if ($reload['exit_code'] !== 0) {
                $reload = ProcessRunner::runRoot(['service', 'nginx', 'reload'], 30);
            }
            if ($reload['exit_code'] !== 0) {
                Logger::system('warning', 'nginx reload failed', ['stderr' => $reload['stderr']]);
            }
        }

        if (in_array($webserver, ['apache', 'nginx_apache'], true)) {
            $reload = ProcessRunner::runRoot(['systemctl', 'reload', 'httpd'], 30);
            if ($reload['exit_code'] !== 0) {
                $reload = ProcessRunner::runRoot(['service', 'httpd', 'reload'], 30);
            }
            if ($reload['exit_code'] !== 0) {
                $reload = ProcessRunner::runRoot(['systemctl', 'reload', 'apache2'], 30);
            }
            if ($reload['exit_code'] !== 0) {
                Logger::system('warning', 'httpd reload failed', ['stderr' => $reload['stderr']]);
            }
        }
    }

    /**
     * @param array<string,mixed> $project
     */
    public static function removeProject(array $project): void
    {
        $username = (string) $project['user_name'];
        $domain = (string) $project['domain'];
        $sub = (string) $project['subdomain'];

        if ($sub !== '') {
            DomainOverride::remove($username, $domain, $sub);
        }

        self::applyDomain($domain, $username, (string) $project['id']);
    }

    public static function domainBlockExists(string $username, string $domain): bool
    {
        foreach (self::customSuffixes() as $suffix) {
            $path = '/usr/local/directadmin/data/users/' . $username . '/domains/' . $domain . $suffix;
            if (is_file($path) && str_contains((string) file_get_contents($path), '# BEGIN DALM MANAGED BLOCK')) {
                return true;
            }
        }
        return false;
    }
}
