<?php

declare(strict_types=1);

namespace Eyrie\Tests;

use App\User;
use Eyrie\Database;

final class CacheTest extends TestCase
{
    public function testMemoryThenFileCache(): void
    {
        $query = static fn(Database $db, int $min) => $db->from(User::class)->where(fn(User $u) => $u->age > $min)->toSql();

        $db = self::db();
        self::assertSame([18], $query($db, 18)[1]);
        self::assertSame([40], $query($db, 40)[1]);
        self::assertSame(['memory' => 1, 'file' => 0, 'compiled' => 1], $db->compiler->stats);

        // new process (next FPM request): nothing in memory, the compiled file is enough
        $other = self::db();
        self::assertSame([7], $query($other, 7)[1]);
        self::assertSame(['memory' => 0, 'file' => 1, 'compiled' => 0], $other->compiler->stats);
    }

    public function testSourceChangeIsRecompiledOnlyWithAutoReload(): void
    {
        $source = static::cacheDir() . '/source.php';
        $write = static function (string $body, int $mtime) use ($source): void {
            file_put_contents($source, "<?php return fn(\\App\\User \$u) => $body;\n");
            touch($source, $mtime);
        };
        $sql = static fn(Database $db) => $db->from(User::class)->where(require $source)->toSql()[0];

        $write('$u->age > 1', time() - 100);
        self::assertStringEndsWith('(t0."age" > 1)', $sql(self::db()));

        $write('$u->age > 2', time());
        self::assertStringEndsWith('(t0."age" > 1)', $sql(new Database(new \PDO('sqlite::memory:'), static::cacheDir(), autoReload: false)), 'production: the cache is authoritative');
        self::assertStringEndsWith('(t0."age" > 2)', $sql(self::db()), 'development: compiled again');
    }
}
