<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Bridge\Laravel\Console;

use Eyrie\Bridge\Laravel\EyrieServiceProvider;
use Eyrie\Closure\LambdaCompiler;
use Eyrie\Closure\Warmer;
use Eyrie\Database;
use Eyrie\Document\Mongo\MongoLanguage;
use Eyrie\Exception\InvalidArgumentException;
use Eyrie\Sql\SqlLanguage;
use Illuminate\Console\Command;
use Illuminate\Contracts\Config\Repository;

/**
 * Translates the query closures into the cache, and reports those that cannot be translated.
 *
 * @internal
 */
final class WarmCommand extends Command
{
    protected $signature = 'eyrie:warm';
    protected $description = 'Translate the Eyrie query closures into the cache';

    public function handle(Repository $config): int
    {
        $paths = $config->get('eyrie.paths');
        $cachePath = $config->get('eyrie.cache_path');
        if (!\is_array($paths) || !\is_string($cachePath)) {
            throw new InvalidArgumentException('The configuration eyrie.paths must be an array and eyrie.cache_path a string');
        }
        $result = new Warmer(new LambdaCompiler(new SqlLanguage(Database::dialect(EyrieServiceProvider::driver($config))), $cachePath, $debug = (bool) $config->get('app.debug')), new LambdaCompiler(new MongoLanguage(), $cachePath, $debug))
            ->warm(array_values(array_filter($paths, static fn (mixed $path) => \is_string($path) && file_exists($path))));

        foreach ($result['errors'] as $error) {
            $this->components->error($error);
        }
        if ([] !== $result['errors']) {
            return self::FAILURE;
        }
        $this->components->info(\sprintf('%d query closure(s) translated.', $result['compiled']));

        return self::SUCCESS;
    }
}
