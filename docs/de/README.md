<!-- source_blob: 90f4b9ee074e -->
<h1 align="center">
  <picture>
    <source media="(prefers-color-scheme: dark)" srcset="../assets/logo-dark.svg">
    <img src="../assets/logo.svg" alt="Eyrie" width="448">
  </picture>
</h1>

<p align="center">
  <a href="https://github.com/Ostrel-php/Eyrie/actions/workflows/ci.yaml"><img src="https://github.com/Ostrel-php/Eyrie/actions/workflows/ci.yaml/badge.svg?branch=main" alt="CI"></a>
  <a href="https://ostrel-php.github.io/Eyrie/coverage/"><img src="https://img.shields.io/endpoint?url=https%3A%2F%2Fostrel-php.github.io%2FEyrie%2Fcoverage.json" alt="Code coverage"></a>
  <a href="https://packagist.org/packages/ostrel-php/eyrie"><img src="https://img.shields.io/packagist/v/ostrel-php/eyrie" alt="Packagist version"></a>
  <img src="https://img.shields.io/badge/PHP-8.4%20%7C%208.5%20%7C%208.6-777bb4" alt="PHP 8.4, 8.5, 8.6">
  <img src="https://img.shields.io/badge/databases-PostgreSQL%20%7C%20MySQL%20%7C%20MariaDB%20%7C%20SQLite-336791" alt="PostgreSQL, MySQL, MariaDB, SQLite">
  <img src="https://img.shields.io/badge/PHPStan-level%20max-brightgreen" alt="PHPStan level max">
  <a href="../../LICENSE"><img src="https://img.shields.io/packagist/l/ostrel-php/eyrie" alt="License"></a>
  <a href="https://ostrel-php.github.io/Eyrie/de/"><img src="https://img.shields.io/badge/docs-ostrel--php.github.io%2FEyrie-ff8a42" alt="Documentation"></a>
</p>

[English][en] | [Français][fr] | [Español][es] | [Italiano][it] | **Deutsch** | [Português (Brasil)][pt-br]

Eyrie ist ein ORM für PHP im Stil von LINQ to Entities: Abfragen sind einfache PHP-Closures, die von deiner IDE und der statischen Analyse geprüft und in SQL übersetzt werden. Es ist Teil des [Ostrel][ostrel]-Ökosystems.

> **Status:** Eyrie folgt seit 1.0 der semantischen Versionierung: Eine Minor- oder Patch-Version bricht die öffentliche API nicht. Kommst du von 0.12? Lies [UPGRADE-1.0.md](../../UPGRADE-1.0.md).

## Warum Eyrie?

- **Abfragen sind PHP:** keine DQL-Strings. `fn(User $u) => $u->age >= $min` wird automatisch vervollständigt, ist refaktorierbar und typgeprüft.
- **Auch Dokumente:** Dieselben Closures fragen [MongoDB][documents] ab, mit eingebetteten Objekten und Listen (experimentell).
- **Standardmäßig schnell:** Jede Closure wird einmal übersetzt und danach aus dem Speicher (Worker-Modus) oder aus einem auf opcache gestützten Datei-Cache (php-fpm) geliefert.
- **Explizite Fehler:** Ein Ausdruck, der nicht übersetzt werden kann, löst eine `UntranslatableExpression` mit Datei und Zeile aus, sobald die Abfrage zum ersten Mal läuft oder der Cache aufgewärmt wird. Die PHPStan-Regel und der Befehl `eyrie:lint` des Symfony-Bundles melden ihn, bevor der Code läuft. Nichts wird stillschweigend im Speicher ausgewertet.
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

`$min`, `$prefix` und die Klasse `UserSummary` sind deine eigenen Werte und deine eigene Klasse: Die [Anleitung „Erste Schritte“][getting-started] baut ein vollständiges Beispiel auf, von der Entität bis zur ersten Abfrage.

Ab PHP 8.5 funktioniert auch der Pipe-Operator in Abfragen:

```php
->where(fn(User $u) => ($u->email |> trim(...) |> strtolower(...)) === $email)
```

## Voraussetzungen

- PHP 8.4.28 oder höher im 8.4-Zweig, 8.5.13 oder höher im 8.5-Zweig oder PHP 8.6
- PostgreSQL mit der Erweiterung `pdo_pgsql`, [MySQL][mysql] 8.4 oder MariaDB 10.11 mit `pdo_mysql`, oder [SQLite][sqlite] 3.40 mit `pdo_sqlite`
- Für die Dokumente: MongoDB 8.0 mit der Erweiterung `mongodb`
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

Um eine Änderung vorzuschlagen, lies [CONTRIBUTING.md](../../CONTRIBUTING.md). Um eine Sicherheitslücke zu melden, lies [SECURITY.md](../../SECURITY.md).

## Dokumentation

Die Anleitungen stehen auf der [Dokumentationsseite][site]. Die Designdokumente sind auf Englisch:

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
[documents]: https://ostrel-php.github.io/Eyrie/de/guides/documents/
[getting-started]: https://ostrel-php.github.io/Eyrie/de/getting-started/
[mysql]: https://ostrel-php.github.io/Eyrie/de/guides/mysql/
[sqlite]: https://ostrel-php.github.io/Eyrie/de/guides/sqlite/
[recipes]: https://github.com/Ostrel-php/eyrie-recipes
[roadmap]: ../roadmap.md
[adr]: ../adr/
[benchmark]: ../benchmark.md
[changelog]: ../../CHANGELOG.md
[license]: ../../LICENSE
