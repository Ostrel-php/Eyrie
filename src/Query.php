<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie;

use Eyrie\Closure\LambdaCompiler;
use Eyrie\Exception\InvalidArgumentException;
use Eyrie\Exception\InvalidCursorException;
use Eyrie\Exception\LogicException;
use Eyrie\Exception\MappingException;
use Eyrie\Expression as E;
use Eyrie\Mapping\Converter;
use Eyrie\Mapping\Metadata;
use Eyrie\Sql\Mysql;
use Eyrie\Sql\Renderer;
use Eyrie\Sql\SqlLanguage;
use Eyrie\Sql\SqlTranslator;

/**
 * Immutable LINQ-style query: every operator returns a new instance. A `foreach` on it reads the results by batches, for
 * the ones that do not fit in memory.
 *
 * In the signatures, `E` is the class of the entity, received by every closure, and `R` the type of the results: the
 * entity, or what select() returns.
 *
 * @template E of object the entity, received by every closure
 * @template R = E the type of the results, changed by select()
 *
 * @phpstan-import-type Plan from SqlTranslator
 * @phpstan-import-type Parts from SqlTranslator
 * @phpstan-import-type OneToManyRelation from Metadata
 * @phpstan-import-type ManyToManyRelation from Metadata
 *
 * @phpstan-type CollectionFilter array{parts: Parts, joins: list<string>, joined: array<string, class-string>, required: list<string>, values: list<mixed>}
 * @phpstan-type Collection array{kind: 'many', parent: string, property: string, owner: class-string, relation: OneToManyRelation|ManyToManyRelation, includes: list<non-empty-list<\Closure|string>>, filters: list<CollectionFilter>}
 * @phpstan-type Load array{kind: 'one', parent: string, property: string, class: class-string, nullable: bool, hides: bool, offset: int, count: int, id: int}|Collection
 *
 * @implements \IteratorAggregate<int, R>
 */
final class Query implements \IteratorAggregate
{
    /** Number of rows that a `foreach` reads at once. */
    private const int BATCH = 1000;
    /** SQLSTATE codes of a value that a column refuses: out of range, malformed, invalid characters, invalid date. */
    private const array INVALID_VALUES = ['22003', '22P02', '22021', '22P05', '22007', '22008'];

    /** @var list<\Closure|array{E\Node, list<mixed>}> closures, or expressions built by wherePath() with their values */
    private array $wheres = [];
    /** @var list<array{\Closure|E\Node, \SortDirection}> */
    private array $orders = [];
    private ?\Closure $projection = null;
    /** @var list<non-empty-list<\Closure|string>> navigation, then the navigations from the entities it reaches */
    private array $includes = [];
    /** @var list<\Closure> every closure given to include(), here and in the query that loads this one as a collection */
    private array $navigations = [];
    private ?int $limit = null;
    private int $offset = 0;
    private bool $distinct = false;
    /** `FOR UPDATE` clause, empty when the database has none */
    private string $lock = '';
    /** forUpdate or forShare, for the messages. */
    private ?string $locked = null;
    /** @var array{string, list<mixed>}|null condition of window() on the order, with its parameters */
    private ?array $after = null;
    /** Rows of a #[SoftDelete]: false for the ones not deleted, true for the deleted ones, null for both. */
    private ?bool $deleted = false;
    /** @var array<string, class-string> the entity of each join, by its SQL: the tenant is added to it */
    private array $joinClasses = [];
    /** @var array<string, true> the joins of a relation that cannot be null, by their SQL: a filter of their entity hides the row */
    private array $requiredJoins = [];

    /**
     * Created by Database::from().
     *
     * @param class-string<E> $class
     * @param string|null     $function  read instead of the table: see Database::from()
     * @param list<mixed>     $arguments of the function, or parameters of the SQL
     * @param string|null     $sql       read instead of the table: see Database::fromSql()
     *
     * @internal
     */
    public function __construct(
        private readonly Database $db,
        private readonly string $class,
        private readonly ?string $function = null,
        private readonly array $arguments = [],
        private readonly ?string $sql = null,
    ) {
    }

    /**
     * The class of the entity that the query reads.
     *
     * @return class-string<E>
     */
    public function entity(): string
    {
        return $this->class;
    }

    /**
     * Keeps the rows for which the closure is true: `where(fn(User $u) => $u->age >= 18 && $u->country?->code === 'FR')`.
     * The closure is translated to SQL, with the meaning that it has in PHP: see the translation rules. Several calls are
     * combined with AND. The variables of the closure, such as `$min` in `fn(User $u) => $u->age >= $min`, are sent as
     * parameters.
     *
     * @param \Closure(E): mixed $predicate receives the entity, returns a condition
     *
     * @return self<E, R>
     */
    public function where(\Closure $predicate): self
    {
        $q = clone $this;
        $q->wheres[] = $predicate;

        return $q;
    }

    /**
     * Sorts the results by a value: `orderBy(fn(User $u) => $u->lastName)`. Several calls sort by the first key, then by the
     * next ones. Null values come last in ascending order and first in descending order, on every database, as on PostgreSQL.
     *
     * @param \Closure(E): mixed $key       receives the entity, returns the value to sort by
     * @param \SortDirection     $direction Ascending by default; orderByDescending() is a shortcut for Descending
     *
     * @return self<E, R>
     */
    public function orderBy(\Closure $key, \SortDirection $direction = \SortDirection::Ascending): self
    {
        $q = clone $this;
        $q->orders[] = [$key, $direction];

        return $q;
    }

    /**
     * Sorts by a property known at run time, such as a sort field sent by a client: `orderByPath('user.email')`. The path
     * is checked against the mapping, and may go through relations to one entity.
     *
     * @param string         $path      property names separated by dots
     * @param \SortDirection $direction Ascending by default
     *
     * @return self<E, R>
     *
     * @throws MappingException when the query runs, if the path is not a property of the entity
     */
    public function orderByPath(string $path, \SortDirection $direction = \SortDirection::Ascending): self
    {
        $q = clone $this;
        $q->orders[] = [new E\Member(0, explode('.', $path)), $direction];

        return $q;
    }

