<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

return [
    // PostgreSQL URL, such as "postgresql://user:password@host:5432/database". When empty, Eyrie uses the
    // database connection named below, from config/database.php.
    'url' => env('EYRIE_DATABASE_URL'),
    'connection' => env('EYRIE_CONNECTION'),

    // Directories or files holding the queries, translated into the cache by php artisan eyrie:warm (and optimize).
    'paths' => [app_path()],

    // Compiled query closures.
    'cache_path' => storage_path('framework/cache/eyrie'),
];
