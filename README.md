<h1 align="center">
  <picture>
    <source media="(prefers-color-scheme: dark)" srcset="docs/assets/logo-dark.svg">
    <img src="docs/assets/logo.svg" alt="Eyrie" width="448">
  </picture>
</h1>

<p align="center">
  <a href="https://github.com/Ostrel-php/Eyrie/actions/workflows/ci.yaml"><img src="https://github.com/Ostrel-php/Eyrie/actions/workflows/ci.yaml/badge.svg?branch=main" alt="CI"></a>
  <a href="https://ostrel-php.github.io/Eyrie/coverage/"><img src="https://img.shields.io/endpoint?url=https%3A%2F%2Fostrel-php.github.io%2FEyrie%2Fcoverage.json" alt="Code coverage"></a>
  <a href="https://packagist.org/packages/ostrel-php/eyrie"><img src="https://img.shields.io/packagist/v/ostrel-php/eyrie" alt="Packagist version"></a>
  <img src="https://img.shields.io/badge/PHP-8.4%20%7C%208.5%20%7C%208.6-777bb4" alt="PHP 8.4, 8.5, 8.6">
  <img src="https://img.shields.io/badge/databases-PostgreSQL%20%7C%20MySQL%20%7C%20MariaDB%20%7C%20SQLite-336791" alt="PostgreSQL, MySQL, MariaDB, SQLite">
  <img src="https://img.shields.io/badge/PHPStan-level%20max-brightgreen" alt="PHPStan level max">
  <a href="LICENSE"><img src="https://img.shields.io/packagist/l/ostrel-php/eyrie" alt="License"></a>
  <a href="https://ostrel-php.github.io/Eyrie/"><img src="https://img.shields.io/badge/docs-ostrel--php.github.io%2FEyrie-ff8a42" alt="Documentation"></a>
</p>

**English** | [Français][fr] | [Español][es] | [Italiano][it] | [Deutsch][de] | [Português (Brasil)][pt-br]

Eyrie is an ORM for PHP in the spirit of LINQ to Entities: queries are plain PHP closures, checked by your IDE and static analysis, and translated to SQL. It is part of the [Ostrel][ostrel] ecosystem.

> **Status:** Eyrie follows Semantic Versioning since 1.0: a minor or patch version does not break the public API. Coming from 0.12? Read [UPGRADE-1.0.md](UPGRADE-1.0.md).

## Why Eyrie?

- **Queries are PHP:** no DQL strings. `fn(User $u) => $u->age >= $min` is autocompleted, refactorable and type-checked.
- **Documents too:** the same closures query [MongoDB][documents], with embedded objects and lists (experimental).
- **Fast by default:** each closure is translated once, then served from memory (worker mode) or from an opcache-backed file cache (php-fpm).
- **Explicit failures:** an expression that cannot be translated throws an `UntranslatableExpression` with its file and line, the first time the query runs or when the cache is warmed up. The PHPStan rule, and the `eyrie:lint` command of the Symfony bundle, report it before the code runs. Nothing is silently evaluated in memory.
- **PHP semantics kept:** `$u->nickname !== 'ada'` also matches `NULL` nicknames, as it does in PHP.
- **Your entities are the schema:** SQL migrations generated from them, and a check of the database for CI. No other tool is needed.
- **Runtime agnostic:** runs on [FrankenPHP][frankenphp] (including worker mode) and on php-fpm + nginx.
- **Ready for your framework:** a Symfony bundle, a Laravel service provider and an [Ostrel][ostrel] bridge, all optional.

## A glimpse

```php
$users = $db->from(User::class)
    ->where(fn(User $u) => $u->age >= $min && str_starts_with($u->email, $prefix))
    ->orderByDescending(fn(User $u) => $u->createdAt)
    ->select(fn(User $u) => new UserSummary($u->id, label: $u->firstName . ' ' . $u->lastName))
    ->take(20)
    ->toList();
```

`$min`, `$prefix` and the `UserSummary` class are your own values and class: the [getting started guide][getting-started] builds a complete example, from the entity to the first query.

On PHP 8.5 and later, the pipe operator works inside queries too:

```php
->where(fn(User $u) => ($u->email |> trim(...) |> strtolower(...)) === $email)
```

## Requirements

- PHP 8.4.28 or higher on the 8.4 branch, 8.5.13 or higher on the 8.5 branch, or PHP 8.6
- PostgreSQL with the `pdo_pgsql` extension, [MySQL][mysql] 8.4 or MariaDB 10.11 with `pdo_mysql`, or [SQLite][sqlite] 3.40 with `pdo_sqlite`
- For the documents: MongoDB 8.0 with the `mongodb` extension
- The `mbstring` extension
- Optional: Symfony 8.2, Laravel 13 or Ostrel 1.0

## Installation

```bash
composer require ostrel-php/eyrie
```

In a Symfony application, declare the [Eyrie recipe repository][recipes] first: Flex then registers the bundle and creates its configuration. Laravel discovers the service provider. The [documentation site][site] has a guide for each.

## Development

Everything runs in Docker. `PHP_VERSION` selects the PHP version (default: 8.4).

```bash
make install
make up                     # RUNTIME=fpm (default), frankenphp or frankenphp-worker
make test
make smoke
PHP_VERSION=8.6 make up test
docker compose run --rm php php bench/compile.php
make help                   # every target
```

To propose a change, read [CONTRIBUTING.md](CONTRIBUTING.md). To report a vulnerability, read [SECURITY.md](SECURITY.md).

## Documentation

The guides are on the [documentation site][site]. The design documents are in English:

- [Roadmap][roadmap]
- [Benchmark against Doctrine][benchmark]
- [Architecture Decision Records][adr]

## License

Eyrie is released under the [Mozilla Public License 2.0][license] (MPL-2.0).

[fr]: docs/fr/README.md
[es]: docs/es/README.md
[it]: docs/it/README.md
[de]: docs/de/README.md
[pt-br]: docs/pt-br/README.md
[ostrel]: https://github.com/Ostrel-php/ostrel
[frankenphp]: https://frankenphp.dev/
[site]: https://ostrel-php.github.io/Eyrie/
[getting-started]: https://ostrel-php.github.io/Eyrie/getting-started/
[documents]: https://ostrel-php.github.io/Eyrie/guides/documents/
[mysql]: https://ostrel-php.github.io/Eyrie/guides/mysql/
[sqlite]: https://ostrel-php.github.io/Eyrie/guides/sqlite/
[recipes]: https://github.com/Ostrel-php/eyrie-recipes
[roadmap]: docs/roadmap.md
[adr]: docs/adr/
[benchmark]: docs/benchmark.md
[changelog]: CHANGELOG.md
[license]: LICENSE
