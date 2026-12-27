<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie;

use Eyrie\Closure\LambdaCompiler;
use Eyrie\Closure\Warmer;
use Eyrie\Document\DocumentQuery;
use Eyrie\Exception\InvalidArgumentException;
use Eyrie\Exception\LockNotAvailableException;
use Eyrie\Exception\LogicException;
use Eyrie\Exception\StaleEntityException;
use Eyrie\Exception\TransactionCancelledException;
use Eyrie\Mapping\Converter;
use Eyrie\Mapping\Entity;
use Eyrie\Mapping\Metadata;
use Eyrie\Schema\EntitySchema;
use Eyrie\Schema\History;
use Eyrie\Schema\MysqlSchema;
use Eyrie\Schema\SchemaDiff;
use Eyrie\Schema\SqliteSchema;
use Eyrie\Sql\Dialect;
use Eyrie\Sql\Mariadb;
use Eyrie\Sql\Mysql;
use Eyrie\Sql\Postgres;
use Eyrie\Sql\Renderer;
use Eyrie\Sql\Sqlite;
use Eyrie\Sql\SqlLanguage;
use Eyrie\Sql\SqlTranslator;

/**
 * Entry point. Holds no state tied to an HTTP request: can be created once per worker.
 *
 * @phpstan-import-type ManyToManyRelation from Metadata
 * @phpstan-import-type Parts from SqlTranslator
 * @phpstan-import-type Compiled from SqlLanguage
 * @phpstan-import-type Purpose from LambdaCompiler
 * @phpstan-import-type Results from Dialect as GroupResults
 */
final class Database
{
    /** Seconds without a statement after which the connection is checked before it is used again. */
    private const float IDLE = 1.0;

    /** The connection, opened when it is first used: creating a Database does not need the database. */
    public \PDO $pdo {
        get => $this->state->pdo ??= $this->open();
    }
    /** @var (\Closure(): \PDO)|null */
    private readonly ?\Closure $connect;
    private readonly ConnectionState $state;
    /** @var list<Filter> */
    private array $filters = [];
    /**
     * @internal its statistics may be read, as the profiler does
     *
     * @var LambdaCompiler<Compiled>
     */
    public readonly LambdaCompiler $compiler;
    /** @internal */
    public readonly Dialect $dialect;
    /** @internal */
    public private(set) Renderer $renderer;
    private Persister $persister;
    /** @var array{value: int|string|null, entity: ?object}|null the tenant of forTenant(), a null value for allTenants() */
    private ?array $tenant = null;
    /** @var array<int, bool> options of every statement */
    private array $statementOptions;

    /**
     * Wraps a connection: `new Database(\PDO::connect('pgsql:host=db;dbname=app', 'app', 'secret'), __DIR__.'/var/eyrie')`.
     * Creating it sends nothing to the database when the connection is a closure. The dialect of SQL is chosen from the driver
     * of the connection: PostgreSQL, MySQL, MariaDB or SQLite.
     *
     * @param \PDO|(\Closure(): \PDO) $pdo        the connection, or a closure that opens it: the closure is called for the first
     *                                            statement, and again when a worker finds the connection lost (see the guide of
     *                                            the runtimes)
     * @param string                  $cacheDir   the directory of the translated closures, created when missing: one PHP file
     *                                            for each closure, read by opcache. Clear it on deployment, then call warm()
     * @param bool                    $autoReload whether a closure whose file changed is translated again: true in development,
     *                                            false in production, where the files only change with a deployment
     * @param QueryLogger|null        $logger     receives every statement, its parameters and its duration
     * @param string|null             $driver     the driver of the connection that the closure opens: `pgsql` (by default),
     *                                            `mysql`, `mariadb` or `sqlite`. With a connection given as is, it is read from
     *                                            the connection, and a different value throws
     *
     * @throws InvalidArgumentException when the driver is not supported, or differs from the one of the connection
     */
    public function __construct(
        \PDO|\Closure $pdo,
        string $cacheDir,
        bool $autoReload = true,
        private readonly ?QueryLogger $logger = null,
        ?string $driver = null,
    ) {
        if ($pdo instanceof \PDO && null !== $driver && $driver !== $actual = self::driver($pdo)) {
            throw new InvalidArgumentException(\sprintf('The connection uses the driver %s, not %s: the driver is only needed with a closure', \is_string($actual) ? $actual : '?', $driver));
        }
        $this->dialect = self::dialect($pdo instanceof \PDO ? self::driver($pdo) : $driver ?? 'pgsql');
        $this->state = new ConnectionState();
        if ($pdo instanceof \Closure) {
            $this->connect = $pdo;
        } else {
            $this->connect = null;
            $this->state->pdo = $pdo;
            $this->dialect->connect($pdo, opened: false);
        }
        /** @var LambdaCompiler<Compiled> $compiler PHPStan forgets the literals of the shape */
        $compiler = new LambdaCompiler(new SqlLanguage($this->dialect), $cacheDir, $autoReload);
        $this->compiler = $compiler;
        $this->renderer = new Renderer($this->dialect, $this->tenantValue(...), $this->filterConditions(...));
        $this->persister = new Persister($this);
    }

