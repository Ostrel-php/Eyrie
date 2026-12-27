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
  <a href="https://ostrel-php.github.io/Eyrie/it/"><img src="https://img.shields.io/badge/docs-ostrel--php.github.io%2FEyrie-ff8a42" alt="Documentation"></a>
</p>

[English][en] | [Français][fr] | [Español][es] | **Italiano** | [Deutsch][de] | [Português (Brasil)][pt-br]

Eyrie è un ORM per PHP nello spirito di LINQ to Entities: le query sono semplici closure PHP, verificate dal tuo IDE e dall'analisi statica, e tradotte in SQL. Fa parte dell'ecosistema [Ostrel][ostrel].

> **Stato:** Eyrie segue il versionamento semantico dalla 1.0: una versione minore o di correzione non rompe l'API pubblica. Vieni dalla 0.12? Leggi [UPGRADE-1.0.md](../../UPGRADE-1.0.md).

## Perché Eyrie?

- **Le query sono PHP:** nessuna stringa DQL. `fn(User $u) => $u->age >= $min` ha l'autocompletamento, si può rifattorizzare ed è verificata nei tipi.
- **Anche i documenti:** le stesse closure interrogano [MongoDB][documents], con oggetti incorporati e liste (sperimentale).
- **Veloce per impostazione predefinita:** ogni closure viene tradotta una sola volta, poi servita dalla memoria (modalità worker) o da una cache su file sfruttata da opcache (php-fpm).
- **Errori espliciti:** un'espressione che non può essere tradotta lancia una `UntranslatableExpression` con il suo file e la sua riga, la prima volta che la query viene eseguita o quando la cache viene riscaldata. La regola PHPStan, e il comando `eyrie:lint` del bundle Symfony, la segnalano prima che il codice venga eseguito. Nulla viene valutato in memoria di nascosto.
- **Semantica di PHP preservata:** `$u->nickname !== 'ada'` trova anche i nickname `NULL`, come in PHP.
- **Le tue entità sono lo schema:** migrazioni SQL generate a partire da esse e una verifica del database per la CI. Non serve nessun altro strumento.
- **Indipendente dal runtime:** funziona con [FrankenPHP][frankenphp] (inclusa la modalità worker) e con php-fpm + nginx.
- **Pronto per il tuo framework:** un bundle Symfony, un service provider Laravel e un bridge [Ostrel][ostrel], tutti opzionali.

## Uno sguardo

```php
$users = $db->from(User::class)
    ->where(fn(User $u) => $u->age >= $min && str_starts_with($u->email, $prefix))
    ->orderByDescending(fn(User $u) => $u->createdAt)
    ->select(fn(User $u) => new UserSummary($u->id, label: $u->firstName . ' ' . $u->lastName))
    ->take(20)
    ->toList();
```

`$min`, `$prefix` e la classe `UserSummary` sono valori e una classe tuoi: la [guida introduttiva](https://ostrel-php.github.io/Eyrie/it/getting-started/) costruisce un esempio completo, dall'entità alla prima query.

Da PHP 8.5 in poi, anche l'operatore pipe funziona nelle query:

```php
->where(fn(User $u) => ($u->email |> trim(...) |> strtolower(...)) === $email)
```

## Requisiti

- PHP 8.4.28 o superiore sul ramo 8.4, 8.5.13 o superiore sul ramo 8.5, oppure PHP 8.6
- PostgreSQL con l'estensione `pdo_pgsql`, [MySQL](https://ostrel-php.github.io/Eyrie/it/guides/mysql/) 8.4 o MariaDB 10.11 con `pdo_mysql`, o [SQLite](https://ostrel-php.github.io/Eyrie/it/guides/sqlite/) 3.40 con `pdo_sqlite`
- Per i documenti: MongoDB 8.0 con l'estensione `mongodb`
- L'estensione `mbstring`
- Opzionale: Symfony 8.2, Laravel 13 oppure Ostrel 1.0

## Installazione

```bash
composer require ostrel-php/eyrie
```

In un'applicazione Symfony, dichiara prima il [repository di ricette di Eyrie][recipes]: Flex registra allora il bundle e crea la sua configurazione. Laravel rileva il service provider. Il [sito della documentazione][site] ha una guida per ciascuno.

## Sviluppo

Tutto gira in Docker. `PHP_VERSION` seleziona la versione di PHP (predefinita: 8.4).

```bash
make install
make up                     # RUNTIME=fpm (default), frankenphp or frankenphp-worker
make test
make smoke
PHP_VERSION=8.6 make up test
docker compose run --rm php php bench/compile.php
make help                   # every target
```

Per proporre una modifica, leggi [CONTRIBUTING.md](../../CONTRIBUTING.md). Per segnalare una vulnerabilità, leggi [SECURITY.md](../../SECURITY.md).

## Documentazione

Le guide sono sul [sito di documentazione][site]. I documenti di progettazione sono in inglese:

- [Roadmap][roadmap]
- [Benchmark rispetto a Doctrine][benchmark]
- [Architecture Decision Records][adr]

## Licenza

Eyrie è distribuito con licenza [Mozilla Public License 2.0][license] (MPL-2.0).

[en]: ../../README.md
[fr]: ../fr/README.md
[es]: ../es/README.md
[de]: ../de/README.md
[pt-br]: ../pt-br/README.md
[ostrel]: https://github.com/Ostrel-php/ostrel
[frankenphp]: https://frankenphp.dev/
[site]: https://ostrel-php.github.io/Eyrie/
[documents]: https://ostrel-php.github.io/Eyrie/it/guides/documents/
[recipes]: https://github.com/Ostrel-php/eyrie-recipes
[roadmap]: ../roadmap.md
[adr]: ../adr/
[benchmark]: ../benchmark.md
[changelog]: ../../CHANGELOG.md
[license]: ../../LICENSE
