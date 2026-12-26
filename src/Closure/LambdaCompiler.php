<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Closure;

use Eyrie\Database;
use Eyrie\Exception\LogicException;
use Eyrie\Exception\RuntimeException;
use Eyrie\Exception\UntranslatableExpression;
use Eyrie\Expression\ArrayLiteral;
use Eyrie\Expression\Call;
use Eyrie\Expression\Lambda;
use Eyrie\Expression\Member;
use Eyrie\Mapping\Metadata;
use Eyrie\Query;
use Eyrie\Sql\Dialect;
use Eyrie\Sql\Postgres;
use Eyrie\Sql\SqlTranslator;

/**
 * Closure -> compiled SQL, with two cache levels:
 *  - memory: lives as long as the process (one request on FPM, the whole worker life in FrankenPHP worker mode).
 *    Bounded by the number of lambdas in the source code, so no leak in worker mode.
 *  - PHP files: shared between processes and kept in shared memory by opcache (FPM, FrankenPHP classic mode).
 *
 * The key is the location of the lambda in the source code: nothing is parsed on the hot path.
 *
 * @phpstan-import-type Parts from SqlTranslator
 * @phpstan-import-type Plan from SqlTranslator
 *
 * @phpstan-type Results array<int|string, array{sql: string, type: ?string}>
 * @phpstan-type Purpose 'where'|'filter'|'order'|'select'|'include'|'update'|'group'
 * @phpstan-type Compiled array{parts: Parts, plan?: Plan, joins: list<string>, entities?: list<class-string>, inner?: list<class-string>, joined?: array<string, class-string>, paths?: list<list<string>>, filters?: array<int, array{parts: Parts, joins: list<string>, joined: array<string, class-string>, required: list<string>}>, required?: list<string>, nullable?: bool, chain?: int<2, max>}
 * @phpstan-type Artifact array{parts: Parts, plan?: Plan, joins: list<string>, entities?: list<class-string>, inner?: list<class-string>, joined?: array<string, class-string>, paths?: list<list<string>>, filters?: array<int, array{parts: Parts, joins: list<string>, joined: array<string, class-string>, required: list<string>}>, required?: list<string>, nullable?: bool, chain?: int<2, max>, mtime: int|false, bind: bool, queries: bool, extract: \Closure(array<string, mixed>): list<mixed>}
 *
 * @internal
 */
final class LambdaCompiler
{
    /** Version of the compiled artifacts: change it when their content changes, so that older caches are not read. */
    private const int FORMAT = 25;

    /** @var array<string, Artifact> */
    private array $memory = [];
    /** One cache directory can serve several databases. */
    private readonly string $suffix;
    /** @var array{memory: int, file: int, compiled: int} */
    public array $stats = ['memory' => 0, 'file' => 0, 'compiled' => 0];

    public function __construct(
        /** null: nothing is written, to check the closures without running them */
        private readonly ?string $cacheDir,
        /** In development: compiles again when the source file changed. Disable in production (clear the cache on deployment). */
        private readonly bool $autoReload = true,
        private readonly Dialect $dialect = new Postgres(),
    ) {
        $this->suffix = '|'.$dialect->driver();
    }

    /**
     * @param Purpose      $purpose
     * @param class-string $class
     * @param Results|null $results  what the closure receives after groupBy(), instead of the entity
     * @param array<mixed> $siblings what the query received for the same purpose, in order: it tells apart the closures of one line
     * @param string       $alias    the alias of the entity: the one of a join or a subquery for the condition of a filter
     *
     * @return array{0: Artifact, 1: list<mixed>} compiled artifact, captured values
     */
    public function compile(\Closure $closure, string $purpose, string $class, ?array $results = null, array $siblings = [], string $alias = 't0'): array
    {
        $r = new \ReflectionFunction($closure);
        /** @var array<string, mixed> $used */
        $used = $r->getClosureUsedVariables();
        $source = LambdaSource::of($r);
        $artifact = $this->artifact($source, $purpose, $class, $results, $alias);
        if (isset($artifact['chain'])) {
            $artifact = $this->artifact($source->at(self::rank($closure, $source, $siblings, $artifact['chain'])), $purpose, $class, $results, $alias);
        }

        $extract = $artifact['bind']
            ? \Closure::bind($artifact['extract'], $r->getClosureThis(), $r->getClosureScopeClass()->name ?? 'static')
            : $artifact['extract'];
        /** @var list<mixed> $values the generated extractor returns one value per slot */
        $values = ($extract ?? throw new LogicException('The value extractor cannot be bound to the closure scope'))($used);
        if ($artifact['queries']) {
            array_walk_recursive($values, function (mixed &$value): void {
                if ($value instanceof Query && $value->compiler() !== $this) {
                    $value = $value->toList(); // another database: its list is sent
                } elseif ($value instanceof Database && $value->compiler !== $this) {
                    throw new LogicException('A query that depends on the entity must read the same database');
                }
            });
        }

        return [$artifact, $values];
    }