    /**
     * Filters on a property known at run time, such as a filter sent by a client: `wherePath('age', '>=', 18)`. The path is
     * checked against the mapping, and the value is sent as a parameter.
     *
     * @param string                                                             $path       property names separated by dots
     * @param '='|'<>'|'<'|'<='|'>'|'>='|'in'|'startsWith'|'endsWith'|'contains' $operator   the comparison
     * @param mixed                                                              $value      the value compared, a list for `in`
     * @param bool                                                               $ignoreCase for startsWith, endsWith and contains:
     *                                                                                       compares in lower case
     *
     * @return self<E, R>
     *
     * @throws InvalidArgumentException when the operator is unknown
     * @throws MappingException         when the query runs, if the path is not a property of the entity
     */
    public function wherePath(string $path, string $operator, mixed $value, bool $ignoreCase = false): self
    {
        $member = new E\Member(0, explode('.', $path));
        $text = \in_array($operator, ['startsWith', 'endsWith', 'contains'], true);
        if ($text && $ignoreCase) {
            $member = new E\Call('lower', [$member]);
            $value = \is_string($value) ? mb_strtolower($value) : $value;
        }
        $node = match ($operator) {
            '=' => new E\Binary(E\Op::Eq, $member, new E\Captured(0)),
            '<>' => new E\Binary(E\Op::Neq, $member, new E\Captured(0)),
            '<' => new E\Binary(E\Op::Lt, $member, new E\Captured(0)),
            '<=' => new E\Binary(E\Op::Lte, $member, new E\Captured(0)),
            '>' => new E\Binary(E\Op::Gt, $member, new E\Captured(0)),
            '>=' => new E\Binary(E\Op::Gte, $member, new E\Captured(0)),
            // @phpstan-ignore match.alwaysTrue (the operator often comes from a client, whatever its declared type)
            'in', 'startsWith', 'endsWith', 'contains' => new E\Call($operator, [$member, new E\Captured(0)]),
            default => throw new InvalidArgumentException("wherePath() takes =, <>, <, <=, >, >=, in, startsWith, endsWith or contains: '$operator' given"),
        };
        $q = clone $this;
        $q->wheres[] = [$node, [$value]];

        return $q;
    }

    /**
     * Sorts the results by a value, largest first: the same as `orderBy($key, \SortDirection::Descending)`.
     *
     * @param \Closure(E): mixed $key receives the entity, returns the value to sort by
     *
     * @return self<E, R>
     */
    public function orderByDescending(\Closure $key): self
    {
        return $this->orderBy($key, \SortDirection::Descending);
    }

    /**
     * Returns something else than the entities: a value, an array or an object built from the columns, such as
     * `select(fn(User $u) => ['name' => $u->firstName, 'country' => $u->country?->name])` or
     * `select(fn(User $u) => new UserSummary($u->id, $u->email))`. Only the columns used are read, and include() is ignored.
     *
     * @template S
     *
     * @param \Closure(E): S $projection receives the entity, returns the result
     *
     * @return self<E, S>
     */
    public function select(\Closure $projection): self
    {
        $q = clone $this;
        $q->projection = $projection;

        return $q;
    }

    /**
     * Keeps the first results only, `LIMIT` in SQL. Use it after orderBy(): without an order, the database returns the rows
     * in any order.
     *
     * @param int $count the number of results
     *
     * @return self<E, R>
     */
    public function take(int $count): self
    {
        $q = clone $this;
        $q->limit = $count;

        return $q;
    }

    /**
     * Leaves out the first results, `OFFSET` in SQL. The database still reads the rows that it skips: page() is faster on
     * large tables.
     *
     * @param int $count the number of results to leave out
     *
     * @return self<E, R>
     */
    public function skip(int $count): self
    {
        $q = clone $this;
        $q->offset = $count;

        return $q;
    }

    /**
     * Reads the rows of an entity with a #[SoftDelete] that were deleted too.
     *
     * @return self<E, R>
     */
    public function withDeleted(): self
    {
        return $this->deleted(null);
    }

    /**
     * Reads only the rows of an entity with a #[SoftDelete] that were deleted.
     *
     * @return self<E, R>
     */
    public function onlyDeleted(): self
    {
        return $this->deleted(true);
    }

    /** @return self<E, R> */
    private function deleted(?bool $deleted): self
    {
        if (null === Metadata::for($this->class)->softDelete) {
            throw new LogicException("{$this->class} has no #[SoftDelete]: its rows cannot be deleted softly");
        }
        $q = clone $this;
        $q->deleted = $deleted;

        return $q;
    }

    /**
     * Keeps a single one of the equal results: `select(fn(User $u) => $u->country->code)->distinct()`.
     *
     * @return self<E, R>
     */
    public function distinct(): self
    {
        $q = clone $this;
        $q->distinct = true;

        return $q;
    }

    /**
     * Locks the rows until the end of the transaction: another one waits before it changes or locks them. The rows of the
     * included relations are not locked.
     *
     * @param bool $skipLocked leaves out the rows that another transaction locked, instead of waiting: for a queue of jobs
     * @param bool $noWait     throws LockNotAvailableException instead of waiting. PostgreSQL then aborts the transaction:
     *                         run the query in a nested transaction() to go on after the exception
     *
     * @return self<E, R>
     */
    public function forUpdate(bool $skipLocked = false, bool $noWait = false): self
    {
        return $this->lock(false, $skipLocked, $noWait);
    }

    /**
     * Locks the rows until the end of the transaction, sharing the lock with the other readers: another transaction can
     * read and share-lock them, but waits before it changes them or locks them with forUpdate(). On MariaDB, the rows of
     * the joined tables are locked too. The rows of the included collections are not locked.
     *
     * @param bool $skipLocked leaves out the rows that another transaction locked for update, instead of waiting
     * @param bool $noWait     throws LockNotAvailableException instead of waiting: see forUpdate()
     *
     * @return self<E, R>
     */
    public function forShare(bool $skipLocked = false, bool $noWait = false): self
    {
        return $this->lock(true, $skipLocked, $noWait);
    }

    /** @return self<E, R> */
    private function lock(bool $share, bool $skipLocked, bool $noWait): self
    {
        $method = $share ? 'forShare' : 'forUpdate';
        if ($skipLocked && $noWait) {
            throw new LogicException("$method() takes skipLocked or noWait, not both");
        }
        if (null !== $this->sql) {
            throw new LogicException("$method() cannot lock the rows of fromSql(): lock them in the SQL, or query the entity by their primary keys");
        }
        $q = clone $this;
        $q->lock = $this->db->dialect->lock($share, $skipLocked, $noWait);
        $q->locked = $method;

        return $q;
    }

    /**
     * Loads relations with the entities: `include(fn(Order $o) => $o->user->country)` joins the relations to one entity,
     * `include(fn(User $u) => $u->orders)` loads a collection with a second query, and
     * `include(fn(User $u) => [$u->orders, $u->country])` loads several paths.
     * The next closures start from the entities reached by the previous one, to go through a collection:
     * `include(fn(Country $c) => $c->users, fn(User $u) => $u->orders)`.
     * `include(fn(User $u) => array_filter($u->orders, fn(Order $o) => $o->amount > 100))` loads a part of a collection.
     * A relation that is not included stays uninitialized: reading it throws an Error of PHP. Ignored with select().
     * A nullable relation whose entity is hidden by a filter or the tenant is null: see Database::update() to write a copy.
     *
     * @param \Closure(E): mixed $navigation receives the entity, returns a relation, a path of relations, or an array of them
     * @param \Closure           ...$then    the next steps, from the entities of the collection reached before
     *
     * @return self<E, R>
     *
     * @throws LogicException when a path goes on after a collection, or several paths are followed by $then
     */
    public function include(\Closure $navigation, \Closure ...$then): self
    {
        $q = clone $this;
        $q->includes[] = [$navigation, ...array_values($then)];
        array_push($q->navigations, $navigation, ...array_values($then));

        return $q;
    }

    /**
     * include() of a relation, or of a path such as `comments.author`, whose name is known at run time.
     *
     * @internal
     *
     * @return self<E, R>
     */
    public function includePath(string $path): self
    {
        $q = clone $this;
        $q->includes[] = explode('.', $path);

        return $q;
    }

