<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Bridge\Doctrine\Port;

use Doctrine\ORM\Query\Expr\Join;
use Doctrine\ORM\QueryBuilder;
use PhpParser\Node\Expr;

/**
 * What a query builder of the project holds at a point of the code: the calls of the code are done on a builder of
 * Doctrine, and the values stay expressions.
 *
 * @internal
 */
final class Builder
{
    /** @var array<array-key, Expr> the values of the parameters, by name or position */
    public array $parameters = [];
    public ?Expr $offset = null;
    public ?Expr $limit = null;
    /** The text given to createQuery(). */
    public ?string $dql = null;
    /** The method of Eyrie that locks the rows. */
    public ?string $lock = null;
    /** @var array<string, true> */
    public array $notes = [];
    /** What already holds the state of `$start`: the variable of another builder, or the call of a method that returns a query. */
    public Track|Expr|null $source = null;
    public ?self $start = null;

    /** Whether null finds the entities without a value, as in findBy(). */
    public bool $isCriteria = false;

    /** Whether `$source` already loads the relations of the SELECT. */
    public bool $isSelected = false;

    /** @param Expr $database how the code reads its `Eyrie\Database` */
    public function __construct(public QueryBuilder $query, public Track $track, public readonly Expr $database)
    {
    }

    public function __clone()
    {
        $this->query = clone $this->query;
    }

    public static function join(QueryBuilder $query, Join $join, bool $isOptional = false): void
    {
        $method = $isOptional || Join::LEFT_JOIN === $join->getJoinType() ? 'leftJoin' : 'innerJoin';
        $query->{$method}($join->getJoin(), (string) $join->getAlias(), $join->getConditionType(), $join->getCondition(), $join->getIndexBy());
    }

    /** @return list<string> the conditions joined by AND */
    public function conditions(): array
    {
        $where = $this->query->getDQLPart('where');

        return match (true) {
            null === $where => [],
            $where instanceof \Doctrine\ORM\Query\Expr\Andx => array_map(self::text(...), $where->getParts()),
            default => [self::text($where)],
        };
    }

    /** @return list<string> */
    public function orders(): array
    {
        $orders = [];
        foreach ($this->part('orderBy') as $order) {
            array_push($orders, ...$order instanceof \Doctrine\ORM\Query\Expr\OrderBy ? array_map(self::text(...), $order->getParts()) : [self::text($order)]);
        }

        return $orders;
    }

    /** @return array<string, Join> by alias */
    public function joins(): array
    {
        $joins = [];
        foreach ($this->part('join') as $ofRoot) {
            foreach (\is_array($ofRoot) ? $ofRoot : [] as $join) {
                if ($join instanceof Join) {
                    $joins[(string) $join->getAlias()] = $join;
                }
            }
        }

        return $joins;
    }

    public function has(string $part): bool
    {
        return [] !== $this->part($part);
    }

    /** @return list<string> */
    public function texts(string $part): array
    {
        return array_values(array_map(self::text(...), $this->part($part)));
    }

    /** @return array<mixed> */
    private function part(string $name): array
    {
        $part = $this->query->getDQLPart($name);

        return null === $part ? [] : (\is_array($part) ? $part : [$part]);
    }

    private static function text(mixed $part): string
    {
        return $part instanceof \Stringable || \is_scalar($part) ? (string) $part : '';
    }
}
