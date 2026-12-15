<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Tests;

use Eyrie\Database;
use Eyrie\Exception\UntranslatableExpression;
use Eyrie\Tests\Fixtures\Sample;
use PHPUnit\Framework\Attributes\DataProvider;

/** Each closure must give the same values in SQL and in PHP on the loaded entities, in a time zone that changes its time. */
final class FunctionsIntegrationTest extends TestCase
{
    private const array TEXTS = ['', 'x', 'abc', "  tab\t\n x \r\n", 'été à la mer', 'aXbX', "it's", 'cabbac', '  ', 'a\\b"c', 'abcabcabc'];

    private Database $database;
    private string $zone;

    protected function setUp(): void
    {
        if (false === getenv('DB_DSN')) {
            self::markTestSkipped('DB_DSN missing: run with make test');
        }
        $this->zone = date_default_timezone_get();
        date_default_timezone_set('Europe/Paris');
        $this->database = self::db(new \PDO((string) getenv('DB_DSN'), (string) getenv('DB_USER'), (string) getenv('DB_PASSWORD')));
        // the time zone of the session must not matter
        $this->database->pdo->exec("SET TIME ZONE 'Asia/Tokyo'; CREATE TEMP TABLE samples (id SERIAL PRIMARY KEY, text TEXT NOT NULL, start TIMESTAMPTZ NOT NULL, \"end\" TIMESTAMPTZ NULL, local TIMESTAMP NOT NULL)");
        $random = new \Random\Randomizer(new \Random\Engine\Mt19937(3));
        $dates = array_map(static fn (string $date) => new \DateTimeImmutable($date), ['2024-01-31 10:00', '2024-02-29 23:59:59', '2026-03-28 12:00', '2026-03-29 12:00', '2026-10-24 12:00', '2026-10-25 12:00', '2026-12-31 23:30', '2027-01-01 00:15', '2023-08-31 00:00']);
        while (\count($dates) < 200) {
            $date = new \DateTimeImmutable('@'.$random->getInt(1_500_000_000, 1_900_000_000))->setTimezone(new \DateTimeZone('Europe/Paris'));
            // the hour repeated at the end of summer time names two instants: PHP and PostgreSQL may choose a different one
            if (3 < (int) $date->format('G')) {
                $dates[] = $date;
            }
        }
        $samples = [];
        foreach ($dates as $i => $date) {
            $samples[] = new Sample(self::TEXTS[$i % \count(self::TEXTS)], $date, 0 === $i % 5 ? null : $dates[$random->getInt(0, 199)], $date);
        }
        $this->database->insert(...$samples);
    }

    protected function tearDown(): void
    {
        if (isset($this->zone)) {
            date_default_timezone_set($this->zone);
        }
    }

    /** @return iterable<string, array{\Closure(Sample): mixed}> */
    public static function values(): iterable
    {
        yield 'mb_substr from the start' => [static fn (Sample $s) => mb_substr($s->text, 1)];
        yield 'mb_substr with a length' => [static fn (Sample $s) => mb_substr($s->text, 0, 2)];
        yield 'mb_substr from the end' => [static fn (Sample $s) => mb_substr($s->text, -2)];
        yield 'mb_substr from the end with a length' => [static fn (Sample $s) => mb_substr($s->text, -3, 2)];
        yield 'mb_substr without the end' => [static fn (Sample $s) => mb_substr($s->text, 1, -1)];
        yield 'mb_substr, both from the end' => [static fn (Sample $s) => mb_substr($s->text, -3, -1)];
        foreach ([[2, null], [-4, 2], [1, 0], [0, -2]] as [$start, $length]) {
            yield "mb_substr with variables: $start, ".($length ?? 'null') => [static fn (Sample $s) => mb_substr($s->text, $start, $length)];
        }
        $needle = 'X';
        yield 'mb_strpos' => [static fn (Sample $s) => mb_strpos($s->text, $needle)];
        yield 'mb_strpos with an offset' => [static fn (Sample $s) => mb_strpos($s->text.'    ', 'b', 2)];
        yield 'mb_strpos, not found' => [static fn (Sample $s) => false === mb_strpos($s->text, 'b')];
        yield 'mb_strpos, found' => [static fn (Sample $s) => false !== mb_strpos($s->text, 'b') && mb_strlen($s->text) > 3];
        yield 'mb_strpos, not at the start' => [static fn (Sample $s) => 0 !== mb_strpos($s->text, 'a')];
        yield 'mb_strpos, negated' => [static fn (Sample $s) => !(0 === mb_strpos($s->text, 'a'))];
        yield 'sqrt' => [static fn (Sample $s) => sqrt($s->id * 4)];
        yield 'trim' => [static fn (Sample $s) => trim($s->text)];
        yield 'ltrim' => [static fn (Sample $s) => ltrim($s->text)];
        yield 'rtrim' => [static fn (Sample $s) => rtrim($s->text)];
        $characters = 'a..cx';
        yield 'trim with characters' => [static fn (Sample $s) => trim($s->text, 'ab')];
        yield 'trim with a range' => [static fn (Sample $s) => trim($s->text, $characters)];

        foreach (['+1 month', '-1 month', '13 months', '-1 year', '+1 day', '-45 days', '2 weeks', '+5 hours', '-90 minutes', '+1 month -2 days 3 hours', '40000 sec'] as $duration) {
            yield "modify $duration" => [static fn (Sample $s) => $s->start->modify($duration)];
        }
        yield 'modify twice' => [static fn (Sample $s) => $s->start->modify('+1 month')->modify('-1 day')->format('Y-m-d H:i:s')];
        yield 'modify a nullable date' => [static fn (Sample $s) => $s->end?->modify('+1 year')];
        yield 'format' => [static fn (Sample $s) => $s->start->format('Y-m-d H:i:s')];
        yield 'format every letter' => [static fn (Sample $s) => $s->start->format('d D j l N W F m M n o Y y a A g G h H i s u v')];
        yield 'format without separators' => [static fn (Sample $s) => $s->start->format('yYmdHisjn')];
        yield 'format with texts' => [static fn (Sample $s) => $s->start->format('\\W\\e\\e\\k W "o" \'y\' \\\\ [d] 100%')];
        yield 'format a nullable date' => [static fn (Sample $s) => $s->end?->format('Y')];
        yield 'format another date' => [static fn (Sample $s) => ($s->end ?? $s->start)->format('Y-m-d')];
        $newYork = new \DateTimeZone('America/New_York');
        yield 'another time zone' => [static fn (Sample $s) => $s->start->setTimezone($newYork)->format('Y-m-d H:i')];
        yield 'an offset' => [static fn (Sample $s) => $s->start->setTimezone(new \DateTimeZone('+05:30'))->format('Y-m-d H:i')];
        yield 'modify in another time zone' => [static fn (Sample $s) => $s->start->setTimezone($newYork)->modify('+1 month')->format('Y-m-d H:i')];
        $date = new \DateTimeImmutable('2025-06-15 08:00', new \DateTimeZone('Europe/Paris'));
        yield 'days since a date' => [static fn (Sample $s) => $date->diff($s->start)->days];
        yield 'days until a date' => [static fn (Sample $s) => $s->start->diff($date)->days];
        yield 'days between two columns' => [static fn (Sample $s) => $s->end?->diff($s->start)->days];
        yield 'a column without time zone' => [static fn (Sample $s) => $s->local->format('Y-m-d H:i')];
        yield 'modify a column without time zone' => [static fn (Sample $s) => $s->local->modify('+1 month')];
        yield 'days with a column without time zone' => [static fn (Sample $s) => $s->local->diff($date)->days];
        yield 'compared with a modified date' => [static fn (Sample $s) => $s->start->modify('+1 month') > $date];
        yield 'or' => [static fn (Sample $s) => 'abc' === $s->text || $s->start > $date || null === $s->end];
    }