    /**
     * Groups the rows by a key, and turns each group into a result with the native PHP functions:
     * `count($rows)`, `array_sum(array_column($rows, 'amount'))`, `min()` and `max()` of `array_map(fn(...) => ..., $rows)`.
     * `groupBy(fn(Order $o) => $o->user->id, fn(int $user, array $orders) => ['user' => $user, 'total' => array_sum(array_column($orders, 'amount'))])`.
     * An array groups by several values: `groupBy(fn(Order $o) => [$o->status, $o->country], fn(array $key, array $orders) => ...)`,
     * where `$key[0]` is the status.
     * What follows applies to the groups: see Groups.
     *
     * @template K
     * @template S
     *
     * @param \Closure(E): K                    $key    receives the entity, returns the key of its group: a value, or an array of values
     * @param \Closure(K, non-empty-list<E>): S $result receives the key and the rows of a group, which always has rows
     *
     * @return Groups<S>
     *
     * @throws LogicException when orderBy(), take() or skip() come before it, or with distinct(), forUpdate() and forShare()
     */
    public function groupBy(\Closure $key, \Closure $result): Groups
    {
        if ([] !== $this->orders || null !== $this->limit || 0 !== $this->offset) {
            throw new LogicException('orderBy(), take() and skip() go after groupBy(): they apply to the groups');
        }
        if ($this->distinct || null !== $this->locked) {
            throw new LogicException('distinct(), forUpdate() and forShare() cannot be used with groupBy()');
        }
        /** @var Groups<S> $groups */
        $groups = new Groups($this->db, $this->class, fn () => $this->grouped($key, $result));

        return $groups;
    }

    /** Number of matching rows, after distinct(), take() and skip(). */
    public function count(): int
    {
        if ($this->distinct) {
            [$sql, $params] = $this->compile();

            return (int) ($this->db->fetchAll('SELECT COUNT(*) FROM ('.$sql.') s', $params)[0][0] ?? 0);
        }

        return (int) $this->aggregate('COUNT(*)', null)[0];
    }

    /**
     * Whether a row matches: `any()`, or `any(fn(Order $o) => $o->amount > 500)` as a shortcut of where(). Runs
     * `SELECT EXISTS (...)`.
     *
     * @param (\Closure(E): mixed)|null $predicate an extra condition
     */
    public function any(?\Closure $predicate = null): bool
    {
        $query = null === $predicate ? $this : $this->where($predicate);
        $meta = Metadata::for($this->class);
        $c = $query->clauses();
        $value = $this->db->fetchAll('SELECT EXISTS (SELECT 1 FROM '.$this->source($meta).$query->tail($c).')', $c['params'])[0][0] ?? false;

        return true === Converter::fromDb($value, 'bool');
    }

    /**
     * Sum of a value over the matching rows: 0 when there is none, as array_sum([]).
     * `$db->from(Order::class)->where(fn(Order $o) => $o->paid)->sum(fn(Order $o) => $o->amount)`.
     *
     * @param \Closure(E): (int|float|null) $selector receives the entity, returns the value to add up
     *
     * @throws LogicException when the closure returns something else than a single value
     */
    public function sum(\Closure $selector): int|float
    {
        return Converter::number($this->aggregate('SUM(v)', $selector)[0]) ?? 0;
    }

    /**
     * Average of a value over the matching rows, null when there is none.
     *
     * @param \Closure(E): (int|float|null) $selector receives the entity, returns the value
     *
     * @throws LogicException when the closure returns something else than a single value
     */
    public function average(\Closure $selector): ?float
    {
        $average = Converter::number($this->aggregate($this->db->dialect->average('v'), $selector)[0]);

        return null === $average ? null : (float) $average;
    }

    /**
     * Smallest value over the matching rows, null when there is none. Works on numbers, texts and dates.
     *
     * @template V
     *
     * @param \Closure(E): V $selector receives the entity, returns the value
     *
     * @return V|null
     *
     * @throws LogicException when the closure returns something else than a single value
     */
    public function min(\Closure $selector): mixed
    {
        return $this->extreme('MIN(v)', $selector);
    }

    /**
     * Largest value over the matching rows, null when there is none. Works on numbers, texts and dates.
     *
     * @template V
     *
     * @param \Closure(E): V $selector receives the entity, returns the value
     *
     * @return V|null
     *
     * @throws LogicException when the closure returns something else than a single value
     */
    public function max(\Closure $selector): mixed
    {
        return $this->extreme('MAX(v)', $selector);
    }

    /**
     * The SQL of the query and its parameters, without running it: to read in a test or a log. The tenant, the filters and
     * the conditions of #[SoftDelete] are included.
     *
     * @return array{0: string, 1: list<mixed>} the statement, and the values of its `?`
     */
    public function toSql(): array
    {
        [$sql, $params] = $this->compile();

        return [$sql, $params];
    }

    /**
     * Reads the results by batches, with a cursor of the database: `foreach ($query as $user)`. Outside of a transaction,
     * the server first computes the whole result.
     *
     * @return \Generator<int, R>
     */
    public function getIterator(): \Generator
    {
        $this->checkLock();
        [$sql, $params, $plan, $slots, $loads] = $this->compile();
        $i = 0;
        foreach ($this->db->batches($sql, $params, self::BATCH) as $rows) {
            /** @var list<R> $results */
            $results = null === $plan ? $this->hydrate($rows, $loads) : Hydrator::project($rows, $plan, $slots, $this->db->dialect);
            foreach ($results as $result) {
                yield $i++ => $result;
            }
        }
    }

    /**
     * Runs the query and returns all its results: the entities, with the relations of include(), or what select() returns.
     *
     * @return list<R>
     */
    public function toList(): array
    {
        $this->checkLock();
        [$sql, $params, $plan, $slots, $loads] = $this->compile();
        $rows = $this->db->iterate($sql, $params);

        /** @var list<R> $results the entities without select(), the projections with it */
        $results = null === $plan ? $this->hydrate($rows, $loads) : Hydrator::project($rows, $plan, $slots, $this->db->dialect);

        return $results;
    }

    /**
     * Runs the query with `LIMIT 1` and returns the first result, or null when there is none. Use orderBy() to choose which
     * one.
     *
     * @return R|null
     */
    public function first(): mixed
    {
        return $this->take(1)->toList()[0] ?? null;
    }

    /**
     * Deletes the matching rows in one statement, without loading them: `$db->from(Session::class)->where(fn(Session $s) => $s->expiresAt < $now)->delete()`.
     * On an entity with a #[SoftDelete], the rows already deleted are left out: use withDeleted() to purge them.
     *
     * @return int number of deleted rows
     */
    public function delete(): int
    {
        [$table, $where, $params] = $this->target();

        // MariaDB only accepts an alias in the other form before 11.6
        return $this->db->execute('DELETE '.($this->db->dialect instanceof Mysql ? 't0 ' : '').'FROM '.$table.$where, $params);
    }