    /**
     * The PHP type of an aggregated value: null when it stays as the database returns it.
     *
     * @param array{plan?: Plan, ...} $artifact
     */
    public static function valueType(array $artifact): ?string
    {
        $value = $artifact['plan']['args'][0] ?? null;

        return match ($value[0] ?? null) {
            'c' => $value[2],
            'o' => throw new UntranslatableExpression('A value object of several columns cannot be aggregated: use one of its properties'),
            default => null,
        };
    }

    /**
     * The position of a closure among the ones of its chain of calls.
     *
     * @param array<mixed> $siblings
     */
    private static function rank(\Closure $closure, LambdaSource $source, array $siblings, int $count): int
    {
        $key = $source->key('', self::class, 0);
        $same = array_values(array_filter($siblings, static fn (mixed $sibling) => $sibling instanceof \Closure && LambdaSource::of(new \ReflectionFunction($sibling))->key('', self::class, 0) === $key));
        $rank = array_search($closure, $same, true);

        // another number of closures: the chain was run several times, or is not the one of this query
        return $count === \count($same) && false !== $rank ? $rank : throw LambdaParser::ambiguous($source, $count);
    }

    /**
     * Translates a lambda found in the source code into the cache, before it runs: see Warmer.
     *
     * @param Purpose                                $purpose
     * @param class-string                           $class
     * @param array{LambdaSource, LambdaSource}|null $grouping the closures of its groupBy(), or of the one before it
     * @param bool                                   $single   whether it gives the value of an aggregate
     */
    public function warm(LambdaSource $source, string $purpose, string $class, ?array $grouping = null, bool $single = false): void
    {
        $results = null;
        if (null !== $grouping) {
            $grouped = SqlTranslator::grouped(
                $this->artifact($grouping[1], 'group', $class)['plan'] ?? throw new LogicException('A projection has a plan'),
                $this->artifact($grouping[0], 'select', $class)['plan'] ?? throw new LogicException('A projection has a plan'),
            );
            $results = 'group' === $purpose ? null : SqlTranslator::results($grouped);
        }
        $artifact = $this->artifact($source, $purpose, $class, $results);
        if ($single) {
            self::valueType($artifact);
        }
        $chain = $artifact['chain'] ?? 0;
        for ($rank = 0; $rank < $chain; ++$rank) {
            $this->artifact($source->at($rank), $purpose, $class, $results);
        }
    }

    /**
     * @param Purpose      $purpose
     * @param class-string $class
     * @param Results|null $results
     *
     * @return Artifact
     */
    private function artifact(LambdaSource $source, string $purpose, string $class, ?array $results = null, string $alias = 't0'): array
    {
        $key = $source->key($purpose, $class, self::FORMAT).$this->suffix.(null === $results ? '' : ':'.hash('xxh128', serialize($results))).('t0' === $alias ? '' : '@'.$alias);
        if (isset($this->memory[$key])) {
            ++$this->stats['memory'];

            return $this->memory[$key];
        }

        return $this->memory[$key] = $this->load($key, $source, $purpose, $class, $results, $alias);
    }

    /**
     * @param Purpose      $purpose
     * @param class-string $class
     * @param Results|null $results
     *
     * @return Artifact
     */
    private function load(string $key, LambdaSource $source, string $purpose, string $class, ?array $results, string $alias): array
    {
        if (null === $this->cacheDir) {
            return $this->translate($source, $purpose, $class, $results, $alias)['sql'] + ['mtime' => false, 'bind' => false, 'queries' => false, 'extract' => static fn (): array => []];
        }
        $path = $this->cacheDir.'/'.hash('xxh128', $key).'.php';
        // false for a closure without a file, such as one of eval() in tinker, which translate() then refuses
        $mtime = $this->autoReload ? (is_file($source->file) ? filemtime($source->file) : false) : 0;

        if (is_file($path)) {
            /** @var Artifact $artifact written by write() */
            $artifact = require $path;
            if (!$this->autoReload || $artifact['mtime'] === $mtime) {
                ++$this->stats['file'];

                return $artifact;
            }
        }

        ++$this->stats['compiled'];
        $this->write($this->cacheDir, $path, $this->translate($source, $purpose, $class, $results, $alias), $mtime, $source);
        /** @var Artifact $artifact written by write() */
        $artifact = require $path;

        return $artifact;
    }

