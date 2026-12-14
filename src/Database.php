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

/**
 * Entry point. Holds no state tied to an HTTP request: can be created once per worker.
 */
final class Database
{
    public readonly LambdaCompiler $compiler;
    private readonly Persister $persister;
    private int $savepoints = 0;
    /** @var array<int, bool> options of every statement */
    private readonly array $statementOptions;

    public function __construct(
        public readonly \PDO $pdo,
        string $cacheDir,
        bool $autoReload = true,
        private readonly ?QueryLogger $logger = null,
    ) {
        $this->compiler = new LambdaCompiler($cacheDir, $autoReload);
        $this->persister = new Persister($this);
        // PostgreSQL: send the query and its parameters in one round trip (PQexecParams) instead of preparing it first
        $this->statementOptions = 'pgsql' === $pdo->getAttribute(\PDO::ATTR_DRIVER_NAME) ? [\Pdo\Pgsql::ATTR_DISABLE_PREPARES => true] : [];
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $class
     *
     * @return Query<T, T>
     */
    public function from(string $class): Query
    {
        /** @var Query<T, T> $query without select(), the results are the entities */
        $query = new Query($this, $class);

        return $query;
    }

    /**
     * Translates the query closures of the given files or directories into the cache: run it on deployment.
     *
     * @param iterable<string> $paths
     *
     * @return array{compiled: int, errors: list<string>} errors of the closures that cannot be translated
     */
    public function warm(iterable $paths): array
    {
        return new Warmer($this->compiler)->warm($paths);
    }

    /** Inserts the entities, and assigns the generated primary key to those without one. */
    public function insert(object ...$entities): void
    {
        foreach ($entities as $entity) {
            $this->persister->insert($entity);
        }
    }

    /** Writes every initialized mapped column of the entities, by primary key. */
    public function update(object ...$entities): void
    {
        foreach ($entities as $entity) {
            $this->persister->update($entity);
        }
    }

    public function delete(object ...$entities): void
    {
        foreach ($entities as $entity) {
            $this->persister->delete($entity);
        }
    }

    /** Takes a snapshot of the entities: save() on the result writes the columns changed since. */
    public function track(object ...$entities): Tracker
    {
        $tracker = new Tracker($this->persister);
        $tracker->track(...$entities);

        return $tracker;
    }

    /**
     * Runs the closure in a transaction: committed when it returns, rolled back when it throws. Nested calls use savepoints.
     *
     * @template T
     *
     * @param \Closure(self): T $work
     *
     * @return T
     */
    public function transaction(\Closure $work): mixed
    {
        if (!$this->pdo->inTransaction()) {
            $this->pdo->beginTransaction();
            try {
                $result = $work($this);
                $this->pdo->commit();

                return $result;
            } catch (\Throwable $e) {
                $this->pdo->rollBack();
                throw $e;
            }
        }

        $savepoint = 'eyrie_'.++$this->savepoints;
        $this->pdo->exec("SAVEPOINT $savepoint");
        try {
            $result = $work($this);
            $this->pdo->exec("RELEASE SAVEPOINT $savepoint");

            return $result;
        } catch (\Throwable $e) {
            $this->pdo->exec("ROLLBACK TO SAVEPOINT $savepoint");
            throw $e;
        } finally {
            --$this->savepoints;
        }
    }

    /**
     * @param list<mixed> $params
     *
     * @return list<list<int|float|string|bool|null>>
     */
    public function fetchAll(string $sql, array $params): array
    {
        /** @var list<list<int|float|string|bool|null>> PDO only returns scalars and null */
        $rows = $this->run($sql, $params)->fetchAll(\PDO::FETCH_NUM);

        return $rows;
    }

    /**
     * The rows one by one: the result is not copied into a PHP array before hydration.
     *
     * @param list<mixed> $params
     *
     * @return \Generator<int, list<int|float|string|bool|null>>
     */
    public function iterate(string $sql, array $params): \Generator
    {
        $statement = $this->run($sql, $params);
        while (false !== $row = $statement->fetch(\PDO::FETCH_NUM)) {
            /** @var list<int|float|string|bool|null> $values PDO only returns scalars and null */
            $values = $row;
            yield $values;
        }
    }

    /**
     * Runs a statement that returns no rows.
     *
     * @param list<mixed> $params
     *
     * @return int number of affected rows
     */
    public function execute(string $sql, array $params): int
    {
        return $this->run($sql, $params)->rowCount();
    }

    /** @param list<mixed> $params */
    private function run(string $sql, array $params): \PDOStatement
    {
        $statement = $this->pdo->prepare($sql, $this->statementOptions);
        foreach ($params as $i => $value) {
            $statement->bindValue($i + 1, $value, match (true) {
                \is_int($value) => \PDO::PARAM_INT,
                \is_bool($value) => \PDO::PARAM_BOOL,
                null === $value => \PDO::PARAM_NULL,
                default => \PDO::PARAM_STR,
            });
        }
        if (null === $this->logger) {
            $statement->execute();

            return $statement;
        }
        $start = hrtime(true);
        $statement->execute();
        $this->logger->log($sql, $params, (hrtime(true) - $start) / 1e6);

        return $statement;
    }
}