    private static function driver(\PDO $pdo): mixed
    {
        $driver = $pdo->getAttribute(\PDO::ATTR_DRIVER_NAME);

        return 'mysql' === $driver && Mysql::isMariadb($pdo) ? 'mariadb' : $driver;
    }

    /** @internal */
    public static function dialect(mixed $driver): Dialect
    {
        return match ($driver) {
            'pgsql' => new Postgres(),
            'sqlite' => new Sqlite(),
            'mysql' => new Mysql(),
            'mariadb' => new Mariadb(),
            default => throw new InvalidArgumentException(\sprintf('Eyrie supports PostgreSQL, MySQL, MariaDB and SQLite, not %s', \is_string($driver) ? $driver : 'this connection')),
        };
    }

    /**
     * Starts a query on an entity: `$db->from(User::class)->where(fn(User $u) => $u->age >= 18)->toList()`. Nothing is sent
     * to the database before a method that runs the query, such as toList().
     *
     * @template T of object
     *
     * @param class-string<T> $class     the entity, a class with #[Entity]
     * @param string|null     $function  a function of the database that returns rows of the table, read instead of the table:
     *                                   `from(Product::class, 'products_near', [$point])`. PostgreSQL only
     * @param list<mixed>     $arguments the arguments of the function, sent as parameters
     *
     * @return Query<T, T>
     *
     * @throws LogicException when a function is given on another database than PostgreSQL
     */
    public function from(string $class, ?string $function = null, array $arguments = []): Query
    {
        if (null !== $function && 'pgsql' !== $this->dialect->driver()) {
            throw new LogicException('from(function: ...) needs PostgreSQL: the other databases have no function that returns rows');
        }
        /** @var Query<T, T> $query without select(), the results are the entities */
        $query = new Query($this, $class, $function, $arguments);

        return $query;
    }

    /**
     * Starts a query on the rows of a SELECT, for what has no closure, such as a recursive query or a window function:
     * `$db->fromSql(Category::class, 'WITH RECURSIVE tree AS (...) SELECT * FROM tree', [$id])->where(...)->toList()`.
     * Every operator applies, and so do the tenant, the soft delete and the filters, on the rows that the SQL returns. Its
     * ORDER BY is not kept: use orderBy().
     *
     * @template T of object
     *
     * @param class-string<T> $class  the entity whose columns the SQL returns, by their names
     * @param string          $sql    a SELECT, with `?` for each parameter
     * @param list<mixed>     $params the values of the parameters, converted as for fetchAll()
     *
     * @return Query<T, T>
     */
    public function fromSql(string $class, string $sql, array $params = []): Query
    {
        /** @var Query<T, T> $query without select(), the results are the entities */
        $query = new Query($this, $class, null, $params, rtrim($sql, "; \t\n\r"));

        return $query;
    }

    /**
     * A copy whose queries also match the conditions of the filters, such as the region of the request:
     * `$db->filtered(new RegionFilter($region))`. The copy shares the connection and its transaction; this database is
     * unchanged. The conditions are also added to the joins and subqueries that read a filtered entity: include() gives
     * null to a nullable relation whose entity is hidden. The writes of entities and raw SQL are not filtered.
     *
     * @param Filter ...$filters each gives the condition of the entities it names
     */
    public function filtered(Filter ...$filters): self
    {
        $db = $this->copy();
        $db->filters = [...$this->filters, ...array_values($filters)];

        return $db;
    }

    /**
     * A copy without the filters of the given classes: `$db->unfiltered(RegionFilter::class)`, for an administration page.
     *
     * @param class-string<Filter> ...$classes the classes of the filters to remove
     */
    public function unfiltered(string ...$classes): self
    {
        $db = $this->copy();
        $db->filters = array_values(array_filter($this->filters, static fn (Filter $filter) => !array_any($classes, static fn (string $class) => $filter instanceof $class)));

        return $db;
    }

    /** @internal a copy without any filter: a unique key of the database does not know them */
    public function withoutFilters(): self
    {
        $db = $this->copy();
        $db->filters = [];

        return $db;
    }

    /**
     * A copy whose queries and writes of the entities with a #[Tenant] only see the rows of this tenant. The copy shares the
     * connection and its transaction; this database is unchanged. Without forTenant() or allTenants(), a query or a write of
     * such an entity throws.
     *
     * @param int|string|object $tenant an entity, such as the customer of the request, or the value of the tenant column: an
     *                                  id, a Uuid or a BackedEnum
     *
     * @throws InvalidArgumentException when the object is neither an entity nor a value stored as an integer or a text
     */
    public function forTenant(int|string|object $tenant): self
    {
        $db = $this->copy();
        if (\is_object($tenant) && [] !== new \ReflectionClass($tenant)->getAttributes(Entity::class)) {
            $db->tenant = ['value' => Persister::key($tenant, $this->dialect)[0], 'entity' => $tenant];

            return $db;
        }
        $value = $this->dialect->value($tenant);
        $db->tenant = ['value' => \is_int($value) || \is_string($value) ? $value : throw new InvalidArgumentException(\sprintf('A tenant is an entity, or a value stored as an integer or a text: %s given', get_debug_type($tenant))), 'entity' => null];

        return $db;
    }

