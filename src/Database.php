<?php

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
     * @param class-string<T> $class
     * @return Query<T>
     */
    public function from(string $class): Query
    {
        return new Query($this, $class);
    }

    /**
     * @param list<mixed> $params
     * @return list<list<mixed>>
     */
    public function fetchAll(string $sql, array $params): array
    {
        $statement = $this->pdo->prepare($sql);
        foreach ($params as $i => $value) {
            $statement->bindValue($i + 1, $value, match (true) {
                \is_int($value) => \PDO::PARAM_INT,
                \is_bool($value) => \PDO::PARAM_BOOL,
                $value === null => \PDO::PARAM_NULL,
                default => \PDO::PARAM_STR,
            });
        }
        $statement->execute();
        return $statement->fetchAll(\PDO::FETCH_NUM);
    }
}
