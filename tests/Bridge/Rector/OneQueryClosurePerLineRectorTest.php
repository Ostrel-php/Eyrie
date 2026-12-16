<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Tests\Bridge\Rector;

use PHPUnit\Framework\TestCase;

/** Runs Rector itself: its classes replace the ones of PHP-Parser, which the other tests use. */
final class OneQueryClosurePerLineRectorTest extends TestCase
{
    public function testQueriesAreWrittenWithOneCallPerLine(): void
    {
        $file = sys_get_temp_dir().'/eyrie-rector-'.getmypid().'.php';
        copy(__DIR__.'/Fixtures/before.txt', $file);
        $rector = implode(' ', array_map(escapeshellarg(...), [\PHP_BINARY, 'vendor/bin/rector', 'process', $file, '--config='.__DIR__.'/rector.php', '--clear-cache', '--no-progress-bar'])).' 2>&1';
        try {
            exec($rector, $output);
            self::assertStringEqualsFile(__DIR__.'/Fixtures/after.txt', (string) file_get_contents($file), implode("\n", $output));
            exec($rector.' --dry-run', $output, $code);
            self::assertSame(0, $code, 'the fixed code stays the same: '.implode("\n", $output));
        } finally {
            unlink($file);
        }
    }
}
