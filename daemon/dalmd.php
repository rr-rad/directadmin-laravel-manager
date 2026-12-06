#!/usr/local/bin/php
<?php
declare(strict_types=1);

require dirname(__DIR__) . '/app/bootstrap.php';

use Dalm\Daemon\Server;

(new Server())->run();