    /**
     * Updates the matching rows in one statement, without loading them: `update(fn(User $u) => ['age' => $u->age + 1])`.
     *
     * @param \Closure(E): array<string, mixed> $values new values by property, computed from the columns of the entity
     *
     * @return int number of updated rows
     */
    public function update(\Closure $values): int
    {
        $sql = '';
        $params = [];
        [$artifact, $slots] = $this->db->compile($values, 'update', $this->class);
        $this->reach($artifact);
        $this->db->renderer->render($artifact['parts'], $slots, $sql, $params);
        [$table, $where, $whereParams] = $this->target();

        return $this->db->execute('UPDATE '.$table.$sql.$where, [...$params, ...$whereParams]);
    }

    /**
     * Marks the matching rows of an entity with a #[SoftDelete] as deleted now, in one statement.
     *
     * @return int number of deleted rows
     */
    public function softDelete(): int
    {
        $meta = Metadata::for($this->class);
        $property = $meta->softDelete ?? throw new LogicException("{$this->class} has no #[SoftDelete]: delete() deletes its rows");
        [$table, $where, $params] = $this->target();
        $now = $this->db->dialect->value(new \DateTimeImmutable(), $meta->fields[$property]['sqlType']);

        return $this->db->execute(\sprintf('UPDATE %s SET "%s" = ?%s', $table, $meta->fields[$property]['column'], $where), [$now, ...$params]);
    }

    /**
     * Keeps the entity of each join, whose tenant and filters are added to its ON clause.
     *
     * @param array{joined?: array<string, class-string>, required?: list<string>, ...} $artifact
     */
    private function reach(array $artifact): void
    {
        $this->joinClasses += $artifact['joined'] ?? [];
        $this->requiredJoins += array_fill_keys($artifact['required'] ?? [], true);
    }

    private function checkLock(): void
    {
        if (null !== $this->locked && !$this->db->pdo->inTransaction()) {
            throw new LogicException("{$this->locked}() needs a transaction: the rows would be unlocked at once");
        }
    }

    /**
     * @internal
     *
     * @return LambdaCompiler<covariant array<string, mixed>>
     */
    public function compiler(): LambdaCompiler
    {
        return $this->db->compiler;
    }

    /**
     * The query of `in_array($x, $query->toList())`, which the closure around it reads as a subquery.
     *
     * @internal
     */
    public static function lazy(mixed $query): mixed
    {
        return $query instanceof self ? $query : (\is_object($query) && method_exists($query, 'toList') ? $query->toList() : throw new LogicException('toList() is called on '.get_debug_type($query)));
    }

    /**
     * The query as a subquery with the values to compare: a single column, or the primary key of an entity. Null when its
     * results are something else.
     *
     * @internal
     *
     * @param class-string|null $entity the entity compared with the results, by primary key
     *
     * @return array{string, list<mixed>}|null
     */
    public function toSubquery(?string $entity): ?array
    {
        if (null === $this->projection) {
            if ($entity !== $this->class) {
                return null;
            }
            $meta = Metadata::for($entity);
            $c = $this->clauses();

            return ['SELECT '.implode(', ', SqlTranslator::names('t0', $meta->keyColumns())).' FROM '.$this->source($meta).$this->tail($c), $c['params']];
        }
        [$sql, $params, $plan] = $this->compile();

        return 'scalar' === ($plan['shape'] ?? null) && 'c' === $plan['args'][0][0] ? [$sql, $params] : null;
    }

    /**
     * One page of the results, by cursor: it starts after the last row of the previous page, which the database finds in
     * an index, however far it is. The primary key ends the order, so that pages do not overlap on equal values.
     * The cursor holds the sorted values of a row, readable by the client.
     *
     * @param int         $size   number of rows, at least one
     * @param string|null $cursor next or previous of another page of this query, null for the first page
     *
     * @return Page<R>
     *
     * @throws InvalidCursorException when the cursor is invalid, or was built for another order
     * @throws \PDOException          when the database refuses the statement
     */
    public function page(int $size, ?string $cursor = null): Page
    {
        if ($size < 1) {
            throw new InvalidArgumentException('A page has at least one row');
        }
        $this->checkLock();
        $query = $this->orderedByKey();
        $order = $query->orderSignature();
        [$position, $backward] = null === $cursor ? [null, false] : self::position($cursor, $order);
        try {
            $window = $query->window($position, $backward, $size);
        } catch (\InvalidArgumentException $e) {
            throw new InvalidCursorException($e);
        }
        ['items' => $items, 'more' => $more] = $window;
        // the page that led to this one exists in the other direction
        $next = [] !== $items && ($backward || $more) ? self::cursor($order, $window['last'], false) : null;
        $previous = [] !== $items && ($backward ? $more : null !== $position) ? self::cursor($order, $window['first'], true) : null;

        return new Page($items, $next, $previous);
    }

    /** @return self<E, R> ordered by the primary key after its own order, unless it already is */
    private function orderedByKey(): self
    {
        $sorted = array_map(fn (int $i) => $this->orderSql($i), array_keys($this->orders));
        $query = $this;
        foreach (array_keys(Metadata::for($this->class)->keyColumns()) as $key) {
            $byKey = $this->orderByPath($key);
            if (!\in_array($byKey->orderSql(\count($byKey->orders) - 1), $sorted, true)) {
                $query = $query->orderByPath($key);
            }
        }

        return $query;
    }

    /**
     * @return array{list<int|float|string|bool|null>, bool} sorted values of the row, and whether the page is before it
     *
     * @throws InvalidCursorException
     */
    private static function position(string $cursor, string $order): array
    {
        $decoded = json_decode(base64_decode(strtr($cursor, '-_', '+/'), true) ?: 'null', true, 3);
        $position = \is_array($decoded) ? $decoded['position'] ?? null : null;
        if (!\is_array($decoded) || ($decoded['order'] ?? null) !== $order || !\is_array($position) || !array_is_list($position)
            || array_any($position, static fn (mixed $value) => null !== $value && !\is_scalar($value))) {
            throw new InvalidCursorException();
        }

        /** @var list<int|float|string|bool|null> $position checked above */
        $backward = true === ($decoded['backward'] ?? null);

        return [$position, $backward];
    }

    /** @param list<int|float|string|bool|null> $position */
    private static function cursor(string $order, array $position, bool $backward): string
    {
        return rtrim(strtr(base64_encode(json_encode(['order' => $order, 'position' => $position, 'backward' => $backward], \JSON_THROW_ON_ERROR | \JSON_PRESERVE_ZERO_FRACTION)), '+/', '-_'), '=');
    }

