<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Tests\Bridge\Rector;

use Eyrie\Closure\LambdaCompiler;
use Eyrie\Closure\Warmer;
use Eyrie\Sql\Postgres;
use Eyrie\Sql\SqlLanguage;
use PHPUnit\Framework\TestCase;

/** Runs Rector itself: its classes replace the ones of PHP-Parser, which the other tests use. */
final class TranslatableClosureRectorTest extends TestCase
{
    private const string FIXTURES = __DIR__.'/Fixtures/Closures';

    public function testTheClosuresCanBeTranslated(): void
    {
        $file = sys_get_temp_dir().'/eyrie-closures-'.getmypid().'.php';
        copy(self::FIXTURES.'/before.txt', $file);
        $command = implode(' ', array_map(escapeshellarg(...), [\PHP_BINARY, 'vendor/bin/rector', 'process', $file, '--config='.__DIR__.'/closures.php', '--clear-cache', '--no-progress-bar'])).' 2>&1';
        try {
            exec($command, $output);
            self::assertStringEqualsFile(self::FIXTURES.'/after.txt', (string) file_get_contents($file), implode("\n", $output));
            exec($command.' --dry-run', $output, $code);
            self::assertSame(0, $code, 'the fixed code stays the same: '.implode("\n", $output));

            // what is left has no equivalent: the engine of Eyrie refuses it, and nothing else
            require_once $file;
            $errors = new Warmer(new LambdaCompiler(new SqlLanguage(new Postgres()), null))->warm([$file])['errors'];
            self::assertCount(1, $errors, implode("\n", $errors));
            self::assertStringContainsString('$c->getLabel()', $errors[0]);
        } finally {
            unlink($file);
        }
    }
}
