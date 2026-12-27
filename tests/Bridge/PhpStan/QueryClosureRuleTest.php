<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Tests\Bridge\PhpStan;

use PHPUnit\Framework\TestCase;

/** Runs PHPStan itself, with extension.neon as in an application. */
final class QueryClosureRuleTest extends TestCase
{
    public function testUntranslatableClosuresAreReported(): void
    {
        self::assertSame([
            [23, 'Query closure: Expression cannot be translated to SQL: `$u->fullName()`'],
            [48, 'Query closure: Function cannot be translated to SQL: `ucfirst($u->email)`'],
            [49, 'Query closure: App\User::$orders is a collection: use array_any(), array_all() or count()'],
            [55, 'Query closure: 2 lambdas have the same signature: put them on separate lines'],
            [55, 'Query closure: 2 lambdas have the same signature: put them on separate lines'],
            [61, 'Query closure: Eyrie\Tests\Bridge\PhpStan\Fixtures\Broken::$rows: a Iterator cannot be stored in a column. Add #[ValueObject] to the property, or to its class'],
            [67, 'Query closure: Unknown named parameter $colunm'],
        ], self::errors('Queries.php'));
    }

    public function testTheClosuresOnDocumentsAreTranslatedToMongoDB(): void
    {
        self::assertSame([
            [34, 'Query closure: $customer->name is stored in another document, which MongoDB would join before it filters. Query it first: in_array($customer, $store->from(Customer::class)->where(fn(Customer $x) => $x->name ...)->toList(), true)'],
            [36, 'Query closure: Function cannot be translated to MongoDB: `ucfirst($l->sku)`'],
        ], self::errors('DocumentQueries.php'));
    }

    /** @return list<array{int, string}> the line and the message of the errors in a fixture */
    private static function errors(string $fixture): array
    {
        $file = __DIR__.'/Fixtures/'.$fixture;
        // SHELL_VERBOSITY: a console command tested before may have set it, and PHPStan would print diagnostics
        exec('SHELL_VERBOSITY=0 '.implode(' ', array_map(escapeshellarg(...), [\PHP_BINARY, 'vendor/bin/phpstan', 'analyse', '--configuration='.__DIR__.'/phpstan.neon', '--error-format=json', '--no-progress', '--memory-limit=1G', $file])).' 2>&1', $output);

        $report = json_decode((string) end($output), true);
        self::assertIsArray($report, implode("\n", $output));
        self::assertIsArray($report['files']);
        $errors = [];
        foreach ($report['files'] as $reported) {
            self::assertIsArray($reported);
            self::assertIsArray($reported['messages']);
            foreach ($reported['messages'] as $message) {
                self::assertIsArray($message);
                self::assertSame('eyrie.untranslatable', $message['identifier']);
                self::assertIsInt($message['line']);
                self::assertIsString($message['message']);
                $errors[] = [$message['line'], $message['message']];
            }
        }
        sort($errors);

        return $errors;
    }
}