    /**
     * The rows after or before a position in the order.
     *
     * @param list<int|float|string|bool|null>|null $position the sorted values of a row, null to start from the first one
     *
     * @return array{items: list<R>, first: list<int|float|string|bool|null>, last: list<int|float|string|bool|null>, more: bool} more: in the direction of the page
     */
    private function window(?array $position, bool $backward, int $size): array
    {
        if (null !== $this->limit || 0 < $this->offset || $this->distinct) {
            throw new LogicException('A page cannot follow take(), skip() or distinct()');
        }
        $query = clone $this;
        $query->limit = $size + 1;
        $keys = [];
        foreach ($query->orders as $i => [$key, $direction]) {
            $query->orders[$i] = [$key, $backward ? (\SortDirection::Descending === $direction ? \SortDirection::Ascending : \SortDirection::Descending) : $direction];
            [$artifact, $values] = $query->order($i);
            $sql = '';
            $params = [];
            $this->db->renderer->render($artifact['parts'], $values, $sql, $params);
            $keys[] = ['sql' => $sql, 'params' => $params, 'joins' => $artifact['joins'], 'nullable' => $artifact['nullable'] ?? true, 'descending' => \SortDirection::Descending === $query->orders[$i][1]];
        }
        if (null !== $position && [] !== $keys) {
            if (\count($position) !== \count($keys)) {
                throw new InvalidArgumentException('The position has another number of values than the order');
            }
            $query->after = self::after($keys, $position);
        }
        [$sql, $params, $plan, $slots, $loads] = $query->compile($keys);
        $positions = [];
        $rows = (function () use ($sql, $params, $keys, &$positions): \Generator {
            foreach ($this->db->iterate($sql, $params) as $row) {
                $positions[] = array_splice($row, -\count($keys));
                yield $row;
            }
        })();
        $read = fn (): array => null === $plan ? $query->hydrate($rows, $loads) : Hydrator::project($rows, $plan, $slots, $this->db->dialect);
        try {
            /** @var list<R> $items */
            $items = null !== $position && $this->db->pdo->inTransaction() ? $this->db->transaction($read) : $read();
        } catch (\PDOException $e) {
            throw null !== $position && \in_array($e->getCode(), self::INVALID_VALUES, true) ? new InvalidArgumentException('The position has a value that a sorted column refuses', previous: $e) : $e;
        }
        $more = \count($items) > $size;
        $items = \array_slice($items, 0, $size);
        $positions = \array_slice($positions, 0, $size);
        if ($backward) {
            [$items, $positions] = [array_reverse($items), array_reverse($positions)];
        }

        return ['items' => $items, 'first' => $positions[0] ?? [], 'last' => $positions[\count($positions) - 1] ?? [], 'more' => $more];
    }

    /**
     * The rows after a position. PostgreSQL sorts null after everything, and before it in descending order.
     *
     * @param non-empty-list<array{sql: string, params: list<mixed>, joins: list<string>, nullable: bool, descending: bool}> $keys
     * @param list<int|float|string|bool|null>                                                                               $position
     *
     * @return array{string, list<mixed>}
     */
    private static function after(array $keys, array $position): array
    {
        if (1 === \count(array_unique(array_column($keys, 'descending'))) && !\in_array(true, array_column($keys, 'nullable'), true)) {
            // one comparison of rows: PostgreSQL finds the position in an index
            $sql = \sprintf('(%s) %s (%s)', implode(', ', array_column($keys, 'sql')), $keys[0]['descending'] ? '<' : '>', implode(', ', array_fill(0, \count($keys), '?')));

            return [$sql, [...array_merge(...array_column($keys, 'params')), ...$position]];
        }
        $sql = '';
        $params = [];
        foreach (array_reverse($keys, true) as $i => ['sql' => $key, 'params' => $values, 'nullable' => $nullable, 'descending' => $descending]) {
            $value = $position[$i];
            [$next, $nextParams] = match (true) {
                null !== $value => ["$key ".($descending ? '<' : '>').' ?'.($nullable && !$descending ? " OR $key IS NULL" : ''), [...$values, $value, ...($nullable && !$descending ? $values : [])]],
                $descending => ["$key IS NOT NULL", $values],
                default => ['FALSE', []],
            };
            if ('' !== $sql) {
                // equal, then after the position in the next keys
                $next .= null === $value ? " OR $key IS NULL AND $sql" : " OR $key = ? AND $sql";
                $nextParams = [...$nextParams, ...$values, ...(null === $value ? [] : [$value]), ...$params];
            }
            [$sql, $params] = ["($next)", $nextParams];
        }

        return [$sql, $params];
    }

    /** The order of the query, to tell apart the positions of another one. */
    private function orderSignature(): string
    {
        $signature = [];
        $renderer = new Renderer($this->db->dialect, $this->db->tenantValue(...)); // a filter may hold the time of the request
        foreach ($this->orders as $i => [, $direction]) {
            $signature[] = [...$this->orderSql($i, $renderer), $direction->name];
        }

        return substr(hash('xxh128', serialize([$this->class, $signature])), 0, 16);
    }

    /** @return array{string, list<mixed>} SQL of one key of the order, with its parameters */
    private function orderSql(int $i, ?Renderer $renderer = null): array
    {
        [$artifact, $values] = $this->order($i);
        $sql = '';
        $params = [];
        ($renderer ?? $this->db->renderer)->render($artifact['parts'], $values, $sql, $params);

        return [$sql, $params];
    }

    /**
     * The table and filter of a set-based statement. Joins, order and paging go to a subquery on the primary key.
     *
     * @return array{0: string, 1: string, 2: list<mixed>} table, WHERE clause, parameters
     */
    private function target(): array
    {
        $meta = Metadata::for($this->class);
        $table = '"'.$meta->table.'" AS t0';
        $c = $this->clauses();
        if (null === $this->function && null === $this->sql && [] === $c['joins'] && '' === $c['order'] && null === $this->limit && 0 === $this->offset && !$this->db->dialect->refusesItself($c['where'], $meta->table)) {
            return [$table, $c['where'], $c['params']];
        }
        $key = implode(', ', SqlTranslator::names('t0', $meta->keyColumns()));

        return [$table, ' WHERE '.$this->db->dialect->among($key, 'SELECT '.$key.' FROM '.$this->source($meta).$this->tail($c)), $c['params']];
    }

    /**
     * @param list<array{sql: string, params: list<mixed>, joins: list<string>, nullable: bool, descending: bool}> $keys selected after the results
     *
     * @return array{0: string, 1: list<mixed>, 2: ?Plan, 3: list<mixed>, 4: array<string, Load>}
     */
    private function compile(array $keys = []): array
    {
        $meta = Metadata::for($this->class);
        $select = '';
        $selectParams = $slots = $loads = [];
        $plan = null;
        $joins = [];

        if (null !== $this->projection) {
            [$artifact, $slots] = $this->db->compile($this->projection, 'select', $this->class);
            $this->reach($artifact);
            $this->db->renderer->render($artifact['parts'], $slots, $select, $selectParams);
            $plan = $artifact['plan'] ?? null;
            $joins = array_fill_keys($artifact['joins'], true);
        } else {
            $select = self::columns('t0', $meta);
            $loads = $this->loads($meta, $select, $joins);
        }
        foreach ($keys as ['sql' => $key, 'params' => $params]) {
            $select .= ('' === $select ? '' : ', ').$key;
            array_push($selectParams, ...$params);
        }
        $c = $this->clauses($joins);

        return ['SELECT '.($this->distinct ? 'DISTINCT ' : '').$select.' FROM '.$this->source($meta).$this->tail($c).$this->lock, [...$selectParams, ...$c['params']], $plan, $slots, $loads];
    }

