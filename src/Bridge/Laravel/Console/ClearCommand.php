<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Bridge\Laravel\Console;

use Illuminate\Console\Command;
use Illuminate\Contracts\Config\Repository;

/**
 * Removes the compiled query closures.
 *
 * @internal
 */
final class ClearCommand extends Command
{
    protected $signature = 'eyrie:clear';
    protected $description = 'Remove the Eyrie query cache';

    public function handle(Repository $config): int
    {
        $cachePath = $config->get('eyrie.cache_path');
        if (\is_string($cachePath)) {
            array_map(unlink(...), glob($cachePath.'/*.php') ?: []);
        }
        $this->components->info('Eyrie query cache cleared.');

        return self::SUCCESS;
    }
}
