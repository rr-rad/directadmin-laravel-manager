<?php
declare(strict_types=1);

namespace Dalm\Core;

final class Validate
{
    public static function fail(string $code, string $message, int $status = 400): never
    {
        throw new DalmException($code, $message, $status);
    }

    public static function string(mixed $value, string $field, int $min = 0, int $max = 255): string
    {
        if (!is_string($value)) {
            self::fail('invalid_' . $field, 'Invalid value for ' . $field . '.');
        }
        $value = trim($value);
        $len = mb_strlen($value);
        if ($len < $min || $len > $max) {
            self::fail('invalid_' . $field, 'Invalid length for ' . $field . '.');
        }
        if (preg_match('/[\x00-\x1F\x7F]/', $value)) {
            self::fail('invalid_' . $field, 'Invalid characters in ' . $field . '.');
        }
        return $value;
    }

    public static function username(mixed $value): string
    {
        $value = self::string($value, 'username', 1, 64);
        if (!preg_match('/^[a-zA-Z0-9][a-zA-Z0-9._-]{0,63}$/', $value)) {
            self::fail('invalid_username', 'Invalid DirectAdmin username.');
        }
        return $value;
    }

    public static function domain(mixed $value): string
    {
        $value = strtolower(self::string($value, 'domain', 3, 253));
        if (!preg_match('/^(?=.{3,253}$)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/', $value)) {
            self::fail('invalid_domain', 'Invalid domain name.');
        }
        return $value;
    }

    public static function subdomain(mixed $value, bool $allowEmpty = true): string
    {
        $value = strtolower(self::string($value, 'subdomain', 0, 63));
        if ($value === '' && $allowEmpty) {
            return '';
        }
        if (!preg_match('/^[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?$/', $value)) {
            self::fail('invalid_subdomain', 'Invalid subdomain name.');
        }
        return $value;
    }

    public static function projectName(mixed $value): string
    {
        $value = self::string($value, 'project_name', 2, 60);
        if (!preg_match('/^[A-Za-z0-9][A-Za-z0-9 ._-]{1,59}$/', $value)) {
            self::fail('invalid_project_name', 'Project name may contain letters, numbers, spaces, dots, underscores and dashes.');
        }
        return $value;
    }

    public static function slug(mixed $value): string
    {
        $value = strtolower(self::string($value, 'slug', 2, 40));
        if (!preg_match('/^[a-z0-9][a-z0-9-]{1,38}[a-z0-9]$/', $value)) {
            self::fail('invalid_slug', 'Project folder must be 3-40 characters using a-z, 0-9 and dashes.');
        }
        return $value;
    }

    public static function int(mixed $value, string $field, int $min, int $max): int
    {
        if (is_string($value) && preg_match('/^-?\d+$/', $value)) {
            $value = (int) $value;
        }
        if (!is_int($value) || $value < $min || $value > $max) {
            self::fail('invalid_' . $field, 'Invalid value for ' . $field . '.');
        }
        return $value;
    }

    public static function bool(mixed $value): bool
    {
        if (is_bool($value)) {
            return $value;
        }
        if (is_int($value)) {
            return $value === 1;
        }
        if (is_string($value)) {
            return in_array(strtolower($value), ['1', 'true', 'yes', 'on'], true);
        }
        return false;
    }

    public static function queueName(mixed $value): string
    {
        $value = self::string($value, 'queue', 1, 64);
        if (!preg_match('/^[A-Za-z0-9_,.-]+$/', $value)) {
            self::fail('invalid_queue', 'Invalid queue name.');
        }
        return $value;
    }

    public static function connection(mixed $value): string
    {
        $allowed = ['database', 'redis', 'sync', 'sqs', 'beanstalkd'];
        $value = strtolower(self::string($value, 'connection', 1, 32));
        if (!in_array($value, $allowed, true)) {
            self::fail('invalid_connection', 'Unsupported queue connection.');
        }
        return $value;
    }

    public static function branch(mixed $value): string
    {
        $value = self::string($value, 'branch', 1, 100);
        if (
            !preg_match('/^[A-Za-z0-9._\/-]+$/', $value)
            || str_contains($value, '..')
            || str_starts_with($value, '-')
            || str_starts_with($value, '/')
        ) {
            self::fail('invalid_branch', 'Invalid Git branch name.');
        }
        return $value;
    }

    public static function gitUrl(mixed $value): string
    {
        $value = self::string($value, 'git_url', 10, 500);
        $parts = parse_url($value);
        if (!is_array($parts) || ($parts['scheme'] ?? '') !== 'https' || empty($parts['host'])) {
            self::fail('invalid_git_url', 'Only public HTTPS Git URLs are supported.');
        }
        if (!empty($parts['user']) || !empty($parts['pass'])) {
            self::fail('git_credentials_in_url', 'Do not put credentials in the Git URL.');
        }
        if (isset($parts['port']) && (int) $parts['port'] !== 443) {
            self::fail('invalid_git_url', 'Only HTTPS port 443 is supported for Git.');
        }

        $host = strtolower((string) $parts['host']);
        if (!preg_match('/^[a-z0-9.-]+$/', $host)) {
            self::fail('invalid_git_url', 'Invalid Git host.');
        }

        $allowedHosts = (array) Config::get('git.allowed_hosts', []);
        if ($allowedHosts !== [] && !in_array($host, $allowedHosts, true)) {
            self::fail('git_host_not_allowed', 'This Git host is not enabled by the administrator.');
        }

        if (!Config::get('git.allow_private_networks', false)) {
            $ips = gethostbynamel($host);
            if (is_array($ips)) {
                foreach ($ips as $ip) {
                    if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
                        self::fail('git_private_host', 'Git URL resolves to a private or reserved address.');
                    }
                }
            }
        }

        return $value;
    }

    public static function envKey(mixed $value): string
    {
        $value = self::string($value, 'env_key', 1, 100);
        if (!preg_match('/^[A-Z][A-Z0-9_]*$/', $value)) {
            self::fail('invalid_env_key', 'Invalid .env key.');
        }
        return $value;
    }

    public static function envValue(mixed $value): string
    {
        if (!is_string($value)) {
            self::fail('invalid_env_value', 'Invalid .env value.');
        }
        if (strlen($value) > 8192 || str_contains($value, "\0") || str_contains($value, "\n") || str_contains($value, "\r")) {
            self::fail('invalid_env_value', 'Invalid .env value.');
        }
        return $value;
    }

    public static function packageName(mixed $value): string
    {
        $value = self::string($value, 'package', 1, 100);
        if (!preg_match('/^[A-Za-z0-9][A-Za-z0-9 ._-]{0,99}$/', $value)) {
            self::fail('invalid_package', 'Invalid package name.');
        }
        return $value;
    }

    public static function limitKey(mixed $value): string
    {
        $allowed = [
            'max_projects', 'allowed_php', 'allowed_laravel', 'allow_new', 'allow_git',
            'allow_import', 'allow_queue', 'allow_schedule', 'allow_backup',
            'max_workers_per_project', 'max_workers_per_user', 'max_queue_tries',
            'max_queue_timeout', 'worker_memory_mb', 'max_backups', 'max_deploy_per_day',
        ];
        $value = (string) $value;
        if (!in_array($value, $allowed, true)) {
            self::fail('invalid_limit', 'Unknown limit key.');
        }
        return $value;
    }
}
