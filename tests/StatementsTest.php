<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Tests;

use Eyrie\Schema\Statements;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class StatementsTest extends TestCase
{
    /** @return iterable<string, array{string, list<string>}> */
    public static function files(): iterable
    {
        yield 'empty' => ["\n-- nothing; here\n/* ; */\n# ;", []];
        yield 'without a last semicolon' => ["SELECT 1;\nSELECT 2", ['SELECT 1', 'SELECT 2']];
        yield 'texts and names' => ["SELECT ';', 'it''s;', 'a\\';', \";\", `;`; SELECT 2;;", ["SELECT ';', 'it''s;', 'a\\';', \";\", `;`", 'SELECT 2']];
        yield 'comments' => ["-- it's a comment\nSELECT 1 -- it's; one\n+ 2 /* ; */ - 3--1 # ;\n; SELECT 4/2;", ["SELECT 1 -- it's; one\n+ 2 /* ; */ - 3--1 # ;", 'SELECT 4/2']];
        yield 'a body' => ["SELECT 1;\nDELIMITER //\nCREATE TRIGGER t BEGIN SET a = 1/2; SET b = 2; END //\ndelimiter ;\nSELECT 2;", ['SELECT 1', 'CREATE TRIGGER t BEGIN SET a = 1/2; SET b = 2; END', 'SELECT 2']];
        yield 'mysqldump' => ["/*!40101 SET NAMES utf8mb4 */;\nDELIMITER ;;\r\n/*!50003 CREATE TRIGGER t BEGIN SET a = ';'; END */;;\r\nDELIMITER ;\r\n", ['/*!40101 SET NAMES utf8mb4 */', "/*!50003 CREATE TRIGGER t BEGIN SET a = ';'; END */"]];
        $text = str_repeat("a;''\\'", 200_000);
        yield 'a long text' => ["INSERT INTO t VALUES ('$text'); SELECT 1", ["INSERT INTO t VALUES ('$text')", 'SELECT 1']];
    }

    /** @param list<string> $expected */
    #[DataProvider('files')]
    public function testStatementsAreSeparated(string $sql, array $expected): void
    {
        self::assertTrue($expected === Statements::split($sql));
    }
}