    /** @param \Closure(Sample): mixed $value */
    #[DataProvider('values')]
    public function testSqlGivesTheValuesOfPhp(\Closure $value): void
    {
        $samples = $this->database->from(Sample::class)->orderBy(static fn (Sample $s) => $s->id)->toList();
        $expected = array_map(self::comparable(...), array_map($value, $samples));

        self::assertSame($expected, array_map(self::comparable(...), $this->database->from(Sample::class)->orderBy(static fn (Sample $s) => $s->id)->select($value)->toList()));
    }

    public function testDatesAreInTheTimeZoneOfPhp(): void
    {
        $sample = $this->database->from(Sample::class)->orderBy(static fn (Sample $s) => $s->id)->first();

        self::assertSame('2024-01-31 10:00 Europe/Paris', $sample?->start->format('Y-m-d H:i e'));
    }

    public function testGroupsByMonth(): void
    {
        $samples = $this->database->from(Sample::class)->toList();
        $expected = array_count_values(array_map(static fn (Sample $s) => $s->start->format('Y-m'), $samples));
        ksort($expected);

        $groups = $this->database->from(Sample::class)->groupBy(static fn (Sample $s) => $s->start->format('Y-m'), static fn (string $month, array $rows) => [$month, \count($rows)])->toList();
        self::assertSame($expected, array_column($groups, 1, 0));
    }

    /** @return iterable<string, array{\Closure(Sample): mixed, string}> */
    public static function refused(): iterable
    {
        yield 'substr' => [static fn (Sample $s) => substr($s->text, 1), 'substr() counts bytes, and the database characters: use mb_substr()'];
        yield 'strpos' => [static fn (Sample $s) => strpos($s->text, 'a'), 'use mb_strpos()'];
        yield 'not a duration' => [static fn (Sample $s) => $s->start->modify('first day of next month'), 'modify() only takes durations in a query'];
        yield 'unknown letter' => [static fn (Sample $s) => $s->start->format('Y-m-d e'), 'The letter e of format(\'Y-m-d e\') has no equivalent'];
        $pattern = 'Y';
        yield 'dynamic pattern' => [static fn (Sample $s) => $s->start->format($pattern), 'The pattern of format() must be a literal'];
        yield 'not a date' => [static fn (Sample $s) => $s->text->format('Y'), 'are the ones of a date']; // @phpstan-ignore method.nonObject (the closure is never called)
        yield 'other property of diff' => [static fn (Sample $s) => $s->start->diff($s->local)->m, 'Only the days of a difference'];
        yield 'loose comparison' => [static fn (Sample $s) => false == mb_strpos($s->text, 'a'), 'In PHP, 0 == false'];
    }

    /** @param \Closure(Sample): mixed $value */
    #[DataProvider('refused')]
    public function testWhatDiffersFromPhpIsRefused(\Closure $value, string $message): void
    {
        $this->expectException(UntranslatableExpression::class);
        $this->expectExceptionMessage($message);
        $this->database->from(Sample::class)->select($value)->toSql();
    }

    public function testADurationKnownAtRunTimeIsChecked(): void
    {
        $duration = 'tomorrow';
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage("'tomorrow' given");
        $this->database->from(Sample::class)->where(static fn (Sample $s) => $s->start->modify($duration) > $s->local)->toSql();
    }

    private static function comparable(mixed $value): mixed
    {
        return $value instanceof \DateTimeInterface ? $value->format('Y-m-d H:i:s.u e') : $value;
    }
}