    /** A copy that reads and writes the rows of every tenant, for administration and commands. */
    public function allTenants(): self
    {
        $db = $this->copy();
        $db->tenant = ['value' => null, 'entity' => null];

        return $db;
    }

    /**
     * The tenant of the rows of an entity with a #[Tenant]: null for all of them.
     *
     * @return array{value: int|string|null, entity: ?object}
     *
     * @internal
     */
    public function tenant(string $class): array
    {
        return $this->tenant ?? throw new LogicException("$class has a #[Tenant]: choose it with forTenant(), or read every tenant with allTenants()");
    }

    /** @internal see Renderer */
    public function tenantValue(string $class): int|string|null
    {
        return $this->tenant($class)['value'];
    }

    /** A copy with its own renderer and persister, which read the tenant of the copy. */
    private function copy(): self
    {
        $db = clone $this;
        $db->renderer = new Renderer($db->dialect, $db->tenantValue(...), $db->filterConditions(...));
        $db->persister = new Persister($db);

        return $db;
    }

    /**
     * The conditions of the filters on an entity.
     *
     * @param class-string $class
     *
     * @return list<\Closure>
     *
     * @internal
     */
    public function conditions(string $class): array
    {
        $conditions = [];
        foreach ($this->filters as $filter) {
            $condition = $filter->condition($class);
            if (null !== $condition) {
                $conditions[] = $condition;
            }
        }

        return $conditions;
    }

    /** @internal whether a filter may change the rows that a query reads */
    public function isFiltered(): bool
    {
        return [] !== $this->filters;
    }

    /**
     * The conditions of the filters of an entity read through a join or a subquery, in its alias: see Renderer.
     *
     * @param class-string $class
     *
     * @return list<array{0: Parts, 1: list<mixed>}> the SQL of each condition, and its captured values
     *
     * @internal
     */
    public function filterConditions(string $class, string $alias): array
    {
        $conditions = [];
        foreach ($this->conditions($class) as $condition) {
            [$artifact, $values, $hasQueries] = $this->compile($condition, 'filter', $class, alias: $alias);
            // the list of another query is a subquery too: see Dialect::exists()
            $isPlain = [] === $artifact['joins'] && [] === ($artifact['entities'] ?? []) && !$hasQueries;
            $conditions[] = $isPlain ? [$artifact['parts'], $values] : $this->ownCondition($condition, $class, $alias);
        }

        return $conditions;
    }

    /**
     * The condition of a filter that reads other tables, in a table of its own: the ON clause of a join only sees the tables
     * before it, and the joins of the query have filters that a condition must not see.
     *
     * @param class-string $class
     * @param string       $alias the row that the condition is about
     *
     * @return array{0: Parts, 1: list<mixed>}
     *
     * @internal
     */
    public function ownCondition(\Closure $condition, string $class, string $alias): array
    {
        // short: PostgreSQL cuts the names after 63 bytes, and the alias of a join is a path
        $own = '"f'.hash('xxh32', $alias).'"';
        [$artifact, $values] = $this->compile($condition, 'filter', $class, alias: $own);
        $meta = Metadata::for($class);
        $joins = [];
        foreach ($artifact['joins'] as $join) {
            $joined = $artifact['joined'][$join] ?? throw new LogicException('A join has an entity');
            $tenant = Metadata::for($joined)->tenantColumn();
            $joins = SqlTranslator::merge($joins, ' '.$join, null === $tenant ? [] : [' AND ', ['tenant', SqlTranslator::joinAlias($join).".\"$tenant\"", $joined]]);
        }
        $key = array_map(static fn (string $own, string $theirs) => "$own = $theirs", SqlTranslator::names($own, $meta->keyColumns()), SqlTranslator::names($alias, $meta->keyColumns()));

        return [SqlTranslator::merge($this->dialect->exists().\sprintf(' FROM "%s" %s', $meta->table, $own), $joins, ' WHERE '.implode(' AND ', $key).' AND (', $artifact['parts'], '))'), $values];
    }

    /**
     * Translates a closure of a query of this database: see LambdaCompiler::compile().
     *
     * @param Purpose           $purpose
     * @param class-string      $class
     * @param GroupResults|null $results
     * @param array<mixed>      $siblings
     *
     * @return array{Compiled, list<mixed>, bool} translation, captured values, whether some are queries
     *
     * @internal
     */
    public function compile(\Closure $closure, string $purpose, string $class, ?array $results = null, array $siblings = [], string $alias = 't0'): array
    {
        $compiled = $this->compiler->compile($closure, $purpose, $class, $results, $siblings, $alias);
        if ($compiled[2]) {
            $entities = $compiled[0]['inner'] ?? [];
            array_walk_recursive($compiled[1], function (mixed &$value) use ($entities): void {
                if ($value instanceof DocumentQuery) {
                    $value = $value->toList(); // another database
                }
                if ($value instanceof self && $value !== $this) {
                    $this->checkInner($value, $entities);
                }
            });
        }

        return $compiled;
    }

