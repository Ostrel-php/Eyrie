<!-- source_blob: c81eab5a6172 -->
<h1 align="center">
  <picture>
    <source media="(prefers-color-scheme: dark)" srcset="../assets/logo-dark.svg">
    <img src="../assets/logo.svg" alt="Eyrie" width="448">
  </picture>
</h1>

[English][en] | [Français][fr] | [Español][es] | [Italiano][it] | **Deutsch** | [Português (Brasil)][pt-br]

Eyrie ist ein ORM für PHP im Stil von LINQ to Entities: Abfragen sind einfache PHP-Closures, die von deiner IDE und der statischen Analyse geprüft und in SQL übersetzt werden. Es ist Teil des [Ostrel][ostrel]-Ökosystems.

> **Status:** Eyrie befindet sich in den 0.x-Versionen. Es ist einsatzbereit, aber seine API kann sich zwischen zwei Minor-Versionen ändern: Lies vor einem Upgrade das [Changelog][changelog].

## Warum Eyrie?

- **Abfragen sind PHP:** keine DQL-Strings. `fn(User $u) => $u->age >= $min` wird automatisch vervollständigt, ist refaktorierbar und typgeprüft.
- **Standardmäßig schnell:** Jede Closure wird einmal übersetzt und danach aus dem Speicher (Worker-Modus) oder aus einem auf opcache gestützten Datei-Cache (php-fpm) geliefert.
- **Explizite Fehler:** Ein Ausdruck, der nicht übersetzt werden kann, löst beim Kompilieren eine Exception mit Datei und Zeile aus. Nichts wird stillschweigend im Speicher ausgewertet.
- **PHP-Semantik bleibt erhalten:** `$u->nickname !== 'ada'` trifft auch auf `NULL`-Nicknames zu, genau wie in PHP.
- **Deine Entitäten sind das Schema:** daraus generierte SQL-Migrationen und eine Prüfung der Datenbank für die CI. Ein weiteres Werkzeug ist nicht nötig.
- **Laufzeitunabhängig:** läuft mit [FrankenPHP][frankenphp] (einschließlich Worker-Modus) und mit php-fpm + nginx.
- **Bereit für dein Framework:** ein Symfony-Bundle, ein Laravel-Service-Provider und eine [Ostrel][ostrel]-Bridge, alle optional.

## Ein erster Eindruck

```php
$users = $db->from(User::class)
    ->where(fn(User $u) => $u->age >= $min && str_starts_with($u->email, $prefix))
    ->orderByDescending(fn(User $u) => $u->createdAt)
    ->select(fn(User $u) => new UserSummary($u->id, label: $u->firstName . ' ' . $u->lastName))
    ->take(20)
    ->toList();
```

Ab PHP 8.5 funktioniert auch der Pipe-Operator in Abfragen:

```php
->where(fn(User $u) => ($u->email |> trim(...) |> strtolower(...)) === $email)
```

## Voraussetzungen

- PHP 8.4.28 oder höher im 8.4-Zweig, 8.5.13 oder höher im 8.5-Zweig oder PHP 8.6
- PostgreSQL mit der Erweiterung `pdo_pgsql`, [MySQL](https://ostrel-php.github.io/Eyrie/de/guides/mysql/) 8.4 oder MariaDB 10.11 mit `pdo_mysql`, oder [SQLite](https://ostrel-php.github.io/Eyrie/de/guides/sqlite/) 3.40 mit `pdo_sqlite`
- Die Erweiterung `mbstring`
- Optional: Symfony 8.2, Laravel 13 oder Ostrel 1.0

## Installation

```bash
composer require ostrel-php/eyrie
```

Trage in einer Symfony-Anwendung zuerst das [Recipe-Repository von Eyrie][recipes] ein: Flex registriert dann das Bundle und erstellt seine Konfiguration. Laravel erkennt den Service-Provider. Die [Dokumentationsseite][site] enthält für beide eine Anleitung.

## Entwicklung

Alles läuft in Docker. `PHP_VERSION` wählt die PHP-Version (Standard: 8.4).

```bash
make install
make up                     # RUNTIME=fpm (default), frankenphp or frankenphp-worker
make test
make smoke
PHP_VERSION=8.6 make up test
docker compose run --rm php php bench/compile.php
make help                   # every target
```

## Dokumentation

Die Anleitungen stehen auf der [Dokumentationsseite][site]. Die Designdokumente sind nur auf Englisch verfügbar.

- [Roadmap][roadmap]
- [Benchmark im Vergleich zu Doctrine][benchmark]
- [Architecture Decision Records][adr]

## Lizenz

Eyrie wird unter der [Mozilla Public License 2.0][license] (MPL-2.0) veröffentlicht.

[en]: ../../README.md
[fr]: ../fr/README.md
[es]: ../es/README.md
[it]: ../it/README.md
[pt-br]: ../pt-br/README.md
[ostrel]: https://github.com/Ostrel-php/ostrel
[frankenphp]: https://frankenphp.dev/
[site]: https://ostrel-php.github.io/Eyrie/
[recipes]: https://github.com/Ostrel-php/eyrie-recipes
[roadmap]: ../roadmap.md
[adr]: ../adr/
[benchmark]: ../benchmark.md
[changelog]: ../../CHANGELOG.md
[license]: ../../LICENSE