    /**
     * `SELECT key, aggregates ... GROUP BY 1`, without order. The key comes first, and has several columns when it is an array.
     *
     * @return array{string, list<mixed>, Plan, list<mixed>, int} SQL, parameters, plan of the results, captured values, number of columns of the key
     */
    private function grouped(\Closure $key, \Closure $result): array
    {
        $select = '';
        $params = [];
        [$artifact, $values] = $this->db->compile($key, 'select', $this->class);
        $this->reach($artifact);
        $this->db->renderer->render($artifact['parts'], $values, $select, $params);
        $keys = $artifact['plan'] ?? throw new LogicException('A projection has a plan');
        $joins = array_fill_keys($artifact['joins'], true);
        [$artifact, $slots] = $this->db->compile($result, 'group', $this->class);
        $plan = SqlTranslator::grouped($artifact['plan'] ?? throw new LogicException('A projection has a plan'), $keys);
        $this->reach($artifact);
        if ([] !== $artifact['parts']) {
            $select .= ', ';
            $this->db->renderer->render($artifact['parts'], $slots, $select, $params);
        }
        $c = $this->clauses($joins + array_fill_keys($artifact['joins'], true));

        return [
            'SELECT '.$select.' FROM '.$this->source(Metadata::for($this->class)).$this->tail($c).' GROUP BY '.implode(', ', range(1, \count($keys['args']))),
            [...$params, ...$c['params']],
            $plan,
            $slots,
            \count($keys['args']),
        ];
    }

    /** The table, or the SQL or the function that returns its rows: its parameters come first in the ones of clauses(). */
    private function source(Metadata $meta): string
    {
        return match (true) {
            null !== $this->sql => "(\n{$this->sql}\n) t0", // on its own lines: it may end with a comment
            null !== $this->function => Database::identifier($this->function).'('.implode(', ', array_fill(0, \count($this->arguments), '?')).') t0',
            default => "\"{$meta->table}\" t0",
        };
    }

    /**
     * Translates the where() and orderBy() closures, and collects the joins they need.
     *
     * @param array<string, bool> $joins  joins already needed, kept first: true when the filters of their entity are added to them
     * @param bool                $sorted false to leave the order out
     *
     * @return array{joins: array<string, bool>, from: string, where: string, order: string, params: list<mixed>}
     */
    private function clauses(array $joins = [], bool $sorted = true): array
    {
        if ($this->db->isFiltered()) {
            $joins += $this->read(); // a hidden entity leaves out the row that reads it: count() has to agree with toList()
        }
        $where = $order = '';
        $whereParams = $orderParams = [];
        foreach ($this->wheres as $i => $condition) {
            $where .= 0 === $i ? ' WHERE ' : ' AND ';
            [$artifact, $values] = \is_array($condition) ? $this->expression(...$condition) : $this->db->compile($condition, 'where', $this->class, siblings: $this->wheres);
            $this->reach($artifact);
            $this->db->renderer->render($artifact['parts'], $values, $where, $whereParams);
            $joins = array_merge($joins, array_fill_keys($artifact['joins'], true));
        }
        foreach ($sorted || $this->db->isFiltered() ? $this->orders : [] as $i => [, $direction]) { // a filter may leave out the rows that a sort reads
            $order .= 0 === $i ? ' ORDER BY ' : ', ';
            [$artifact, $values] = $this->order($i);
            $value = '';
            $own = [];
            $this->db->renderer->render($artifact['parts'], $values, $value, $own);
            $order .= $this->db->dialect->sort($value, $own, \SortDirection::Descending === $direction, $artifact['nullable'] ?? true, $orderParams);
            $joins = array_merge($joins, array_fill_keys($artifact['joins'], true));
        }

        if (!$sorted) {
            [$order, $orderParams] = ['', []];
        }

        // after every join of the query: see condition()
        foreach ($this->db->conditions($this->class) as $condition) {
            $where .= '' === $where ? ' WHERE ' : ' AND ';
            [$parts, $values] = $this->condition($condition, $joins);
            $this->db->renderer->render($parts, $values, $where, $whereParams);
        }
        $native = SqlTranslator::hidden(Metadata::for($this->class), 't0', $this->deleted);
        if ([] !== $native) {
            $where .= '' === $where ? ' WHERE ' : ' AND ';
            $this->db->renderer->render($native, [], $where, $whereParams);
        }
        if (null !== $this->after) {
            $where .= ('' === $where ? ' WHERE ' : ' AND ').$this->after[0];
            array_push($whereParams, ...$this->after[1]);
        }
        $joinParams = $joinsWhereParams = [];
        $joinsWhere = '';
        $from = $this->joins($joins, $joinParams, $joinsWhere, $joinsWhereParams);
        if ('' !== $joinsWhere) {
            $where .= '' === $where ? ' WHERE '.substr($joinsWhere, \strlen(' AND ')) : $joinsWhere;
        }

        return ['joins' => $joins, 'from' => $from, 'where' => $where, 'order' => $order, 'params' => [...$this->arguments(), ...$joinParams, ...$whereParams, ...$joinsWhereParams, ...$orderParams]];
    }

    /** @return list<mixed> the parameters of a function, or of raw SQL: fetchAll() refuses an array too */
    private function arguments(): array
    {
        return array_map(fn (mixed $value) => null !== $this->sql && \is_array($value) ? $value : $this->db->dialect->value($value), $this->arguments);
    }

    /**
     * The joins of what the query reads: its projection, or the relations to one entity of include().
     *
     * @return array<string, true>
     */
    private function read(): array
    {
        $joins = [];
        if (null !== $this->projection) {
            [$artifact] = $this->db->compile($this->projection, 'select', $this->class);
            $this->reach($artifact);

            return array_fill_keys($artifact['joins'], true);
        }
        $select = '';
        $this->loads(Metadata::for($this->class), $select, $joins);

        return array_fill_keys(array_keys($joins), true);
    }

    /**
     * The condition of a filter on the entity queried, which is not filtered itself: it has a table of its own when it needs
     * a join that the query reads with filters. A hidden entity would read as null there, and satisfy a `!==`.
     *
     * @param array<string, bool> $joins receives the joins of the condition
     *
     * @return array{0: Parts, 1: list<mixed>}
     */
    private function condition(\Closure $condition, array &$joins): array
    {
        [$artifact, $values] = $this->db->compile($condition, 'filter', $this->class);
        $this->reach($artifact);
        foreach ($artifact['joins'] as $join) {
            if (($joins[$join] ?? false) && [] !== $this->db->conditions($this->joinClasses[$join])) {
                return $this->db->ownCondition($condition, $this->class, 't0');
            }
        }
        $joins += array_fill_keys($artifact['joins'], false);

        return [$artifact['parts'], $values];
    }

    /**
     * Translates an expression built at run time: small trees, translated without parsing or cache.
     *
     * @param list<mixed> $values
     *
     * @return array{0: array{parts: Parts, joins: list<string>, entities: list<class-string>, joined: array<string, class-string>, nullable: bool}, 1: list<mixed>}
     */
    private function expression(E\Node $node, array $values): array
    {
        $translator = $this->db->dialect->translator(Metadata::for($this->class));
        $parts = $translator->predicate($node);
        $nullable = $translator->nullable($node);

        return [['parts' => $parts, 'joins' => $translator->joins(), 'entities' => $translator->reached(), 'joined' => $translator->joined(), 'required' => $translator->required(), 'nullable' => $nullable], $values];
    }