    /**
     * A query inside a closure becomes a part of the SQL of the one around it, with the filters and the tenant of this one.
     *
     * @param list<class-string> $entities the ones that the inner queries read
     */
    private function checkInner(self $inner, array $entities): void
    {
        foreach ($entities as $class) {
            $ignored = array_any($inner->filters, fn (Filter $filter) => null !== $filter->condition($class) && !\in_array($filter, $this->filters, true));
            $tenant = null !== ($inner->tenant['value'] ?? null) && null !== Metadata::for($class)->tenantColumn() && $inner->tenant['value'] !== ($this->tenant['value'] ?? null);
            if ($ignored || $tenant) {
                throw new LogicException(\sprintf('A query inside a closure must read the same database as the query around it, which has not the %s of the inner one for %s: start both from the same copy', $ignored ? 'filters' : 'tenant', $class));
            }
        }
    }

    /**
     * Translates the query closures of the given files or directories into the cache, so that no request translates them.
     * Run it on deployment, after clearing the cache directory: the Symfony and Laravel commands do it.
     *
     * @param iterable<string> $paths the files or directories of the code that holds queries
     *
     * @return array{compiled: int, errors: list<string>} the number of closures translated, and the errors of those that cannot
     *                                                    be: fail the deployment when there are some
     */
    public function warm(iterable $paths): array
    {
        return new Warmer($this->compiler)->warm($paths);
    }

    /**
     * Creates the tables, indexes and foreign keys of the entities found in the given files or directories, such as in the
     * setUp() of a test. A database that keeps its data needs migrations instead.
     *
     * @param iterable<string> $paths the files or directories of the entities
     *
     * @throws LogicException when no entity is found
     * @throws \PDOException  when the database refuses the statement
     */
    public function createTables(iterable $paths): void
    {
        $tables = EntitySchema::fromPaths($paths);
        if ([] === $tables) {
            throw new LogicException('createTables() found no entity');
        }
        if ('sqlite' === $this->dialect->driver()) {
            $statements = array_merge(...array_map(SqliteSchema::create(...), array_values($tables)));
        } else {
            foreach ($tables as $table) {
                [] === $table->triggers || throw new LogicException("createTables() does not create the functions of the database, and the table \"{$table->name}\" has a trigger: run the migrations");
            }
            $diff = $this->dialect instanceof Mysql ? null : new SchemaDiff([], $tables, [], new History(''));
            $statements = null === $diff ? new MysqlSchema($this)->create($tables) : [...$diff->required(), ...$diff->comments()];
        }
        if ($this->dialect instanceof Mysql) {
            if ($this->pdo->inTransaction()) {
                throw new LogicException("createTables() cannot run in a transaction: {$this->dialect->name()} commits it when a table is created");
            }
            array_walk($statements, fn (string $sql) => $this->pdo->exec($sql));

            return;
        }
        $this->transaction(static function (self $db) use ($statements): void {
            array_walk($statements, static fn (string $sql) => $db->pdo->exec($sql));
        });
    }

    /**
     * Inserts the entities, and gives each one its generated primary key and the values computed by the database. An entity
     * is inserted after the ones it refers to, whatever their order, and the entities of a class are inserted with one
     * statement. A related entity that is not given is not inserted: insert it first, or give it too.
     * Several entities are inserted in a transaction: all of them or none.
     *
     * @param object ...$entities the entities to insert, of one or several classes
     *
     * @throws \PDOException when the database refuses a row, such as a duplicate key
     */
    public function insert(object ...$entities): void
    {
        $this->atomically($entities, fn () => $this->persister->insert($entities), restore: false);
    }

    /**
     * Inserts the entities, or updates the row that has the same key: `upsert(fn(Product $p) => $p->sku, ...$products)`.
     * The key is the primary key or a #[Unique] of their class. Every column that insert() would write is updated, except the
     * key and the primary key. Each entity gets the primary key and the computed values of its row. The entities are written
     * in a transaction. With a #[SoftDelete], the row that has the key is restored when it was deleted.
     *
     * @template T of object
     *
     * @param \Closure(T): mixed $key         the property of the key, or an array of them for a composite key
     * @param T                  ...$entities entities of a single class
     *
     * @throws LogicException           when the key is not a unique key of the class, or when the class has a #[Version]; with
     *                                  a #[Tenant], when the key does not contain it; on MySQL and MariaDB, when the class has
     *                                  another unique key
     * @throws InvalidArgumentException when the entities are not of the same class, or two of them have the same key
     * @throws \PDOException            when the database refuses the statement
     */
    public function upsert(\Closure $key, object ...$entities): void
    {
        $this->upsertAll($key, $entities, true);
    }

