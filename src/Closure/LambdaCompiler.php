<?php

declare(strict_types=1);

namespace Eyrie\Closure;

use Eyrie\Mapping\Metadata;
use Eyrie\Sql\SqlTranslator;

/**
 * Closure -> compiled SQL, with two cache levels:
 *  - memory: lives as long as the process (one request on FPM, the whole worker life in FrankenPHP worker mode).
 *    Bounded by the number of lambdas in the source code, so no leak in worker mode.
 *  - PHP files: shared between processes and kept in shared memory by opcache (FPM, FrankenPHP classic mode).
 *
 * The key is the location of the lambda in the source code: nothing is parsed on the hot path.
 */
final class LambdaCompiler
{
    /** @var array<string, array<string, mixed>> */
    private array $memory = [];
    /** @var array{memory: int, file: int, compiled: int} */
    public array $stats = ['memory' => 0, 'file' => 0, 'compiled' => 0];

    public function __construct(
        private readonly string $cacheDir,
        /** In development: compiles again when the source file changed. Disable in production (clear the cache on deployment). */
        private readonly bool $autoReload = true,
    ) {}

    /**
     * @param 'where'|'order'|'select' $purpose
     * @param class-string $class
     * @return array{0: array<string, mixed>, 1: list<mixed>} compiled artifact, captured values
     */
    public function compile(\Closure $closure, string $purpose, string $class): array
    {
        $r = new \ReflectionFunction($closure);
        $used = $r->getClosureUsedVariables();
        $file = (string) $r->getFileName();
        $key = $file . ':' . $r->getStartLine() . ':' . $r->getEndLine() . ':' . $purpose . ':' . $class
            . ':' . implode(',', array_map(static fn($p) => $p->name, $r->getParameters()))
            . ':' . implode(',', array_keys($used));

        if (isset($this->memory[$key])) {
            $this->stats['memory']++;
            $artifact = $this->memory[$key];
        } else {
            $artifact = $this->memory[$key] = $this->load($key, $r, $purpose, $class);
        }

        $extract = $artifact['bind']
            ? \Closure::bind($artifact['extract'], $r->getClosureThis(), $r->getClosureScopeClass()?->name ?? 'static')
            : $artifact['extract'];

        return [$artifact, $extract($used)];
    }

    /** @return array<string, mixed> */
    private function load(string $key, \ReflectionFunction $r, string $purpose, string $class): array
    {
        $path = $this->cacheDir . '/' . hash('xxh128', $key) . '.php';
        $mtime = $this->autoReload ? filemtime((string) $r->getFileName()) : 0;

        if (is_file($path)) {
            $artifact = require $path;
            if (!$this->autoReload || $artifact['mtime'] === $mtime) {
                $this->stats['file']++;
                return $artifact;
            }
        }

        $this->stats['compiled']++;
        $this->write($path, $this->translate($r, $purpose, $class), $mtime, $r);
        return require $path;
    }

    /** @return array{lambda: ParsedLambda, sql: array<string, mixed>} */
    private function translate(\ReflectionFunction $r, string $purpose, string $class): array
    {
        // parser not kept: in worker mode, its file ASTs would stay in memory for nothing
        $lambda = new LambdaParser()->parse($r, $purpose);
        $translator = new SqlTranslator(Metadata::for($class));
        $sql = $purpose === 'select' ? $translator->select($lambda->body) : ['parts' => $translator->expression($lambda->body)];

        return ['lambda' => $lambda, 'sql' => $sql];
    }

    /** @param array{lambda: ParsedLambda, sql: array<string, mixed>} $compiled */
    private function write(string $path, array $compiled, int|false $mtime, \ReflectionFunction $r): void
    {
        $lambda = $compiled['lambda'];
        $code = sprintf(
            "<?php\n// %s:%d\nreturn %s + [\n    'mtime' => %s,\n    'bind' => %s,\n    'extract' => function (array \$__v): array {\n        return [%s];\n    },\n];\n",
            $r->getFileName(),
            $r->getStartLine(),
            var_export($compiled['sql'], true),
            var_export($mtime, true),
            var_export($lambda->needsBind, true),
            implode(', ', $lambda->slots),
        );

        if (!is_dir($this->cacheDir)) {
            @mkdir($this->cacheDir, 0o775, true);
        }
        // atomic write: several FPM workers can compile the same lambda at the same time
        $tmp = tempnam($this->cacheDir, 'tmp');
        file_put_contents($tmp, $code);
        chmod($tmp, 0o664);
        rename($tmp, $path);
        if (\function_exists('opcache_invalidate')) {
            opcache_invalidate($path, true);
        }
    }
}
