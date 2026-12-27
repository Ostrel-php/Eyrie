<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Tests\Bridge\PhpCsFixer;

use Eyrie\Bridge\PhpCsFixer\OneQueryClosurePerLineFixer;
use Eyrie\Closure\LambdaCompiler;
use Eyrie\Closure\Warmer;
use Eyrie\Sql\Postgres;
use Eyrie\Sql\SqlLanguage;
use PhpCsFixer\Tokenizer\Tokens;
use PhpCsFixer\WhitespacesFixerConfig;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class OneQueryClosurePerLineFixerTest extends TestCase
{
    /** @return iterable<string, array{0: string, 1?: string}> the code, and the fixed one when it changes */
    public static function codes(): iterable
    {
        yield 'one closure' => ['$db->from(User::class)->where(fn (User $u) => $u->active)->first();'];
        yield 'one call with two closures' => ['$db->from(User::class)->groupBy(fn (User $u) => $u->age, fn (int $age, array $users) => count($users))->toList();'];
        yield 'closures nested in the one of a query' => ['$db->from(User::class)->where(fn (User $u) => $db->from(Ban::class)->where(fn (Ban $b) => $b->active)->any(fn (Ban $b) => $b->email === $u->email));'];
        yield 'calls without closures' => ['$query->where($a)->where($b)->update([$c]);'];
        yield 'another method' => ['$users->map(fn (User $u) => $u->name)->filter(fn (string $name) => \'\' !== $name);'];
        yield 'already on several lines' => ["\$db->from(User::class)\n    ->where(fn (User \$u) => \$u->active)\n    ->select(fn (User \$u) => \$u->name);"];

        yield 'a chain' => [
            '$names = $this->db->from(User::class)->where(fn (User $u) => $u->active)->select(static fn (User $u) => $u->name)->toList();',
            <<<'PHP'
                $names = $this->db->from(User::class)
                    ->where(fn (User $u) => $u->active)
                    ->select(static fn (User $u) => $u->name)
                    ->toList();
                PHP,
        ];
        yield 'a query of a variable' => [
            '$query->where(fn (User $u) => $u->active) -> orderBy(fn (User $u) => $u->name)->first()?->name;',
            <<<'PHP'
                $query
                    ->where(fn (User $u) => $u->active)
                    -> orderBy(fn (User $u) => $u->name)
                    ->first()?->name;
                PHP,
        ];
        yield 'two queries' => [
            '$counts = [$db->from(User::class)->where(fn (User $u) => $u->active)->count(), $db->from(User::class)->where(fn (User $u) => !$u->active)->count()];',
            <<<'PHP'
                $counts = [$db->from(User::class)
                    ->where(fn (User $u) => $u->active)
                    ->count(), $db->from(User::class)
                    ->where(fn (User $u) => !$u->active)
                    ->count()];
                PHP,
        ];
        yield 'a chain half on several lines' => [
            <<<'PHP'
                $query
                    ->take(10) // the best ones
                    ->where(fn (User $u) => $u->active)->orderBy(fn (User $u) => $u->name)
                    ->toList();
                PHP,
            <<<'PHP'
                $query
                    ->take(10) // the best ones
                    ->where(fn (User $u) => $u->active)
                    ->orderBy(fn (User $u) => $u->name)
                    ->toList();
                PHP,
        ];
        yield 'a closure of several lines, in a transaction' => [
            <<<'PHP'
                $db->transaction(function (Database $db) {
                    return $db->from(User::class)->where(fn (User $u) => $u->active)->orderBy(function (User $u) {
                        return $u->name;
                    })->toList();
                });
                PHP,
            <<<'PHP'
                $db->transaction(function (Database $db) {
                    return $db->from(User::class)
                        ->where(fn (User $u) => $u->active)
                        ->orderBy(function (User $u) {
                            return $u->name;
                        })
                        ->toList();
                });
                PHP,
        ];
    }

    #[DataProvider('codes')]
    public function testFix(string $code, ?string $fixed = null): void
    {
        $fixed ??= $code;
        self::assertSame($fixed, self::fix($code));
        self::assertSame($fixed, self::fix($fixed), 'the fixed code stays the same');
    }

    public function testIndentationOfTheProject(): void
    {
        $fixed = self::fix("if (\$a) {\r\n\tfoo(\$q->where(fn (User \$u) => \$u->a)->where(fn (User \$u) => \$u->b));\r\n}", new WhitespacesFixerConfig("\t", "\r\n"));

        self::assertSame("if (\$a) {\r\n\tfoo(\$q\r\n\t\t->where(fn (User \$u) => \$u->a)\r\n\t\t->where(fn (User \$u) => \$u->b));\r\n}", $fixed);
    }

    public function testFixedQueriesAreTranslated(): void
    {
        $code = 'namespace App; function counts(\Eyrie\Database $db): array { return [$db->from(User::class)->where(fn (User $u) => $u->age > 18)->count(), $db->from(User::class)->where(fn (User $u) => $u->age < 18)->count()]; }';
        $file = (string) tempnam(sys_get_temp_dir(), 'eyrie');
        $warmer = new Warmer(new LambdaCompiler(new SqlLanguage(new Postgres()), null));
        try {
            file_put_contents($file, "<?php\n$code");
            self::assertCount(2, $warmer->warm([$file])['errors']);
            file_put_contents($file, "<?php\n".self::fix($code));
            self::assertSame(['compiled' => 2, 'errors' => []], $warmer->warm([$file]));
        } finally {
            unlink($file);
        }
    }

    private static function fix(string $code, WhitespacesFixerConfig $config = new WhitespacesFixerConfig()): string
    {
        $tokens = Tokens::fromCode("<?php\n$code");
        $fixer = new OneQueryClosurePerLineFixer();
        $fixer->setWhitespacesConfig($config);
        if ($fixer->isCandidate($tokens)) {
            $fixer->fix(new \SplFileInfo(__FILE__), $tokens);
        }

        return substr($tokens->generateCode(), \strlen("<?php\n"));
    }
}
