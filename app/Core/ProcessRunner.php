<?php
declare(strict_types=1);

namespace Dalm\Core;

use Throwable;

final class ProcessRunner
{
    /**
     * Run a command as a DirectAdmin/UNIX user through a transient systemd
     * service. This deliberately avoids pcntl_fork: DirectAdmin PHP CLI builds
     * often omit pcntl, while systemd is available on Ubuntu 24.04.
     *
     * @param list<string> $command
     * @param array<string,string> $env
     * @return array{exit_code:int,stdout:string,stderr:string,timed_out:bool,duration:float}
     */
    public static function runAsUser(
        string $username,
        array $command,
        string $cwd,
        int $timeout = 300,
        array $env = [],
        ?string $logPath = null
    ): array {
        if (!function_exists('posix_getpwnam')) {
            throw new DalmException('posix_missing', 'The PHP posix extension is required.', 500);
        }
        $pw = posix_getpwnam($username);
        if (!is_array($pw)) {
            throw new DalmException('user_missing', 'The UNIX user does not exist.', 404);
        }
        if (!is_dir($cwd)) {
            throw new DalmException('cwd_missing', 'The working directory does not exist.', 400);
        }
        if (!self::exists('/usr/bin/systemd-run') && !self::exists('/bin/systemd-run')) {
            throw new DalmException(
                'systemd_run_missing',
                'systemd-run is required to execute commands as the hosting user.',
                500
            );
        }

        $command = self::normalizeCommand($command);
        $gid = (int) $pw['gid'];
        $group = $username;
        $groupInfo = function_exists('posix_getgrgid') ? posix_getgrgid($gid) : false;
        if (is_array($groupInfo) && !empty($groupInfo['name'])) {
            $group = (string) $groupInfo['name'];
        }

        $fullEnv = array_merge([
            'HOME' => (string) $pw['dir'],
            'USER' => $username,
            'LOGNAME' => $username,
            'PATH' => '/usr/local/bin:/usr/bin:/bin:/usr/sbin:/sbin',
            'LANG' => 'C.UTF-8',
            'LC_ALL' => 'C.UTF-8',
        ], $env);

        $envFile = self::writeEnvFile($fullEnv);
        $unit = 'dalm-cmd-' . bin2hex(random_bytes(8));
        $timeout = max(1, $timeout);

        $args = [
            'systemd-run',
            '--quiet',
            '--collect',
            '--pipe',
            '--wait',
            '--unit=' . $unit,
            '--uid=' . $username,
            '--gid=' . $group,
            '--working-directory=' . $cwd,
            '--property=EnvironmentFile=' . $envFile,
            '--property=RuntimeMaxSec=' . $timeout,
            '--property=TimeoutStopSec=30',
            '--property=NoNewPrivileges=yes',
            '--property=PrivateTmp=yes',
            '--property=ProtectSystem=strict',
            '--property=ProtectHome=no',
            '--property=RestrictAddressFamilies=AF_UNIX AF_INET AF_INET6',
            '--property=LockPersonality=yes',
            '--property=UMask=0022',
            '--',
        ];
        $args = array_merge($args, $command);

        $start = microtime(true);
        try {
            $result = self::runRoot($args, $timeout + 30, '/');
        } finally {
            @unlink($envFile);
        }

        $timedOut = in_array($result['exit_code'], [124, 143], true)
            || stripos($result['stderr'], 'timed out') !== false
            || stripos($result['stderr'], 'timeout') !== false;

        if ($logPath !== null && $logPath !== '') {
            Logger::appendUserLog(
                $username,
                $logPath,
                '$ ' . implode(' ', array_map(static fn (string $v): string => self::displayArg($v), $command)) . "\n"
                . $result['stdout'] . ($result['stderr'] !== '' ? "\n[stderr]\n" . $result['stderr'] : '') . "\n"
            );
        }

        return [
            'exit_code' => $result['exit_code'],
            'stdout' => $result['stdout'],
            'stderr' => $result['stderr'],
            'timed_out' => $timedOut,
            'duration' => microtime(true) - $start,
        ];
    }