    /**
     * Inserts the entities whose key is not in the table, and leaves the rows that have it unchanged:
     * `insertMissing(fn(Product $p) => $p->sku, ...$products)`. Each entity gets the primary key of its row, inserted or not.
     * The rules of upsert() apply.
     *
     * @template T of object
     *
     * @param \Closure(T): mixed $key         the property of the key, or an array of them for a composite key
     * @param T                  ...$entities entities of a single class
     *
     * @throws LogicException           as upsert(), and when the class has a #[SoftDelete], unless the #[Unique] of the key
     *                                  leaves the deleted rows out
     * @throws InvalidArgumentException as upsert()
     * @throws \PDOException            when the database refuses the statement
     */
    public function insertMissing(\Closure $key, object ...$entities): void
    {
        $this->upsertAll($key, $entities, false);
    }

    /**
     * Runs the writes of several entities in a transaction, so that all of them are written or none. When it fails, the
     * properties that the writes changed, such as a version, are put back. An inserted entity keeps the key that the
     * database rolled back: it was not initialized before.
     *
     * @param array<object>    $entities
     * @param \Closure(): void $work
     */
    private function atomically(array $entities, \Closure $work, bool $restore = true): void
    {
        if (2 > \count($entities)) {
            $work();

            return;
        }
        $entities = array_values($entities);
        $snapshot = $restore ? Hydrator::snapshot($entities) : [];
        try {
            $this->transaction($work);
        } catch (\Throwable $e) {
            $restore && Hydrator::restore($entities, $snapshot);
            throw $e;
        }
    }

    /** @param array<object> $entities */
    private function upsertAll(\Closure $key, array $entities, bool $update): void
    {
        $entities = array_values($entities);
        if ([] === $entities) {
            return;
        }
        $paths = $this->compile($key, 'include', $entities[0]::class)[0]['paths'] ?? [];
        // the keys are read after the write, which may throw: all the entities are written or none
        $this->transaction(fn () => $this->persister->upsert($entities, $paths, $update));
    }

    /**
     * Writes every initialized mapped column of the entities, by primary key. Several entities are updated in a transaction.
     * A row that no longer exists is not an error, unless the entity has a #[Version] or a #[Tenant]: use track() to write
     * only the columns that changed.
     *
     * The foreign key of a relation that include() read as null because a filter or the tenant hides its entity is left
     * unchanged, for the object returned by the query only: a clone or an unserialized copy writes the null, and needs track().
     *
     * @param object ...$entities the entities to update
     *
     * @throws StaleEntityException when an entity with a #[Version] was changed since it was loaded, or when the row of an
     *                              entity with a #[Tenant] belongs to another tenant
     * @throws \PDOException        when the database refuses the statement
     */
    public function update(object ...$entities): void
    {
        $this->atomically($entities, function () use ($entities): void {
            foreach ($entities as $entity) {
                $this->persister->update($entity);
            }
        });
    }

    /**
     * Deletes the entities by primary key, each one before the ones it refers to. Several entities are deleted in a
     * transaction. On an entity with a #[SoftDelete], the row is deleted too: softDelete() keeps it.
     *
     * @param object ...$entities the entities to delete
     *
     * @throws StaleEntityException when an entity with a #[Version] was changed since it was loaded, or when the row of an
     *                              entity with a #[Tenant] belongs to another tenant
     * @throws \PDOException        when a foreign key refers to a row
     */
    public function delete(object ...$entities): void
    {
        $this->atomically($entities, function () use ($entities): void {
            foreach (array_merge(...array_reverse($this->persister->sort($entities))) as $entity) {
                $this->persister->delete($entity);
            }
        });
    }

    /**
     * Marks entities with a #[SoftDelete] as deleted now, by primary key, and sets their property: the queries leave them out
     * from then on. Several entities are written in a transaction.
     *
     * @param object ...$entities the entities to mark as deleted
     *
     * @throws LogicException       when an entity has no #[SoftDelete]
     * @throws StaleEntityException when an entity with a #[Version] was changed since it was loaded
     * @throws \PDOException        when the database refuses the statement
     */
    public function softDelete(object ...$entities): void
    {
        $this->writeDeletion($entities, new \DateTimeImmutable());
    }

    /**
     * Restores entities marked as deleted by softDelete(): their date of deletion becomes null. Several entities are written
     * in a transaction.
     *
     * @param object ...$entities the entities to restore
     *
     * @throws LogicException       when an entity has no #[SoftDelete]
     * @throws StaleEntityException when an entity with a #[Version] was changed since it was loaded
     * @throws \PDOException        when the database refuses the statement
     */
    public function restore(object ...$entities): void
    {
        $this->writeDeletion($entities, null);
    }

    /** @param array<object> $entities */
    private function writeDeletion(array $entities, ?\DateTimeImmutable $at): void
    {
        $this->atomically($entities, fn () => $this->writeDeletions($entities, $at));
    }

    /** @param array<object> $entities */
    private function writeDeletions(array $entities, ?\DateTimeImmutable $at): void
    {
        foreach ($entities as $entity) {
            $meta = Metadata::for($entity::class);
            $property = $meta->softDelete ?? throw new LogicException("{$meta->class} has no #[SoftDelete]: delete() deletes it");
            $previous = Hydrator::values($entity)[$property] ?? null;
            Hydrator::assign($entity, $property, $at);
            try {
                $this->persister->update($entity, [$meta->fields[$property]['column']]);
            } catch (\Throwable $e) {
                Hydrator::assign($entity, $property, $previous);
                throw $e;
            }
        }
    }

