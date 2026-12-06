<?php
declare(strict_types=1);

namespace Dalm\DirectAdmin;

use Dalm\Core\Config;
use Dalm\Core\DalmException;
use Dalm\Core\Logger;
use Dalm\Core\ProcessRunner;

final class TaskQueue
{
    public static function add(string $line): void
    {
        $file = (string) Config::get('paths.task_queue');
        $line = trim($line);
        if ($line === '') {
            return;
        }

        $handle = @fopen($file, 'ab');
        if (!is_resource($handle)) {
            throw new DalmException('task_queue_open', 'Unable to open the DirectAdmin task queue.', 500);
        }

        if (flock($handle, LOCK_EX)) {
            fwrite($handle, $line . "\n");
            fflush($handle);
            flock($handle, LOCK_UN);
        }
        fclose($handle);
    }

    /**
     * @return array{exit_code:int,stdout:string,stderr:string}
     */
    public static function run(string $line, int $timeout = 90): array
    {
        $result = ProcessRunner::runRoot(['da', 'taskq', '--run', $line], $timeout);
        if ($result['exit_code'] !== 0) {
            Logger::system('warning', 'DirectAdmin taskq run failed', [
                'line' => $line,
                'exit_code' => $result['exit_code'],
                'stderr' => $result['stderr'],
            ]);
        }
        return $result;
    }

    public static function rewriteUser(string $username): void
    {
        $line = 'action=rewrite&value=httpd&user=' . $username;
        self::add($line);
        self::run($line);
        sleep(1);
    }
}
