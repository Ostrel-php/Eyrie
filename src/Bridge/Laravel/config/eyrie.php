<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

return [
    // Connection URL, such as "postgresql://user:password@host:5432/database", "mysql://user:password@host:3306/database",
    // "mariadb://..." or "sqlite:///:memory:". When empty, Eyrie uses the database connection named below, from config/database.php.
    'url' => env('EYRIE_DATABASE_URL'),
    'connection' => env('EYRIE_CONNECTION'),

    // Keep the connection of a php-fpm process for its next requests: PostgreSQL then holds one for each process.
    'persistent' => env('EYRIE_PERSISTENT', false),

    // Directories or files holding the entities, and the queries translated into the cache by php artisan eyrie:warm (and optimize).
    'paths' => [app_path()],

    // Compiled query closures.
    'cache_path' => storage_path('framework/cache/eyrie'),

    // SQL migrations, written and run by the php artisan eyrie:migrations commands.
    'migrations' => database_path('eyrie'),

    // Tables left alone by the migrations and the schema check: names or patterns, such as 'telescope_*'.
    'ignored_tables' => [],

    // Columns left alone in the same way: 'table.column', or patterns such as '*.legacy_*'.
    'ignored_columns' => [],

    // Functions and procedures of the database, one for each .sql file, and the ones whose removal is never proposed.
    'functions' => database_path('functions'),
    'ignored_functions' => [],
];