    /**
     * Adds entities to a many-to-many relation: `link($user, fn(User $u) => $u->tags, $php, $sql)` inserts the rows of the
     * link table. A link that exists already is kept, when the table has a primary key or a unique constraint on its two
     * columns. The property of the entity is not changed. With forTenant(), the entity and the targets must belong to the
     * tenant.
     *
     * @template T of object
     *
     * @param T                  $entity     the owner of the relation, inserted before
     * @param \Closure(T): mixed $relation   the many-to-many property: `fn(User $u) => $u->tags`
     * @param object             ...$targets the entities to link, of the class of the relation
     *
     * @return int number of added links
     *
     * @throws LogicException           when the closure is not a many-to-many relation, or when an entity belongs to another
     *                                  tenant
     * @throws InvalidArgumentException when a target is not of the class of the relation
     * @throws \PDOException            when the database refuses the statement
     */
    public function link(object $entity, \Closure $relation, object ...$targets): int
    {
        return $this->persister->link($entity, $this->manyToMany($entity, $relation), $targets);
    }

    /**
     * Removes entities from a many-to-many relation: `unlink($user, fn(User $u) => $u->tags, $php)` deletes the rows of the
     * link table. The entities themselves are not deleted, and the property of the entity is not changed.
     *
     * @template T of object
     *
     * @param T                  $entity     the owner of the relation
     * @param \Closure(T): mixed $relation   the many-to-many property: `fn(User $u) => $u->tags`
     * @param object             ...$targets the entities to unlink
     *
     * @return int number of removed links
     *
     * @throws LogicException           as link()
     * @throws InvalidArgumentException when a target is not of the class of the relation
     * @throws \PDOException            when the database refuses the statement
     */
    public function unlink(object $entity, \Closure $relation, object ...$targets): int
    {
        return $this->persister->unlink($entity, $this->manyToMany($entity, $relation), $targets);
    }

    /** @return ManyToManyRelation */
    private function manyToMany(object $entity, \Closure $navigation): array
    {
        $paths = $this->compile($navigation, 'include', $entity::class)[0]['paths'] ?? [];
        $relation = 1 === \count($paths) && 1 === \count($paths[0]) ? Metadata::for($entity::class)->relation($paths[0][0]) : null;

        return 'many-to-many' === ($relation['kind'] ?? null) ? $relation : throw new LogicException('Expected a many-to-many relation of the entity, such as fn(User $u) => $u->tags');
    }

    /**
     * An entity of which only the primary key is known, without a query: to write or compare a relation, such as
     * `new Order($db->reference(Customer::class, 5))`, or to delete it. Reading another property throws a LogicException. A
     * composite key is given by property: `reference(OrderLine::class, ['order' => 42, 'product' => 7])`.
     *
     * @template T of object
     *
     * @param class-string<T>                        $class the entity
     * @param int|string|object|array<string, mixed> $id    the value of the primary key, by property for a composite key
     *
     * @return T
     *
     * @throws InvalidArgumentException when a value of the key is missing, or a composite key is given as a single value
     */
    public function reference(string $class, int|string|object|array $id): object
    {
        return Hydrator::reference($class, $id);
    }

    /**
     * Takes a snapshot of the entities: save() on the result writes the columns changed since, and only them.
     *
     * @param object ...$entities entities loaded or inserted before
     */
    public function track(object ...$entities): Tracker
    {
        $tracker = new Tracker($this->persister, $this->transaction(...));
        $tracker->track(...$entities);

        return $tracker;
    }

    /**
     * Calls a stored procedure: `call('close_month', 2026, 3)`, or with the names of its parameters
     * `call('close_month', year: 2026)`. PostgreSQL, MySQL and MariaDB.
     *
     * @param string $procedure    its name, possibly with its schema
     * @param mixed  ...$arguments its IN and INOUT parameters, by position or by name
     *
     * @return array<string, mixed> its OUT and INOUT parameters by name, as the database returns them; empty without any
     *
     * @throws InvalidArgumentException when the name is not a valid identifier
     * @throws LogicException           on SQLite, which has no stored code
     * @throws \PDOException            when the procedure fails
     */
    public function call(string $procedure, mixed ...$arguments): array
    {
        if ($this->dialect instanceof Mysql) {
            return $this->dialect->call($this, $procedure, $arguments);
        }
        $this->dialect->needsStoredCode('call()');
        $list = [];
        foreach (array_keys($arguments) as $name) {
            $list[] = \is_int($name) ? '?' : self::identifier($name).' => ?';
        }
        $statement = $this->run('CALL '.self::identifier($procedure).'('.implode(', ', $list).')', array_values(array_map(Converter::toDb(...), $arguments)));
        /** @var array<string, mixed>|false $result */
        $result = 0 === $statement->columnCount() ? [] : $statement->fetch(\PDO::FETCH_ASSOC);

        return false === $result ? [] : $result;
    }

