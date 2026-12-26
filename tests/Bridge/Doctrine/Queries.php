<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Tests\Bridge\Doctrine;

use Doctrine\ORM\EntityManager;
use Eyrie\Bridge\Doctrine\ParameterType;
use Eyrie\Database;
use Eyrie\Tests\Bridge\Doctrine\Fixtures\Status;

/** The queries of Doctrine, and the code that they become. */
final class Queries
{
    private const string E = 'Eyrie\Tests\Bridge\Doctrine\Fixtures\Doctrine\\';
    private const string F = 'Eyrie\Tests\Bridge\Doctrine\Fixtures\\';

    /** @return array<string, mixed> the variables of the code around the queries */
    public static function values(?EntityManager $doctrine, ?Database $eyrie = null): array
    {
        $entity = static function (string $class, int $id) use ($doctrine, $eyrie): ?object {
            $name = str_replace('Doctrine\\', null === $doctrine ? 'Eyrie\\' : 'Doctrine\\', substr(self::E, \strlen(self::F))).$class;
            $class = self::F.$name;
            \assert(class_exists($class));

            return $doctrine?->getReference($class, $id) ?? $eyrie?->reference($class, $id);
        };

        return [
            'min' => 10, 'none' => null, 'name' => 'Ada', 'status' => Status::Published, 'text' => 'published', 'ids' => [1, 3, 5], 'texts' => ['draft', 'archived'],
            'search' => 'in', 'first' => 'Clo', 'start' => 'jo', 'date' => new \DateTimeImmutable('2026-02-01'), 'writer' => $entity('Writer', 1), 'tag' => $entity('Tag', 1), 'a' => 3,
        ];
    }

    private static function dql(string $dql): string
    {
        return (string) preg_replace('/\b(Writer|Article|Comment|Tag)\b(?= \w)/', addcslashes(self::E, '\\').'$1', str_replace('NEW Line', 'NEW '.self::F.'Line', $dql));
    }

    /** @return iterable<string, array<mixed>> */
    public static function converted(): iterable
    {
        /** @var array<string, array{string, array<array-key, array{0: string, 1?: ParameterType, 2?: bool}>, string}> $cases */
        $cases = require __DIR__.'/Fixtures/converted.php';
        foreach ($cases as $name => $case) {
            $case[0] = self::dql($case[0]);
            yield $name => $case;
        }
    }

    /** @return iterable<string, array<mixed>> */
    public static function refused(): iterable
    {
        $scalar = ParameterType::Scalar;
        foreach ([
            'no value' => ['SELECT a FROM Article a WHERE a.id = :id', 'the value of the parameter "id" is not found'],
            'unknown field' => ['SELECT a FROM Article a WHERE a.nothing = 1', 'Doctrine refuses the query'],
            'unknown function' => ['SELECT a FROM Article a WHERE YEAR(a.publishedAt) = 2026', 'Doctrine refuses the query'],
            'several keys' => ['SELECT a.status, a.featured, COUNT(a.id) AS n FROM Article a GROUP BY a.status, a.featured', 'groupBy() takes one key'],
            'entity and value' => ['SELECT a, SIZE(a.comments) AS n FROM Article a', 'selected together'],
            'pattern' => ['SELECT a FROM Article a WHERE a.title LIKE :p', 'the pattern of a LIKE', ['p' => ['$pattern', $scalar]]],
            'wildcard' => ["SELECT a FROM Article a WHERE a.title LIKE 'a_b%'", 'the pattern of a LIKE'],
            'rows of a collection' => ['SELECT a.title, t.name FROM Article a JOIN a.tags t', 'each row of a joined collection'],
            'sorted by a collection' => ['SELECT a FROM Article a JOIN a.comments c ORDER BY c.rating', 'sorted by a joined collection'],
            'left join kept' => ['SELECT a FROM Article a LEFT JOIN a.comments c WHERE c.rating IS NULL', 'also keeps the rows without it'],
            'left join with a condition' => ['SELECT a, r FROM Article a LEFT JOIN a.reviewer r WITH r.active = true', 'the left join of "r" has a condition'],
            'days between dates' => ['SELECT a FROM Article a WHERE DATE_DIFF(CURRENT_DATE(), a.publishedAt) > 3', 'DATE_DIFF() has no equivalent'],
            'partial' => ['SELECT PARTIAL a.{id, title} FROM Article a', 'a partial entity'],
            'all' => ['SELECT a FROM Article a WHERE a.views >= ALL (SELECT b.views FROM Article b)', 'ALL before a subquery'],
            'an entity as an array' => ['SELECT a FROM Article a', 'getArrayResult() reads an entity as an array', [], 'getArrayResult'],
            'values of a many-to-many' => ['SELECT DISTINCT t.name FROM Article a JOIN a.tags t', '"t" is a joined collection'],
            'having without group' => ['SELECT COUNT(a.id) FROM Article a HAVING COUNT(a.id) > 1', 'HAVING without GROUP BY', [], 'getSingleScalarResult'],
            'count of a filtered collection' => ["SELECT a.id, COUNT(c.id) AS n FROM Article a LEFT JOIN a.comments c WHERE a.views > 50 OR c.body = 'Old' GROUP BY a.id", 'an aggregate of a joined collection'],
            'count of a restricted collection' => ['SELECT a.id, COUNT(c.id) AS n FROM Article a JOIN a.comments c WHERE c.rating > 3 GROUP BY a.id', 'an aggregate of a joined collection'],
            'count of a many-to-many' => ["SELECT COUNT(a.id) FROM Article a JOIN a.tags t WHERE t.name = 'php'", 'counts the rows of a joined collection', [], 'getSingleScalarResult'],
            'several aggregates' => ['SELECT COUNT(a.id), MAX(a.views) FROM Article a', 'one query for each'],
            'count of a nullable value in a group' => ['SELECT a.status, COUNT(a.subtitle) AS n FROM Article a GROUP BY a.status', 'can be null, in a group'],
        ] as $name => $case) {
            $case[0] = self::dql($case[0]);
            yield $name => $case;
        }
    }
}
