<h1 align="center">
  <picture>
    <source media="(prefers-color-scheme: dark)" srcset="docs/assets/logo-dark.svg">
    <img src="docs/assets/logo.svg" alt="Eyrie" width="448">
  </picture>
</h1>

**English** | [Français][fr] | [Español][es] | [Italiano][it] | [Deutsch][de] | [Português (Brasil)][pt-br]

Eyrie is an ORM for PHP in the spirit of LINQ to Entities: queries are plain PHP closures, checked by your IDE and static analysis, and translated to SQL. It is part of the [Ostrel][ostrel] ecosystem.

> **Status:** Eyrie is a technical spike. Nothing is released yet and every API may change.

## Why Eyrie?

- **Queries are PHP:** no DQL strings. `fn(User $u) => $u->age >= $min` is autocompleted, refactorable and type-checked.
- **Fast by default:** each closure is translated once, then served from memory (worker mode) or from an opcache-backed file cache (php-fpm).
- **Explicit failures:** an expression that cannot be translated throws at compile time with its file and line. Nothing is silently evaluated in memory.
- **PHP semantics kept:** `$u->nickname !== 'ada'` also matches `NULL` nicknames, as it does in PHP.
- **Runtime agnostic:** runs on [FrankenPHP][frankenphp] (including worker mode) and on php-fpm + nginx.

## A glimpse

```php
$users = $db->from(User::class)
    ->where(fn(User $u) => $u->age >= $min && str_starts_with($u->email, $prefix))
    ->orderByDescending(fn(User $u) => $u->createdAt)
    ->select(fn(User $u) => new UserSummary($u->id, label: $u->firstName . ' ' . $u->lastName))
    ->take(20)
    ->toList();
```

On PHP 8.5 and later, the pipe operator works inside queries too:

```php
->where(fn(User $u) => ($u->email |> trim(...) |> strtolower(...)) === $email)
```

## Requirements

- PHP 8.4.28 or higher on the 8.4 branch, 8.5.13 or higher on the 8.5 branch, or PHP 8.6
- PostgreSQL (other databases will follow)

## Development

Everything runs in Docker. `PHP_VERSION` selects the PHP version (default: 8.4).

```bash
docker compose run --rm php composer install
docker compose run --rm php vendor/bin/phpunit
PHP_VERSION=8.6 docker compose run --rm php vendor/bin/phpunit
docker compose run --rm php php bench/compile.php
docker compose up -d nginx fpm frankenphp frankenphp-worker   # ports 8081, 8082, 8083 (/worker.php)
```

## Documentation

The guides are on the [documentation site][site].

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
[license]: LICENSE