    /**
     * @param Purpose      $purpose
     * @param class-string $class
     * @param Results|null $results
     *
     * @return array{lambda: ParsedLambda, sql: Compiled}
     */
    private function translate(LambdaSource $source, string $purpose, string $class, ?array $results, string $alias): array
    {
        // parser not kept: in worker mode, its file ASTs would stay in memory for nothing
        try {
            $lambda = new LambdaParser()->parse($source, 'filter' === $purpose ? 'where' : $purpose);
        } catch (AmbiguousLambda $e) {
            return ['lambda' => new ParsedLambda(new ArrayLiteral([]), [], false), 'sql' => ['parts' => [], 'joins' => [], 'chain' => $e->count]];
        }
        if ('include' === $purpose) {
            // the relations are resolved by Query, which also loads them
            $paths = $filters = $reached = $inner = [];
            foreach ($lambda->body instanceof ArrayLiteral ? array_values($lambda->body->items) : [] as $i => $item) {
                [$member, $filter] = $item instanceof Call ? $item->args : [$item, null];
                $path = $member instanceof Member ? $member->path : throw new LogicException('include() is parsed into members');
                $paths[] = $path;
                self::checkCollection($class, $path);
                if ($filter instanceof Lambda) {
                    $translator = $this->dialect->translator(Metadata::for(self::collection($class, $path)));
                    $filters[$i] = ['parts' => $translator->predicate($filter->body), 'joins' => $translator->joins(), 'joined' => $translator->joined(), 'required' => $translator->required()];
                    $reached = [...$reached, ...$translator->reached()];
                    $inner = [...$inner, ...$translator->inner()];
                }
            }

            return ['lambda' => $lambda, 'sql' => ['parts' => [], 'joins' => [], 'paths' => $paths, 'filters' => $filters, 'entities' => array_values(array_unique($reached)), 'inner' => array_values(array_unique($inner))]];
        }
        $translator = $this->dialect->translator($results ?? Metadata::for($class), $alias, 'filter' !== $purpose);
        $sql = match ($purpose) {
            'select' => $translator->select($lambda->body),
            'group' => $translator->select($lambda->body),
            'update' => ['parts' => $translator->assignments($lambda->body)],
            'where', 'filter' => ['parts' => $translator->predicate($lambda->body)],
            default => ['parts' => $translator->expression($lambda->body), 'nullable' => $translator->nullable($lambda->body)],
        };

        return ['lambda' => $lambda, 'sql' => $sql + ['joins' => $translator->joins(), 'entities' => $translator->reached(), 'inner' => $translator->inner(), 'joined' => $translator->joined(), 'required' => $translator->required()]];
    }

    /**
     * Reports a wrong order or key of an included collection, before it runs.
     *
     * @param class-string $class
     * @param list<string> $path
     */
    private static function checkCollection(string $class, array $path): void
    {
        foreach ($path as $property) {
            $meta = Metadata::for($class);
            if (!isset($meta->relations[$property])) {
                return; // reported by the query, or the key of an upsert()
            }
            $meta->checkCollection($property);
            $class = $meta->relation($property)['target'];
        }
    }

    /**
     * The entity of a collection, from a path of relations.
     *
     * @param class-string $class
     * @param list<string> $path
     *
     * @return class-string
     */
    private static function collection(string $class, array $path): string
    {
        $kind = '';
        foreach ($path as $property) {
            ['target' => $class, 'kind' => $kind] = Metadata::for($class)->relation($property);
        }

        return \in_array($kind, ['one-to-many', 'many-to-many'], true) ? $class : throw new UntranslatableExpression('array_filter() in include() filters a collection: '.implode('->', $path).' is a single entity');
    }

    /** @param array{lambda: ParsedLambda, sql: Compiled} $compiled */
    private function write(string $cacheDir, string $path, array $compiled, int|false $mtime, LambdaSource $source): void
    {
        $lambda = $compiled['lambda'];
        $code = \sprintf(
            "<?php\n// %s:%d\nreturn %s + [\n    'mtime' => %s,\n    'bind' => %s,\n    'queries' => %s,\n    'extract' => function (array \$__v): array {\n        return [%s];\n    },\n];\n",
            // a comment: the name of a closure rebuilt by laravel/serializable-closure holds its code, new lines included
            preg_replace('/[\r\n]+|\?>/', ' ', $source->file),
            $source->startLine,
            var_export($compiled['sql'], true),
            var_export($mtime, true),
            var_export($lambda->needsBind, true),
            var_export($lambda->hasQueries, true),
            implode(', ', $lambda->slots),
        );

        if (!is_dir($cacheDir)) {
            @mkdir($cacheDir, 0o775, true);
        }
        // atomic write: several FPM workers can compile the same lambda at the same time
        $tmp = tempnam($cacheDir, 'tmp') ?: throw new RuntimeException("Cannot write in the cache directory $cacheDir");
        file_put_contents($tmp, $code);
        chmod($tmp, 0o664);
        rename($tmp, $path);
        if (\function_exists('opcache_invalidate')) {
            opcache_invalidate($path, true);
        }
    }
}