    /** @return array{0: array{parts: Parts, joins: list<string>, nullable?: bool}, 1: list<mixed>} */
    private function order(int $i): array
    {
        $key = $this->orders[$i][0];

        $compiled = $key instanceof E\Node ? $this->expression($key, []) : $this->db->compile($key, 'order', $this->class, siblings: array_column($this->orders, 0));
        $this->reach($compiled[0]);

        return $compiled;
    }

    /**
     * The joins, with the conditions of the tenant and of the filters of their entity. The filters of a relation that cannot
     * be null go to the WHERE clause.
     *
     * @param array<string, bool> $joins       true when the filters are added
     * @param list<mixed>         $params      receives the parameters of the joins
     * @param string              $where       receives the conditions of the WHERE clause, each after ' AND '
     * @param list<mixed>         $whereParams receives their parameters
     */
    private function joins(array $joins, array &$params, string &$where, array &$whereParams): string
    {
        $sql = '';
        foreach ($joins as $join => $filtered) {
            $sql .= ' '.$join;
            $class = $this->joinClasses[$join] ?? null;
            if (null === $class) {
                continue;
            }
            $alias = SqlTranslator::joinAlias($join);
            $column = Metadata::for($class)->tenantColumn();
            if (null !== $column) {
                $this->db->renderer->render([' AND ', ['tenant', "$alias.\"$column\"", $class]], [], $sql, $params);
            }
            if ($filtered && isset($this->requiredJoins[$join])) {
                $this->db->renderer->render([SqlTranslator::filter($alias, $class, ' AND ', true)], [], $where, $whereParams);
            } elseif ($filtered) {
                $this->db->renderer->render([SqlTranslator::filter($alias, $class, ' AND ')], [], $sql, $params);
            }
        }

        return $sql;
    }

    /**
     * Joins, filter, order and paging, after the FROM clause.
     *
     * @param array{joins: array<string, bool>, from: string, where: string, order: string, params: list<mixed>} $c
     */
    private function tail(array $c): string
    {
        return $c['from'].$c['where'].$c['order'].$this->db->dialect->page($this->limit, $this->offset);
    }

    /**
     * Resolves the include() paths: joins and selects the relations to one entity, plans the collections.
     *
     * @param array<string, bool> $joins
     *
     * @return array<string, Load> by path
     */
    private function loads(Metadata $root, string &$select, array &$joins): array
    {
        $loads = [];
        $columns = \count($root->selected());
        foreach ($this->includes as $include) {
            $this->load($include, 't0', $root, '', $select, $joins, $loads, $columns);
        }

        return $loads;
    }

    /**
     * @param non-empty-list<\Closure|string> $include
     * @param string                          $alias   where the first closure starts, with its entity and path
     * @param array<string, bool>             $joins
     * @param array<string, Load>             $loads
     * @param int                             $columns number of selected columns
     */
    private function load(array $include, string $alias, Metadata $meta, string $path, string &$select, array &$joins, array &$loads, int &$columns): void
    {
        $then = \array_slice($include, 1);
        [$artifact, $values] = \is_string($include[0]) ? [['paths' => [[$include[0]]]], []] : $this->db->compile($include[0], 'include', $meta->class, siblings: $this->navigations);
        $this->reach($artifact);
        $paths = $artifact['paths'] ?? [];
        if ([] !== $then && 1 !== \count($paths)) {
            throw new LogicException('include() can only continue from a single path: call it once for each path');
        }
        [$start, $root, $prefix] = [$alias, $meta, $path];
        foreach ($paths as $position => $properties) {
            $filter = $artifact['filters'][$position] ?? null;
            [$alias, $meta, $path] = [$start, $root, $prefix];
            foreach ($properties as $i => $property) {
                $relation = $meta->relation($property);
                $key = '' === $path ? $property : $path.'.'.$property;
                if ('one-to-many' === $relation['kind'] || 'many-to-many' === $relation['kind']) {
                    if ($i !== array_key_last($properties)) {
                        throw new LogicException("{$meta->class}::\${$property} is a collection: continue from its entities with a second closure, include(fn(...) => ...->{$property}, fn(...) => ...)");
                    }
                    $load = $loads[$key] ?? null;
                    $loads[$key] = ['kind' => 'many', 'parent' => $path, 'property' => $property, 'owner' => $meta->class, 'relation' => $relation, 'includes' => [
                        ...(null !== $load && 'many' === $load['kind'] ? $load['includes'] : []),
                        ...([] === $then ? [] : [$then]),
                    ], 'filters' => [
                        ...(null !== $load && 'many' === $load['kind'] ? $load['filters'] : []),
                        ...(null === $filter ? [] : [$filter + ['values' => $values]]),
                    ]];
                    continue 2;
                }
                [$alias, $join] = SqlTranslator::join($alias, $meta, $property, $relation);
                $joins[$join] = true;
                $this->joinClasses[$join] = $relation['target'];
                if (!$relation['nullable']) {
                    $this->requiredJoins[$join] = true;
                }
                $meta = Metadata::for($relation['target']);
                if (!isset($loads[$key])) {
                    $select .= ', '.self::columns($alias, $meta);
                    $loads[$key] = ['kind' => 'one', 'parent' => $path, 'property' => $property, 'class' => $meta->class, 'nullable' => $relation['nullable'], 'hides' => 'many-to-one' === $relation['kind'] && ([] !== $this->db->conditions($meta->class) || null !== $meta->tenantColumn()), 'offset' => $columns, 'count' => \count($meta->selected()), 'id' => $columns + (int) array_search(array_values($meta->keyColumns())[0], $meta->selected(), true)];
                    $columns += \count($meta->selected());
                }
                $path = $key;
            }
            if ([] !== $then) {
                $this->load($then, $alias, $meta, $path, $select, $joins, $loads, $columns);
            }
        }
    }

    /**
     * @param iterable<list<int|float|string|bool|null>> $rows
     * @param array<string, Load>                        $loads
     *
     * @return list<object>
     */
    private function hydrate(iterable $rows, array $loads): array
    {
        $root = Hydrator::for($this->class, $this->db->dialect);
        $hydrators = [];
        foreach ($loads as $key => $load) {
            if ('one' === $load['kind']) {
                $hydrators[$key] = Hydrator::for($load['class'], $this->db->dialect);
            }
        }
        $count = \count(Metadata::for($this->class)->selected());
        $results = $entities = [];
        foreach ($rows as $row) {
            $entity = $root(\array_slice($row, 0, $count));
            $objects = ['' => $entity];
            foreach ($loads as $key => $load) {
                if ('one' !== $load['kind']) {
                    continue;
                }
                $object = null === $row[$load['id']] ? null : $hydrators[$key](\array_slice($row, $load['offset'], $load['count']));
                if (null === $object && !$load['nullable'] && null !== $objects[$load['parent']]) {
                    throw new LogicException(\sprintf('%s::$%s cannot be null, and its %s is missing: its row belongs to another tenant, or its foreign key refers to no row', $objects[$load['parent']]::class, $load['property'], $load['class']));
                }
                $objects[$key] = $object;
                if (null !== $objects[$load['parent']]) {
                    Hydrator::assign($objects[$load['parent']], $load['property'], $object);
                    if (null === $object && $load['hides']) {
                        Hydrator::hide($objects[$load['parent']], $load['property']);
                    }
                }
            }
            $results[] = $entity;
            $entities[] = $objects;
        }
        foreach ($loads as $load) {
            if ('many' === $load['kind']) {
                $this->loadCollection($load, array_values(array_filter(array_column($entities, $load['parent']))));
            }
        }

        return $results;
    }