    /**
     * The name of a function or procedure, with its schema if any, checked as it cannot be a parameter.
     *
     * @internal
     */
    public static function identifier(string $name): string
    {
        return 1 === preg_match('/^[a-z_][\w$]*(\.[a-z_][\w$]*)?$/i', $name) ? $name : throw new InvalidArgumentException("\"$name\" is not the name of a function or procedure");
    }

    /**
     * Runs the closure in a transaction: committed when it returns, rolled back when it throws, and the exception is thrown
     * again. A nested call uses a savepoint, rolled back alone. Use it rather than PDO::beginTransaction(), which Eyrie does
     * not see. When MySQL or MariaDB cancel the transaction after a deadlock, it throws a TransactionCancelledException:
     * run the whole closure again.
     *
     * @template T
     *
     * @param \Closure(self): T $work receives this database
     *
     * @return T the return value of the closure
     */
    public function transaction(\Closure $work): mixed
    {
        $pdo = $this->connection();
        $savepoint = $pdo->inTransaction() ? 'eyrie_'.$this->state->depth : null;
        ++$this->state->depth;
        try {
            null === $savepoint ? $pdo->beginTransaction() : $pdo->exec("SAVEPOINT $savepoint");
            $result = $work($this);
            $this->checkTransaction();
            null === $savepoint ? $pdo->commit() : $pdo->exec("RELEASE SAVEPOINT $savepoint");

            return $result;
        } catch (\Throwable $e) {
            try {
                null === $savepoint ? $pdo->rollBack() : $pdo->exec("ROLLBACK TO SAVEPOINT $savepoint");
            } catch (\PDOException) {
                $this->state->suspect = true; // lost connection: the server rolled back, and $e tells why
            }
            throw $e;
        } finally {
            --$this->state->depth;
            $this->state->isCancelled = $this->state->isCancelled && 0 < $this->state->depth;
        }
    }

    private function checkTransaction(): void
    {
        if ($this->state->isCancelled) {
            throw new TransactionCancelledException('The database cancelled the transaction after a deadlock: run it again from its beginning');
        }
    }

    /**
     * Runs raw SQL and returns all its rows: `fetchAll('SELECT id, name FROM users WHERE age > ?', [18])`. Each row is a
     * list of its column values, in the order of the SELECT, as PDO returns them. Filters and tenants are not applied.
     *
     * @param string      $sql    the statement, with `?` for each parameter
     * @param list<mixed> $params the values of the parameters: scalars and null, an enum (its value), a value object (its
     *                            stored value), or a date, sent as an instant with its time zone on PostgreSQL and in UTC
     *                            on MySQL, MariaDB and SQLite: format it yourself for a DATE or zoneless column
     *
     * @return list<list<int|float|string|bool|null>>
     */
    public function fetchAll(string $sql, array $params): array
    {
        /** @var list<list<int|float|string|bool|null>> PDO only returns scalars and null */
        $rows = $this->run($sql, $this->values($params))->fetchAll(\PDO::FETCH_NUM);

        return $rows;
    }

    /**
     * Runs raw SQL and returns its rows one by one, as fetchAll() does. PHP does not copy them into an array, but PostgreSQL
     * sends the whole result to PDO before the first row: a foreach on a query reads large results by batches instead.
     *
     * @param string      $sql    the statement, with `?` for each parameter
     * @param list<mixed> $params the values of the parameters, converted as for fetchAll()
     *
     * @return \Generator<int, list<int|float|string|bool|null>>
     */
    public function iterate(string $sql, array $params): \Generator
    {
        $statement = $this->run($sql, $this->values($params));
        while (false !== $row = $statement->fetch(\PDO::FETCH_NUM)) {
            /** @var list<int|float|string|bool|null> $values PDO only returns scalars and null */
            $values = $row;
            yield $values;
        }
    }

    /**
     * The rows by batches, from a cursor: the result stays on the server, where iterate() receives it entirely.
     *
     * @internal
     *
     * @param list<mixed> $params
     *
     * @return \Generator<int, non-empty-list<list<int|float|string|bool|null>>>
     */
    public function batches(string $sql, array $params, int $size): \Generator
    {
        if ($this->dialect->streams()) {
            $rows = [];
            foreach ($this->iterate($sql, $params) as $row) {
                $rows[] = $row;
                if (\count($rows) === $size) {
                    yield $rows;
                    $rows = [];
                }
            }
            if ([] !== $rows) {
                yield $rows;
            }

            return;
        }
        $cursor = 'eyrie_cursor_'.++$this->state->cursors;
        // outside of a transaction, the server keeps the result until CLOSE
        $hold = !$this->connection()->inTransaction();
        $this->run("DECLARE $cursor NO SCROLL CURSOR ".($hold ? 'WITH HOLD ' : '')."FOR $sql", $params);
        try {
            do {
                $rows = $this->fetchAll("FETCH $size FROM $cursor", []);
                if ([] !== $rows) {
                    yield $rows;
                }
            } while (\count($rows) === $size);
        } finally {
            // the other cursors end with their transaction, which may be over when the loop stops early
            if ($hold) {
                try {
                    $this->execute("CLOSE $cursor", []);
                } catch (\PDOException) {
                }
            }
        }
    }

