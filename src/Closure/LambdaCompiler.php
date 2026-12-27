<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Closure;

use Eyrie\Database;
use Eyrie\Document\DocumentQuery;
use Eyrie\Exception\LogicException;
use Eyrie\Exception\RuntimeException;
use Eyrie\Expression\ArrayLiteral;
use Eyrie\Query;

/**
 * Closure -> its translation to the language of a database, with two cache levels:
 *  - memory: lives as long as the process (one request on FPM, the whole worker life in FrankenPHP worker mode).
 *    Bounded by the number of lambdas in the source code, so no leak in worker mode.
 *  - PHP files: shared between processes and kept in shared memory by opcache (FPM, FrankenPHP classic mode).
 *
 * The key is the location of the lambda in the source code: nothing is parsed on the hot path.
 *
 * @template C of array<string, mixed> see Language
 *
 * @phpstan-import-type Results from Language
 *
 * @phpstan-type Purpose 'where'|'filter'|'order'|'select'|'include'|'update'|'group'
 * @phpstan-type Artifact array{compiled: C|null, chain: int<0, max>, mtime: int|false, bind: bool, queries: bool, extract: \Closure(array<string, mixed>): list<mixed>}
 *
 * @internal
 */
final class LambdaCompiler
{
    /** Version of the compiled artifacts: change it when their content changes, so that older caches are not read. */
    private const int FORMAT = 26;

    /** @var array<string, Artifact> */
    private array $memory = [];
    /** @var array{memory: int, file: int, compiled: int} */
    public array $stats = ['memory' => 0, 'file' => 0, 'compiled' => 0];

    /** One cache directory can serve several databases. */
    private readonly string $suffix;

    /** @param Language<C> $language */
    public function __construct(
        private readonly Language $language,
        /** null: nothing is written, to check the closures without running them */
        private readonly ?string $cacheDir,
        /** In development: compiles again when the source file changed. Disable in production (clear the cache on deployment). */
        private readonly bool $autoReload = true,
    ) {
        $this->suffix = '|'.$language->name();
    }

    /**
     * @param Purpose      $purpose
     * @param class-string $class
     * @param Results|null $results  what the closure receives after groupBy(), instead of the entity
     * @param array<mixed> $siblings what the query received for the same purpose, in order: it tells apart the closures of one line
     * @param string       $alias    the alias of the entity: the one of a join or a subquery for the condition of a filter
     *
     * @return array{0: C, 1: list<mixed>, 2: bool} translation, captured values, whether some are queries
     */
    public function compile(\Closure $closure, string $purpose, string $class, ?array $results = null, array $siblings = [], string $alias = 't0'): array
    {
        $r = new \ReflectionFunction($closure);
        /** @var array<string, mixed> $used */
        $used = $r->getClosureUsedVariables();
        $source = LambdaSource::of($r);
        $artifact = $this->artifact($source, $purpose, $class, $results, $alias);
        if (0 < $artifact['chain']) {
            $artifact = $this->artifact($source->at(self::rank($closure, $source, $siblings, $artifact['chain'])), $purpose, $class, $results, $alias);
        }

        $extract = $artifact['bind']
            ? \Closure::bind($artifact['extract'], $r->getClosureThis(), $r->getClosureScopeClass()->name ?? 'static')
            : $artifact['extract'];
        /** @var list<mixed> $values the generated extractor returns one value per slot */
        $values = ($extract ?? throw new LogicException('The value extractor cannot be bound to the closure scope'))($used);
        if ($artifact['queries']) {
            array_walk_recursive($values, function (mixed &$value): void {
                if (($value instanceof Query || $value instanceof DocumentQuery) && $value->compiler() !== $this) {
                    $value = $value->toList(); // another database: its list is sent
                } elseif ($value instanceof Database && $value->compiler !== $this) {
                    throw new LogicException('A query that depends on the entity must read the same database');
                }
            });
        }

        return [$artifact['compiled'] ?? throw new LogicException('A closure is translated once found'), $values, $artifact['queries']];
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
     * @param LambdaSource|null                      $elements the closure of the elements() before it
     */
    public function warm(LambdaSource $source, string $purpose, string $class, ?array $grouping = null, bool $single = false, ?LambdaSource $elements = null): void
    {
        $results = null;
        if (null !== $elements) {
            $list = $this->artifact($elements, 'select', $class)['compiled'];
            if (null === $list) {
                return;
            }
            $results = $this->language::elements($list);
        }
        if (null !== $grouping) {
            $result = $this->artifact($grouping[1], 'group', $class, $results)['compiled'];
            $key = $this->artifact($grouping[0], 'select', $class, $results)['compiled'];
            if (null === $key || null === $result) {
                return; // several closures that only the query tells apart
            }
            $results = 'group' === $purpose ? $results : $this->language::results($key, $result);
        }
        ['compiled' => $compiled, 'chain' => $chain] = $this->artifact($source, $purpose, $class, $results);
        if ($single && null !== $compiled) {
            $this->language::valueType($compiled);
        }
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
            ['compiled' => $compiled, 'chain' => $chain] = $this->translate($source, $purpose, $class, $results, $alias);

            return ['compiled' => $compiled, 'chain' => $chain, 'mtime' => false, 'bind' => false, 'queries' => false, 'extract' => static fn (): array => []];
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
     * @return array{lambda: ParsedLambda, compiled: C|null, chain: int<0, max>}
     */
    private function translate(LambdaSource $source, string $purpose, string $class, ?array $results, string $alias): array
    {
        // parser not kept: in worker mode, its file ASTs would stay in memory for nothing
        try {
            $lambda = new LambdaParser('mongodb' === $this->language->name() ? 'MongoDB' : 'SQL')->parse($source, 'filter' === $purpose ? 'where' : $purpose, $this->language::hasDocument($results));
        } catch (AmbiguousLambda $e) {
            return ['lambda' => new ParsedLambda(new ArrayLiteral([]), [], false), 'compiled' => null, 'chain' => $e->count];
        }

        return ['lambda' => $lambda, 'compiled' => $this->language->translate($lambda, $purpose, $class, $results, $alias), 'chain' => 0];
    }

    /** @param array{lambda: ParsedLambda, compiled: C|null, chain: int<0, max>} $compiled */
    private function write(string $cacheDir, string $path, array $compiled, int|false $mtime, LambdaSource $source): void
    {
        $lambda = $compiled['lambda'];
        $code = \sprintf(
            "<?php\n// %s:%d\nreturn [\n    'compiled' => %s,\n    'chain' => %d,\n    'mtime' => %s,\n    'bind' => %s,\n    'queries' => %s,\n    'extract' => function (array \$__v): array {\n        return [%s];\n    },\n];\n",
            // a comment: the name of a closure rebuilt by laravel/serializable-closure holds its code, new lines included
            preg_replace('/[\r\n]+|\?>/', ' ', $source->file),
            $source->startLine,
            var_export($compiled['compiled'], true),
            $compiled['chain'],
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
