<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie;

use Eyrie\Closure\LambdaCompiler;

/**
 * Entry point. Holds no state tied to an HTTP request: can be created once per worker.
 */
final class Database
{
    public readonly LambdaCompiler $compiler;

    public function __construct(
        public readonly \PDO $pdo,
        string $cacheDir,
        bool $autoReload = true,
    ) {
        $this->compiler = new LambdaCompiler($cacheDir, $autoReload);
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
     * @param list<mixed> $params
     *
     * @return list<list<int|float|string|bool|null>>
     */
    public function fetchAll(string $sql, array $params): array
    {
        $statement = $this->pdo->prepare($sql);
        foreach ($params as $i => $value) {
            $statement->bindValue($i + 1, $value, match (true) {
                \is_int($value) => \PDO::PARAM_INT,
                \is_bool($value) => \PDO::PARAM_BOOL,
                null === $value => \PDO::PARAM_NULL,
                default => \PDO::PARAM_STR,
            });
        }
        $statement->execute();

        /** @var list<list<int|float|string|bool|null>> PDO only returns scalars and null */
        $rows = $statement->fetchAll(\PDO::FETCH_NUM);

        return $rows;
    }
}
