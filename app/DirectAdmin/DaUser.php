<?php
declare(strict_types=1);

namespace Dalm\DirectAdmin;

use Dalm\Core\Config;
use Dalm\Core\DalmException;
use Dalm\Core\KeyValueFile;
use Dalm\Core\Paths;
use Dalm\Core\Validate;

final class DaUser
{
    /**
     * @return array<string,mixed>
     */
    public static function load(string $username): array
    {
        $username = Validate::username($username);
        $confPath = '/usr/local/directadmin/data/users/' . $username . '/user.conf';
        if (!is_file($confPath)) {
            throw new DalmException('da_user_missing', 'The DirectAdmin user does not exist.', 404);
        }

        $conf = KeyValueFile::read($confPath);
        $pw = posix_getpwnam($username);
        if (!is_array($pw)) {
            throw new DalmException('os_user_missing', 'The UNIX user does not exist.', 404);
        }

        $conf['username'] = $conf['username'] ?? $username;
        $conf['uid'] = (int) $pw['uid'];
        $conf['gid'] = (int) $pw['gid'];
        $conf['home'] = rtrim((string) $pw['dir'], '/');
        $conf['conf_path'] = $confPath;
        $conf['usertype'] = $conf['usertype'] ?? 'user';
        $conf['package'] = $conf['package'] ?? '';
        $conf['creator'] = $conf['creator'] ?? '';

        $suspended = strtolower((string) ($conf['suspended'] ?? 'no')) === 'yes'
            || strtoupper((string) ($conf['account'] ?? 'ON')) === 'OFF';

        $conf['suspended'] = $suspended;
        $conf['status'] = $suspended ? 'suspended' : 'active';
        $conf['cron'] = strtoupper((string) ($conf['cron'] ?? 'OFF')) === 'ON';
        $conf['php'] = strtoupper((string) ($conf['php'] ?? 'OFF')) === 'ON';

        return $conf;
    }

    public static function exists(string $username): bool
    {
        return is_file('/usr/local/directadmin/data/users/' . $username . '/user.conf');
    }

    /**
     * @return list<array{username:string,usertype:string,package:string,status:string,home:string}>
     */
    public static function listAll(): array
    {
        $root = (string) Config::get('paths.da_users');
        $items = glob($root . '/*/user.conf') ?: [];
        $out = [];
        foreach ($items as $file) {
            $username = basename(dirname($file));
            if (!preg_match('/^[a-zA-Z0-9][a-zA-Z0-9._-]{0,63}$/', $username)) {
                continue;
            }
            try {
                $user = self::load($username);
            } catch (DalmException) {
                continue;
            }
            $out[] = [
                'username' => $username,
                'usertype' => (string) $user['usertype'],
                'package' => (string) $user['package'],
                'status' => (string) $user['status'],
                'home' => (string) $user['home'],
            ];
        }
        usort($out, static fn (array $a, array $b): int => strcmp($a['username'], $b['username']));
        return $out;
    }

    /**
     * @return list<array{domain:string,path:string,subdomains:list<array{name:string,docroot:string,php:string}>}>
     */
    public static function domains(string $username): array
    {
        $user = self::load($username);
        $listFile = '/usr/local/directadmin/data/users/' . $username . '/domains.list';
        if (!is_file($listFile)) {
            return [];
        }

        $lines = @file($listFile, FILE_IGNORE_NEW_LINES) ?: [];
        $out = [];
        foreach ($lines as $line) {
            $domain = strtolower(trim($line));
            if ($domain === '' || str_contains($domain, ' ') || !str_contains($domain, '.')) {
                continue;
            }

            $conf = '/usr/local/directadmin/data/users/' . $username . '/domains/' . $domain . '.conf';
            if (!is_file($conf)) {
                continue;
            }

            $subdomains = [];
            $subFile = '/usr/local/directadmin/data/users/' . $username . '/domains/' . $domain . '.subdomains';
            if (is_file($subFile)) {
                $subLines = @file($subFile, FILE_IGNORE_NEW_LINES) ?: [];
                foreach ($subLines as $subLine) {
                    $subLine = trim($subLine);
                    if ($subLine === '') {
                        continue;
                    }
                    $name = explode('=', $subLine, 2)[0];
                    if (preg_match('/^[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?$/', $name)) {
                        $subdomains[$name] = ['name' => $name, 'docroot' => '', 'php' => ''];
                    }
                }
            }

            $overrideFile = '/usr/local/directadmin/data/users/' . $username . '/domains/' . $domain . '.subdomains.docroot.override';
            if (is_file($overrideFile)) {
                $overrideLines = @file($overrideFile, FILE_IGNORE_NEW_LINES) ?: [];
                foreach ($overrideLines as $ovLine) {
                    $ovLine = trim($ovLine);
                    if ($ovLine === '' || !str_contains($ovLine, '=')) {
                        continue;
                    }
                    [$name, $query] = explode('=', $ovLine, 2);
                    if (!preg_match('/^[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?$/', $name)) {
                        continue;
                    }
                    $data = KeyValueFile::parseQuery($query);
                    $subdomains[$name] = [
                        'name' => $name,
                        'docroot' => (string) ($data['public_html'] ?? ''),
                        'php' => (string) ($data['php1_select'] ?? ''),
                    ];
                }
            }

            $out[] = [
                'domain' => $domain,
                'path' => (string) $user['home'] . '/domains/' . $domain,
                'subdomains' => array_values($subdomains),
            ];
        }

        return $out;
    }

