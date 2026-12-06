<?php
declare(strict_types=1);

namespace Dalm\Daemon;

use Dalm\Api\Dispatcher;
use Dalm\Core\Config;
use Dalm\Core\DalmException;
use Dalm\Core\Database;
use Dalm\Core\Logger;
use Dalm\Core\ProcessRunner;
use Dalm\Jobs\JobService;
use Throwable;

final class Server
{
    private bool $running = true;

    public function run(): void
    {
        if (function_exists('posix_geteuid') && posix_geteuid() !== 0) {
            fwrite(STDERR, "dalmd must run as root.\n");
            exit(1);
        }
        $this->prepareDirectories();
        Database::init();
        JobService::recoverStale();

        $socketPath = (string) Config::get('daemon.socket');
        if (file_exists($socketPath)) {
            @unlink($socketPath);
        }

        $errno = 0;
        $errstr = '';
        $server = @stream_socket_server(
            'unix://' . $socketPath,
            $errno,
            $errstr,
            STREAM_SERVER_BIND | STREAM_SERVER_LISTEN
        );
        if (!is_resource($server)) {
            Logger::system('error', 'Unable to bind daemon socket', ['error' => $errstr]);
            fwrite(STDERR, "Unable to bind socket: {$errstr}\n");
            exit(1);
        }

        @chmod($socketPath, 0666);
        @chown($socketPath, 0);
        @chgrp($socketPath, 0);

        if (function_exists('pcntl_async_signals')) {
            pcntl_async_signals(true);
        }
        $shutdown = function (): void {
            $this->running = false;
        };
        if (function_exists('pcntl_signal')) {
            pcntl_signal(SIGTERM, $shutdown);
            pcntl_signal(SIGINT, $shutdown);
        }

        Logger::system('info', 'dalmd started', ['socket' => $socketPath]);
        @chmod((string) Config::get('daemon.log'), 0600);

        while ($this->running) {
            $client = @stream_socket_accept($server, 1);
            if (!is_resource($client)) {
                $this->dispatchJobs();
                continue;
            }

            try {
                $this->handleClient($client);
            } catch (Throwable $e) {
                Logger::system('error', 'Unhandled request error', ['error' => $e->getMessage()]);
            } finally {
                @fclose($client);
            }

            $this->dispatchJobs();
        }

        @fclose($server);
        @unlink($socketPath);
        Logger::system('info', 'dalmd stopped');
    }

    /**
     * @param resource $client
     */
    private function handleClient($client): void
    {
        stream_set_timeout($client, 10);
        $max = (int) Config::get('daemon.max_request_bytes', 1048576);
        $line = fgets($client, $max + 1);
        if ($line === false || trim($line) === '') {
            $this->write($client, ['ok' => false, 'error' => ['code' => 'empty', 'message' => 'Empty request.', 'status' => 400]]);
            return;
        }
        if (strlen($line) > $max) {
            $this->write($client, ['ok' => false, 'error' => ['code' => 'too_large', 'message' => 'Request too large.', 'status' => 413]]);
            return;
        }

        $request = json_decode(trim($line), true);
        if (!is_array($request)) {
            $this->write($client, ['ok' => false, 'error' => ['code' => 'bad_json', 'message' => 'Invalid JSON.', 'status' => 400]]);
            return;
        }

        $meta = is_array($request['meta'] ?? null) ? $request['meta'] : [];
        $oldIp = getenv('REMOTE_ADDR');
        $oldUa = getenv('HTTP_USER_AGENT');
        putenv('REMOTE_ADDR=' . substr((string) ($meta['ip'] ?? ''), 0, 64));
        putenv('HTTP_USER_AGENT=' . substr((string) ($meta['ua'] ?? ''), 0, 255));

        try {
            $data = (new Dispatcher())->handle($request);
            $this->write($client, ['ok' => true, 'data' => $data]);
        } catch (DalmException $e) {
            if (in_array($e->errorCode(), ['auth_failed', 'auth_required'], true)) {
                Logger::system('warning', 'Daemon authentication failed', [
                    'ip' => (string) ($meta['ip'] ?? ''),
                ]);
            }
            $this->write($client, [
                'ok' => false,
                'error' => [
                    'code' => $e->errorCode(),
                    'message' => $e->getMessage(),
                    'status' => $e->httpStatus(),
                ],
            ]);
        } catch (Throwable $e) {
            Logger::system('error', 'Request failed', [
                'method' => (string) ($request['method'] ?? ''),
                'error' => $e->getMessage(),
            ]);
            $this->write($client, [
                'ok' => false,
                'error' => [
                    'code' => 'internal_error',
                    'message' => 'An internal error occurred. Check the server log.',
                    'status' => 500,
                ],
            ]);
        } finally {
            putenv($oldIp === false ? 'REMOTE_ADDR' : 'REMOTE_ADDR=' . $oldIp);
            putenv($oldUa === false ? 'HTTP_USER_AGENT' : 'HTTP_USER_AGENT=' . $oldUa);
        }
    }

    /**
     * @param resource $client
     * @param array<string,mixed> $payload
     */
    private function write($client, array $payload): void
    {
        $json = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($json !== false) {
            @fwrite($client, $json . "\n");
        }
    }

    private function dispatchJobs(): void
    {
        $running = (int) Database::pdo()->query("SELECT COUNT(*) FROM jobs WHERE status = 'running'")->fetchColumn();
        $max = max(1, (int) Config::get('daemon.max_jobs', 3));
        $free = $max - $running;
        if ($free <= 0) {
            return;
        }

        foreach (JobService::claimNext($free) as $job) {
            $jobId = (string) $job['id'];
            if (!JobService::markDispatched($jobId)) {
                continue;
            }

            $unit = 'dalm-job-' . str_replace('-', '', $jobId) . '-' . bin2hex(random_bytes(2));
            $command = [
                'systemd-run',
                '--quiet',
                '--collect',
                '--unit=' . $unit,
                PHP_BINARY,
                DALM_ROOT . '/daemon/job-runner.php',
                $jobId,
            ];

            try {
                $result = ProcessRunner::runRoot($command, 30);
                if ($result['exit_code'] !== 0) {
                    JobService::markFinished($jobId, 'failed', 1, 'Unable to start the job runner: ' . trim($result['stderr']));
                    Logger::system('error', 'Unable to start job runner', [
                        'job' => $jobId,
                        'stderr' => $result['stderr'],
                    ]);
                }
            } catch (\Throwable $e) {
                JobService::markFinished($jobId, 'failed', 1, 'Unable to start the job runner.');
                Logger::system('error', 'Job runner start failed', [
                    'job' => $jobId,
                    'error' => $e->getMessage(),
                ]);
            }
        }
    }

    private function prepareDirectories(): void
    {
        $dirs = [
            dirname((string) Config::get('daemon.db')) => 0700,
            dirname((string) Config::get('daemon.log')) => 0700,
            dirname((string) Config::get('daemon.socket')) => 0755,
            (string) Config::get('daemon.lock_dir') => 0700,
            (string) Config::get('daemon.runtime_dir') => 0700,
        ];

        foreach ($dirs as $dir => $mode) {
            if (!is_dir($dir) && !@mkdir($dir, $mode, true) && !is_dir($dir)) {
                fwrite(STDERR, "Unable to create directory: {$dir}\n");
                exit(1);
            }
            @chmod($dir, $mode);
        }
    }
}
