#!/usr/local/bin/php
<?php
declare(strict_types=1);

require dirname(__DIR__) . '/app/bootstrap.php';

use Dalm\Jobs\JobRunner;

$jobId = $argv[1] ?? '';
if (!preg_match('/^[a-f0-9-]{36}$/', $jobId)) {
    fwrite(STDERR, "invalid job id\n");
    exit(2);
}

try {
    (new JobRunner())->run($jobId);
} catch (Throwable $e) {
    fwrite(STDERR, 'job runner error: ' . $e->getMessage() . "\n");
    exit(1);
}