    /**
     * Loads a collection of every parent with a single query, then groups it by parent.
     *
     * @param Collection   $load
     * @param list<object> $parents
     */
    private function loadCollection(array $load, array $parents): void
    {
        if ([] === $parents) {
            return;
        }
        $ids = $keys = [];
        foreach ($parents as $i => $parent) {
            $key = Persister::key($parent, $this->db->dialect);
            $ids[$i] = implode("\0", $key);
            $keys[$ids[$i]] = $key;
        }
        Metadata::for($load['owner'])->checkCollection($load['property']);
        $query = new self($this->db, $load['relation']['target']);
        $query->includes = $load['includes'];
        $query->navigations = $this->navigations;
        $children = $query->ownedBy($load['relation'], Metadata::for($load['owner']), array_values($keys), $load['filters']);
        $index = $load['relation']['indexBy'];
        foreach ($parents as $i => $parent) {
            $collection = $children[$ids[$i]] ?? [];
            if (null !== $index) {
                $indexed = [];
                foreach ($collection as $child) {
                    $key = $child;
                    foreach (explode('.', $index) as $step) { // a property of a value object
                        $key = \is_object($key) ? Hydrator::read($key, $step) : null;
                    }
                    $key = $key instanceof \BackedEnum ? $key->value : $key;
                    if (!\is_int($key) && !\is_string($key)) {
                        throw new LogicException("{$load['owner']}::\${$load['property']} is indexed by \${$index}, which holds no int or string");
                    }
                    if (isset($indexed[$key])) {
                        throw new LogicException(\sprintf('%s::$%s is indexed by $%s, and two of its entities have the key %s: make it unique for each %s', $load['owner'], $load['property'], $index, var_export($key, true), $load['owner']));
                    }
                    $indexed[$key] = $child;
                }
                $collection = $indexed;
            }
            Hydrator::assign($parent, $load['property'], $collection);
        }
    }

    /**
     * The entities of a collection, with their own includes, by primary key of their owner.
     *
     * @param OneToManyRelation|ManyToManyRelation $relation
     * @param list<non-empty-list<int|string>>     $keys
     * @param list<CollectionFilter>               $filters
     *
     * @return array<int|string, non-empty-list<object>>
     */
    private function ownedBy(array $relation, Metadata $owner, array $keys, array $filters): array
    {
        $meta = Metadata::for($this->class);
        [$columns, $link] = SqlTranslator::owner('t0', $relation);
        $select = self::columns('t0', $meta);
        $joins = $owners = $children = [];
        $loads = $this->loads($meta, $select, $joins);
        $where = '';
        $params = [];
        if (1 === \count($columns)) {
            $values = array_column($keys, 0);
            $owned = $columns[0].$this->db->dialect->in($values);
            $params[] = $this->db->dialect->list($values);
        } else {
            $owned = $this->db->dialect->tuples($columns, SqlTranslator::keyTypes($owner), $keys, $params);
        }
        foreach ($filters as ['parts' => $parts, 'joins' => $needed, 'joined' => $joined, 'required' => $required, 'values' => $values]) {
            $joins += array_fill_keys($needed, true);
            $this->joinClasses += $joined;
            $this->requiredJoins += array_fill_keys($required, true);
            $where .= ' AND ';
            $this->db->renderer->render($parts, $values, $where, $params);
        }
        foreach ($this->db->conditions($this->class) as $condition) {
            [$parts, $values] = $this->condition($condition, $joins);
            $where .= ' AND ';
            $this->db->renderer->render($parts, $values, $where, $params);
        }
        $native = SqlTranslator::hidden($meta, 't0');
        if ([] !== $native) {
            $where .= ' AND ';
            $this->db->renderer->render($native, [], $where, $params);
        }
        $joinParams = $joinsWhereParams = [];
        $from = $this->joins($joins, $joinParams, $where, $joinsWhereParams);
        $params = [...$joinParams, ...$params, ...$joinsWhereParams];
        $order = [];
        foreach ($relation['orderBy'] as $property => $descending) {
            $field = $meta->fields[$property];
            $order[] = $this->db->dialect->sort('t0."'.$field['column'].'"', [], $descending, $field['nullable'], $params);
        }
        $sql = \sprintf(
            'SELECT %s, %s FROM "%s" t0%s WHERE %s%s ORDER BY %s',
            $select, implode(', ', $columns), $meta->table, $link.$from,
            $owned, $where, implode(', ', [...$order, ...SqlTranslator::names('t0', $meta->keyColumns())]),
        );
        // the last columns are the owner: kept apart while the rows are streamed to the hydration
        $rows = (function () use ($sql, $params, $columns, &$owners): \Generator {
            foreach ($this->db->iterate($sql, $params) as $row) {
                $owners[] = implode("\0", array_splice($row, -\count($columns)));
                yield $row;
            }
        })();
        foreach ($this->hydrate($rows, $loads) as $i => $entity) {
            $children[$owners[$i] ?? ''][] = $entity;
        }

        return $children;
    }

    /**
     * Runs an aggregate over the matching rows, as `SELECT AGG(v) FROM (SELECT <value> AS v FROM ...) s`: the subquery keeps take() and skip().
     *
     * @return array{0: int|float|string|bool|null, 1: ?string} value, PHP type of the selected property
     */
    private function aggregate(string $function, ?\Closure $selector): array
    {
        $meta = Metadata::for($this->class);
        $select = '1';
        $params = $joins = [];
        $type = null;
        if (null !== $selector) {
            $select = '';
            [$artifact, $slots] = $this->db->compile($selector, 'select', $this->class);
            $this->reach($artifact);
            $type = SqlLanguage::valueType($artifact);
            if ('scalar' !== ($artifact['plan']['shape'] ?? null) || [] === $artifact['parts']) {
                throw new LogicException('An aggregate needs a single value, such as fn(Order $o) => $o->amount');
            }
            $this->db->renderer->render($artifact['parts'], $slots, $select, $params);
            $joins = array_fill_keys($artifact['joins'], true);
        }
        // the order changes the result only when it chooses the rows, and PostgreSQL would sort them for nothing
        $c = $this->clauses($joins, null !== $this->limit || 0 !== $this->offset);
        $sql = 'SELECT '.$function.' FROM (SELECT '.$select.' AS v FROM '.$this->source($meta).$this->tail($c).') s';

        return [$this->db->fetchAll($sql, [...$params, ...$c['params']])[0][0] ?? null, $type];
    }

    private function extreme(string $function, \Closure $selector): mixed
    {
        [$value, $type] = $this->aggregate($function, $selector);

        return null === $type ? Converter::number($value) ?? $value : Converter::fromDb($value, $type);
    }

    private static function columns(string $alias, Metadata $meta): string
    {
        return implode(', ', SqlTranslator::names($alias, $meta->selected()));
    }
}
