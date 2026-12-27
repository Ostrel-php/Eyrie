<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Bridge\Symfony\CacheWarmer;

use Eyrie\Closure\LambdaCompiler;
use Eyrie\Closure\Warmer;
use Eyrie\Database;
use Eyrie\Document\Mongo\MongoLanguage;
use Eyrie\Sql\SqlLanguage;
use Symfony\Component\HttpKernel\CacheWarmer\CacheWarmerInterface;

/**
 * Translates the query closures of the application when the Symfony cache is warmed up.
 *
 * @internal
 */
final readonly class QueryCacheWarmer implements CacheWarmerInterface
{
    /**
     * @param list<string>         $paths
     * @param \Closure(): Database $database
     */
    public function __construct(private array $paths, private bool $debug, private \Closure $database)
    {
    }

    public function isOptional(): bool
    {
        return true;
    }

    /** @return list<string> */
    public function warmUp(string $cacheDir, ?string $buildDir = null): array
    {
        // $cacheDir may be a temporary directory renamed afterwards: the compiled files do not depend on it
        $warmer = new Warmer(new LambdaCompiler(new SqlLanguage(($this->database)()->dialect), $cacheDir.'/eyrie', $this->debug), new LambdaCompiler(new MongoLanguage(), $cacheDir.'/eyrie', $this->debug));
        $warmer->warm(array_filter($this->paths, file_exists(...)));

        return [];
    }
}
