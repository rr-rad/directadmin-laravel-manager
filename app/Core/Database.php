<?php
declare(strict_types=1);

namespace Dalm\Core;

use PDO;
use PDOException;
use Throwable;

final class Database
{
    private static ?PDO $pdo = null;

    public static function pdo(): PDO
    {
        if (self::$pdo instanceof PDO) {
            return self::$pdo;
        }

        $path = (string) Config::get('daemon.db');
        $dir = dirname($path);
        if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
            throw new DalmException('db_dir', 'Unable to create the database directory.', 500);
        }

        try {
            $pdo = new PDO('sqlite:' . $path, null, null, [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES => false,
            ]);
            $pdo->exec('PRAGMA journal_mode = WAL');
            $pdo->exec('PRAGMA synchronous = NORMAL');
            $pdo->exec('PRAGMA foreign_keys = ON');
            $pdo->exec('PRAGMA busy_timeout = 5000');
            @chmod($path, 0600);
        } catch (PDOException $e) {
            throw new DalmException('db_open', 'Unable to open the control database.', 500, $e);
        }

        return self::$pdo = $pdo;
    }

    public static function reset(): void
    {
        self::$pdo = null;
    }

    public static function init(): void
    {
        $schema = DALM_ROOT . '/database/schema.sql';
        if (!is_file($schema)) {
            throw new DalmException('db_schema_missing', 'Database schema file is missing.', 500);
        }

        self::pdo()->exec((string) file_get_contents($schema));
    }

    /**
     * @template T
     * @param callable(PDO):T $callback
     * @return T
     */
    public static function transaction(callable $callback): mixed
    {
        $pdo = self::pdo();
        $pdo->exec('BEGIN IMMEDIATE');
        try {
            $result = $callback($pdo);
            $pdo->exec('COMMIT');
            return $result;
        } catch (Throwable $e) {
            try {
                $pdo->exec('ROLLBACK');
            } catch (Throwable) {
                // Ignore rollback failures.
            }
            throw $e;
        }
    }

    public static function now(): int
    {
        return time();
    }
}