    /**
     * Runs a raw statement that returns no rows: `execute('UPDATE users SET active = ? WHERE id = ?', [false, 7])`.
     *
     * @param string      $sql    the statement, with `?` for each parameter
     * @param list<mixed> $params the values of the parameters, converted as for fetchAll()
     *
     * @return int number of affected rows; MySQL and MariaDB count the changed rows only, unless the connection was opened
     *             with ATTR_FOUND_ROWS, as the bridges do
     */
    public function execute(string $sql, array $params): int
    {
        $statement = $this->run($sql, $this->values($params));
        $count = $statement->rowCount();
        if ($this->dialect instanceof Mysql) {
            while ($statement->nextRowset()) { // a procedure may fail after its first result
            }
        }

        return $count;
    }

    /**
     * The objects of raw SQL parameters converted as in the queries: dates, enums and value objects.
     *
     * @param list<mixed> $params
     *
     * @return list<mixed>
     */
    private function values(array $params): array
    {
        return array_map(fn (mixed $value) => \is_object($value) ? $this->dialect->value($value) : $value, $params);
    }

    /** @param list<mixed> $params */
    private function run(string $sql, array $params): \PDOStatement
    {
        $this->checkTransaction();
        $pdo = $this->connection();
        // PostgreSQL: send the query and its parameters in one round trip (PQexecParams) instead of preparing it first
        $this->statementOptions ??= 'pgsql' === $this->dialect->driver() ? [\Pdo\Pgsql::ATTR_DISABLE_PREPARES => true] : [];
        $sql = $this->dialect->statement($sql, $params);
        $statement = $pdo->prepare($sql, $this->statementOptions);
        foreach ($params as $i => $value) {
            if (\is_float($value) && (float) (string) $value !== $value) {
                $value = var_export($value, true); // PDO would keep 14 digits
            }
            $statement->bindValue($i + 1, $value, match (true) {
                \is_int($value) => \PDO::PARAM_INT,
                \is_bool($value) => \PDO::PARAM_BOOL,
                null === $value => \PDO::PARAM_NULL,
                \is_string($value), \is_float($value), $value instanceof \Stringable => \PDO::PARAM_STR,
                // PDO would write the word "Array"
                default => throw new InvalidArgumentException(\sprintf('A value of type %s cannot be sent to the database', get_debug_type($value))),
            });
        }
        $start = hrtime(true);
        try {
            $statement->execute();
        } catch (\PDOException $e) {
            $this->state->suspect = true;
            // MySQL and MariaDB roll back the whole transaction after a deadlock, or the statement when there is none
            $deadlock = '40001' === $e->getCode() && $this->dialect instanceof Mysql;
            $this->state->isCancelled = 0 < $this->state->depth && $deadlock;
            throw match (true) {
                $deadlock => new TransactionCancelledException('The database cancelled the transaction after a deadlock: run it again from its beginning', $e),
                $this->dialect->lockNotAvailable($e, $sql) => new LockNotAvailableException($e),
                default => $e,
            };
        }
        $this->logger?->log($sql, $params, (hrtime(true) - $start) / 1e6);

        return $statement;
    }

    private function open(): \PDO
    {
        $connect = $this->connect ?? throw new LogicException('The connection was given to the constructor');
        $pdo = $connect();
        $driver = self::driver($pdo);
        if ($this->dialect->driver() !== $driver) {
            throw new LogicException(\sprintf("The connection uses the driver %s: give it to the constructor, new Database(..., driver: '%1\$s'). In Symfony or Laravel, use a URL of this database, such as mariadb:// or ?serverVersion=11.8-MariaDB", \is_string($driver) ? $driver : '?'));
        }
        try {
            $this->dialect->connect($pdo, opened: true);
        } catch (\PDOException) { // a persistent connection may be lost
            $pdo = $connect();
            $this->dialect->connect($pdo, opened: true);
        }
        $this->state->lastUsed = microtime(true);

        return $pdo;
    }

    /**
     * The connection, opened again when it was lost since the last statement: a worker outlives the restarts and the
     * timeouts of the database. No statement is run twice, and a transaction never continues on another connection.
     */
    private function connection(): \PDO
    {
        $pdo = $this->pdo; // opened now if it was not: it has just been used then
        // inTransaction() is also true once PDO knows that the connection is lost: hence $suspect first
        if (null !== $this->connect && 0 === $this->state->depth
            && ($this->state->suspect || (microtime(true) - $this->state->lastUsed > self::IDLE && !$pdo->inTransaction()))) {
            try {
                $pdo->query('SELECT 1');
            } catch (\PDOException $e) {
                if ('25P02' !== $e->getCode()) { // in_failed_sql_transaction: the connection is alive
                    $this->state->pdo = $this->open();
                }
            }
            $this->state->suspect = false;
        }
        $this->state->lastUsed = microtime(true);

        return $this->pdo;
    }
}