    public static function ownsDomain(string $username, string $domain, string $subdomain = ''): bool
    {
        foreach (self::domains($username) as $item) {
            if ($item['domain'] !== $domain) {
                continue;
            }
            if ($subdomain === '') {
                return true;
            }
            foreach ($item['subdomains'] as $sub) {
                if ($sub['name'] === $subdomain) {
                    return true;
                }
            }
            return false;
        }

        return false;
    }

    /**
     * Resolve the DirectAdmin package file for a package name.
     */
    public static function packageFile(string $username, string $package): ?string
    {
        if ($package === '' || $package === 'custom' || !preg_match('/^[A-Za-z0-9][A-Za-z0-9 ._-]{0,99}$/', $package)) {
            return null;
        }

        $user = self::load($username);
        $creator = (string) ($user['creator'] ?? '');
        $candidates = [];

        if ($creator !== '' && $creator !== $username) {
            $candidates[] = '/usr/local/directadmin/data/users/' . $creator . '/packages/' . $package;
        }
        $candidates[] = '/usr/local/directadmin/data/admin/packages/' . $package;
        $candidates[] = '/usr/local/directadmin/data/users/' . $username . '/packages/' . $package;

        foreach ($candidates as $candidate) {
            foreach ([$candidate, $candidate . '.pkg', $candidate . '.conf'] as $file) {
                if (is_file($file)) {
                    return $file;
                }
            }
        }

        return null;
    }

    /**
     * Native DirectAdmin plugin allow/deny logic.
     */
    public static function pluginAllowed(string $username, string $pluginName): bool
    {
        $user = self::load($username);
        $conf = KeyValueFile::read((string) $user['conf_path']);
        $packageConf = [];
        $packageFile = self::packageFile($username, (string) $user['package']);
        if ($packageFile !== null) {
            $packageConf = KeyValueFile::read($packageFile);
        }

        $allow = $conf['plugins_allow'] ?? $packageConf['plugins_allow'] ?? null;
        $deny = $conf['plugins_deny'] ?? $packageConf['plugins_deny'] ?? null;

        // DirectAdmin uses [clear] to delete the variable. Treat it as unset.
        if ($allow === '[clear]') {
            $allow = null;
        }
        if ($deny === '[clear]') {
            $deny = null;
        }

        $parse = static function (?string $value): array {
            if ($value === null || $value === '' || $value === '[clear]') {
                return [];
            }
            return array_values(array_filter(array_map('trim', explode(':', $value)), static fn (string $v): bool => $v !== ''));
        };

        $allowList = $parse($allow);
        $denyList = $parse($deny);

        if ($allow !== null) {
            return in_array($pluginName, $allowList, true) || in_array('*', $allowList, true);
        }

        if ($deny !== null) {
            return !in_array($pluginName, $denyList, true);
        }

        return true;
    }

    /**
     * @return list<array{name:string,file:string,level:string}>
     */
    public static function packages(): array
    {
        $out = [];
        $adminRoot = (string) Config::get('paths.da_admin_packages');
        foreach (glob($adminRoot . '/*') ?: [] as $file) {
            if (!is_file($file)) {
                continue;
            }
            $name = preg_replace('/\.(pkg|conf)$/', '', basename($file)) ?? basename($file);
            $out[$name] = ['name' => $name, 'file' => $file, 'level' => 'admin'];
        }

        foreach (glob((string) Config::get('paths.da_users') . '/*/packages/*') ?: [] as $file) {
            if (!is_file($file)) {
                continue;
            }
            $name = preg_replace('/\.(pkg|conf)$/', '', basename($file)) ?? basename($file);
            $out[$name] = ['name' => $name, 'file' => $file, 'level' => 'reseller'];
        }

        ksort($out);
        return array_values($out);
    }

    public static function domainOwner(string $domain): ?string
    {
        $root = (string) Config::get('paths.da_users');
        foreach (glob($root . '/*/domains/' . $domain . '.conf') ?: [] as $file) {
            $parts = explode('/', $file);
            $idx = array_search('users', $parts, true);
            if ($idx !== false && isset($parts[$idx + 1])) {
                return $parts[$idx + 1];
            }
        }
        return null;
    }

    public static function home(string $username): string
    {
        return Paths::home($username);
    }
}
