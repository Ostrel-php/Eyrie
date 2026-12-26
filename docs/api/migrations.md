---
title: "Migrations"
description: "Generating, running and checking the SQL migrations from PHP."
---

<!-- Generated from the docblocks by `make docs-api`: edit the code, not this page. -->

The commands `eyrie:migrations:*` and `eyrie:schema:check`, and `vendor/bin/eyrie`, call this class. An application can call it too, such as in a deployment script.

## Migrations

```php
final class Eyrie\Schema\Migrations
```

SQL migrations generated from the entities: one file each, reviewed and committed with the code, run in the order
of their names.

### Constructor

```php
public function __construct(\Eyrie\Database $db, string $directory, array $paths, array $ignoredTables = [], array $ignoredColumns = [], ?string $functions = null, array $ignoredFunctions = [])
```

The migrations of a database: `new Migrations($db, __DIR__.'/migrations', [__DIR__.'/src/Entity'])`. The `eyrie.php`
file of `vendor/bin/eyrie` returns one, and the bundle of Symfony and the provider of Laravel build it from their
configuration.

| Parameter | Type | Default | Description |
|---|---|---|---|
| `$db` | `Database` |  | the database to migrate |
| `$directory` | `string` |  | where the migrations are written, created when missing |
| `$paths` | `list<string>` |  | files or directories holding the entities |
| `$ignoredTables` | `list<string>` | `[]` | tables that are never compared, even with an entity: names or patterns, such as `messenger_*` |
| `$ignoredColumns` | `list<string>` | `[]` | columns that are never compared, even with a property: `table.column`, or a pattern such as `*.legacy_*` |
| `$functions` | `string\|null` | `null` | directory of the functions and procedures, one for each `.sql` file |
| `$ignoredFunctions` | `list<string>` | `[]` | functions and triggers whose removal is never proposed: names or patterns |

**Throws** `InvalidArgumentException`: when an ignored column is not written `table.column`

### generate()

```php
public function generate(string $name = 'migration', bool $detectRemovedEntities = false): ?string
```

Writes the migration from the database to the entities, as a file named after the time and the given name. It is a
draft: review it, as what may lose data, such as a column without a property, is written as a comment.

A table created by a generated migration is known to have lost its entity when none uses it any more.

| Parameter | Type | Default | Description |
|---|---|---|---|
| `$name` | `string` | `'migration'` | the end of the file name: `create_users` gives `20261224103000_create_users.sql` |
| `$detectRemovedEntities` | `bool` | `false` | also reports the tables that Eyrie did not create, from every table of the database |

**Returns** `string|null`: path of the file, null when the database matches the entities

**Throws** `MigrationException`: when a migration is not run or was changed, as the database must be up to date to be compared, when no entity is found, or when the file cannot be written

**Throws** `\PDOException`: when the database cannot be read

### run()

```php
public function run(?\Closure $onRun = null): array
```

Runs the pending migrations in the order of their names, each one in a transaction, and records them in the table
`eyrie_migrations`. Stops at the first failure. Several processes may call it at once: one runs the migrations, the
others wait.

| Parameter | Type | Default | Description |
|---|---|---|---|
| `$onRun` | `(\Closure(string): void)\|null` | `null` | called with the name of each migration once it was run |

**Returns** `list<string>`: names of the migrations that were run

**Throws** `MigrationException`: when a migration was changed after it was run

**Throws** `\PDOException`: when a statement of a migration fails: the migration is rolled back, except on MySQL, where status() tells `failed`

### status()

```php
public function status(): array
```

The migrations by name, in order, with their state. `run`: recorded as run. `pending`: not run yet. `changed`: the
file is not the one that was run, restore it. `missing`: it was run and has no file, such as a migration of another
branch.

`failed`, on MySQL: the statements before the one that failed are kept, and run() continues from it.

**Returns** `array<string, 'run'|'pending'|'changed'|'missing'|'failed'>`

### warnings()

```php
public function warnings(): array
```

The mapping choices to review, such as a unique key without the tenant of its entity.

**Returns** `list<string>`

### check()

```php
public function check(bool $detectRemovedEntities = false): array
```

What the database lacks for the entities to work, as SQL statements: empty when it matches. A column without a
property is not reported, nor a comment that is missing, unlike in generate().

| Parameter | Type | Default | Description |
|---|---|---|---|
| `$detectRemovedEntities` | `bool` | `false` | also reports every table without an entity |

**Returns** `list<string>`
