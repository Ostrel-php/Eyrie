<?php

// Configuration of Eyrie, copied into the application by php artisan vendor:publish --tag=eyrie-config.

declare(strict_types=1);

return [
    // Connection URL, such as "postgresql://user:password@host:5432/database", "mysql://user:password@host:3306/database",
    // "mariadb://..." or "sqlite:///:memory:". When empty, Eyrie uses the database connection named below, from config/database.php.
    'url' => env('EYRIE_DATABASE_URL'),
    'connection' => env('EYRIE_CONNECTION'),

    // Keep the connection of a php-fpm process for its next requests: the database then holds one for each process.
    'persistent' => env('EYRIE_PERSISTENT', false),

    // Experimental: URL of MongoDB for the document mapper, which names the database:
    // "mongodb://user:password@host:27017/database?replicaSet=rs0".
    'documents' => env('EYRIE_DOCUMENTS_URL'),

    // Directories or files holding the entities and the documents, and the queries translated into the cache by php artisan eyrie:warm (and optimize).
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
