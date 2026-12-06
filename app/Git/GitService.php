<?php
declare(strict_types=1);

namespace Dalm\Git;

use Dalm\Core\DalmException;
use Dalm\Core\ProcessRunner;
use Dalm\Core\Validate;

final class GitService
{
    /**
     * @return array<string,string>
     */
    public static function authEnv(string $url, string $token): array
    {
        if ($token === '') {
            return [];
        }

        $host = strtolower((string) (parse_url($url, PHP_URL_HOST) ?: ''));
        $user = match (true) {
            str_contains($host, 'gitlab') => 'oauth2',
            str_contains($host, 'bitbucket') => 'x-token-auth',
            default => 'x-access-token',
        };

        $header = 'Authorization: Basic ' . base64_encode($user . ':' . $token);

        return [
            'GIT_CONFIG_COUNT' => '1',
            'GIT_CONFIG_KEY_0' => 'http.extraHeader',
            'GIT_CONFIG_VALUE_0' => $header,
            'GIT_TERMINAL_PROMPT' => '0',
        ];
    }

    /**
     * @return array{exit_code:int,stdout:string,stderr:string,timed_out:bool,duration:float}
     */
    public static function clone(
        string $username,
        string $url,
        string $branch,
        string $target,
        string $token,
        int $timeout
    ): array {
        $url = Validate::gitUrl($url);
        $branch = Validate::branch($branch);
        $depth = max(1, (int) \Dalm\Core\Config::get('git.clone_depth', 1));

        return ProcessRunner::runAsUser(
            $username,
            ['git', 'clone', '--branch', $branch, '--single-branch', '--depth', (string) $depth, '--', $url, $target],
            dirname($target),
            $timeout,
            self::authEnv($url, $token)
        );
    }

    /**
     * @return array{exit_code:int,stdout:string,stderr:string,timed_out:bool,duration:float}
     */
    public static function pull(string $username, string $appPath, string $url, string $token, int $timeout): array
    {
        return ProcessRunner::runAsUser(
            $username,
            ['git', 'pull', '--ff-only'],
            $appPath,
            $timeout,
            self::authEnv($url, $token)
        );
    }

    public static function sanitizeRemote(string $username, string $appPath, string $url): void
    {
        $url = Validate::gitUrl($url);
        ProcessRunner::runAsUser(
            $username,
            ['git', 'remote', 'set-url', 'origin', $url],
            $appPath,
            30
        );
    }

    public static function currentCommit(string $username, string $appPath): string
    {
        $result = ProcessRunner::runAsUser(
            $username,
            ['git', 'rev-parse', '--short', 'HEAD'],
            $appPath,
            20
        );
        if ($result['exit_code'] !== 0) {
            throw new DalmException('git_rev_failed', 'Unable to read the Git revision.', 500);
        }
        return trim($result['stdout']);
    }
}