    /**
     * Run a privileged command without a shell.
     *
     * @param list<string> $command
     * @param array<string,string> $env
     * @return array{exit_code:int,stdout:string,stderr:string,timed_out:bool,duration:float}
     */
    public static function runRoot(array $command, int $timeout = 120, string $cwd = '/', array $env = []): array
    {
        $command = self::normalizeCommand($command);
        $tmpOut = tempnam(sys_get_temp_dir(), 'dalm-root-out-');
        $tmpErr = tempnam(sys_get_temp_dir(), 'dalm-root-err-');
        if ($tmpOut === false || $tmpErr === false) {
            throw new DalmException('tmp_failed', 'Unable to create temporary files.', 500);
        }

        $start = microtime(true);
        $descriptors = [
            0 => ['file', '/dev/null', 'r'],
            1 => ['file', $tmpOut, 'w'],
            2 => ['file', $tmpErr, 'w'],
        ];

        $baseEnv = [
            'HOME' => '/root',
            'USER' => 'root',
            'LOGNAME' => 'root',
            'PATH' => '/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin',
            'LANG' => 'C.UTF-8',
            'LC_ALL' => 'C.UTF-8',
        ];

        $proc = @proc_open($command, $descriptors, $pipes, $cwd, array_merge($baseEnv, $env));
        if (!is_resource($proc)) {
            @unlink($tmpOut);
            @unlink($tmpErr);
            throw new DalmException('exec_failed', 'Unable to execute the system command.', 500);
        }

        $timedOut = false;
        $observedExit = null;
        while (true) {
            $status = proc_get_status($proc);
            if (!$status['running']) {
                if (isset($status['exitcode']) && is_int($status['exitcode']) && $status['exitcode'] >= 0) {
                    $observedExit = $status['exitcode'];
                }
                break;
            }
            if ((microtime(true) - $start) > $timeout) {
                $timedOut = true;
                proc_terminate($proc, 9);
                usleep(200000);
                break;
            }
            usleep(100000);
        }

        $code = proc_close($proc);
        if ($observedExit !== null) {
            $code = $observedExit;
        }

        $max = (int) Config::get('security.max_output_bytes', 2097152);
        $stdout = self::readLimited($tmpOut, $max);
        $stderr = self::readLimited($tmpErr, $max);
        @unlink($tmpOut);
        @unlink($tmpErr);

        return [
            'exit_code' => $timedOut ? 124 : (is_int($code) ? $code : 1),
            'stdout' => $stdout,
            'stderr' => $stderr,
            'timed_out' => $timedOut,
            'duration' => microtime(true) - $start,
        ];
    }

    /**
     * @param array<string,string> $env
     */
    private static function writeEnvFile(array $env): string
    {
        $dir = (string) Config::get('daemon.runtime_dir', sys_get_temp_dir());
        if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
            throw new DalmException('env_dir', 'Unable to create the runtime directory.', 500);
        }

        $path = $dir . '/env-' . bin2hex(random_bytes(8));
        $lines = [];
        foreach ($env as $key => $value) {
            if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', (string) $key)) {
                continue;
            }
            if (preg_match('/[\r\n]/', (string) $value)) {
                throw new DalmException('env_invalid', 'Invalid environment value.', 500);
            }
            $lines[] = $key . '=' . $value;
        }

        if (@file_put_contents($path, implode("\n", $lines) . "\n", LOCK_EX) === false) {
            throw new DalmException('env_write', 'Unable to write the environment file.', 500);
        }
        @chmod($path, 0600);
        return $path;
    }

    /**
     * @param list<string> $command
     * @return list<string>
     */
    private static function normalizeCommand(array $command): array
    {
        if ($command === []) {
            throw new DalmException('empty_command', 'Empty command.', 500);
        }
        foreach ($command as $part) {
            if (!is_string($part) || str_contains($part, "\0")) {
                throw new DalmException('invalid_command', 'Invalid command argument.', 500);
            }
        }
        return array_values($command);
    }

    private static function readLimited(string $file, int $max): string
    {
        if (!is_file($file)) {
            return '';
        }
        $size = filesize($file);
        if ($size === false || $size === 0) {
            return '';
        }
        $handle = @fopen($file, 'rb');
        if (!is_resource($handle)) {
            return '';
        }
        $data = (string) stream_get_contents($handle, $max);
        fclose($handle);
        if ($size > $max) {
            $data .= "\n...[output truncated]";
        }
        return Redactor::text($data);
    }

    private static function displayArg(string $arg): string
    {
        if (preg_match('/^[A-Za-z0-9_.,:\/=@%^~+-]+$/', $arg)) {
            return $arg;
        }
        return "'" . str_replace("'", "'\\''", $arg) . "'";
    }

    public static function exists(string $binary): bool
    {
        return is_string($binary) && $binary !== '' && is_executable($binary);
    }
}
