<?php

declare(strict_types=1);

namespace Eyrie\Tests;

use Eyrie\Database;

abstract class TestCase extends \PHPUnit\Framework\TestCase
{
    protected static function cacheDir(): string
    {
        return sys_get_temp_dir() . '/eyrie-tests-' . getmypid();
    }

    /** Placeholder database: translation tests run nothing. */
    protected static function db(?\PDO $pdo = null): Database
    {
        return new Database($pdo ?? new \PDO('sqlite::memory:'), static::cacheDir());
    }

    public static function tearDownAfterClass(): void
    {
        array_map(unlink(...), glob(static::cacheDir() . '/*') ?: []);
        @rmdir(static::cacheDir());
    }
}
