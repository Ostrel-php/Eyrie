---
title: Erste Schritte
description: Eyrie installieren, eine Entität mappen, ihre Tabelle erstellen, eine Zeile einfügen und eine erste Abfrage schreiben.
source_blob: 82355b056b46
---

Diese Seite baut ein kleines Projekt von Grund auf: Sie installiert Eyrie, mappt eine Klasse auf eine Tabelle, erstellt die Tabelle, fügt eine Zeile ein und fragt sie anschließend ab. Der Reihe nach befolgt, funktioniert jeder Schritt wie beschrieben. Die Beispiele verwenden PostgreSQL; die Anleitungen [MySQL](guides/mysql.md) und [SQLite](guides/sqlite.md) nennen die Unterschiede der anderen Datenbanken.

:::note
Eyrie folgt seit 1.0 der semantischen Versionierung: Eine Minor- oder Patch-Version bricht die öffentliche API nicht. Wenn du von 0.12 kommst, lies die [Upgrade-Anleitung](guides/upgrading.md).
:::

## Voraussetzungen

- PHP 8.4.28 oder höher im 8.4-Zweig, 8.5.13 oder höher im 8.5-Zweig oder PHP 8.6
- PostgreSQL mit der Erweiterung `pdo_pgsql`, [MySQL](guides/mysql.md) 8.4 oder MariaDB 10.11 mit `pdo_mysql`, oder [SQLite](guides/sqlite.md) 3.40 mit `pdo_sqlite`
- Die Erweiterung `mbstring`

## Installation

```bash
composer require ostrel-php/eyrie
```

Folge in einer Symfony- oder Laravel-Anwendung der Anleitung [Symfony](guides/symfony.md) oder [Laravel](guides/laravel.md), anstatt das unten gezeigte `Database`-Objekt zu erstellen: Das Framework erstellt es für dich und stellt die Befehle als `bin/console eyrie:...` oder `php artisan eyrie:...` bereit.

Die Entitäten müssen vom Autoloader von Composer geladen werden: Eyrie findet sie über ihren Klassennamen. Diese Seite legt sie in `src/` ab, im Namespace `App\`. Wenn deine `composer.json` noch keinen Abschnitt `autoload` hat, füge einen hinzu und führe dann `composer dump-autoload` aus:

```json
{
    "autoload": {
        "psr-4": {
            "App\\": "src/"
        }
    }
}
```

Am Ende dieser Seite enthält das Projekt diese Dateien:

```
composer.json
bootstrap.php            creates the Database object
eyrie.php                configures the migration commands
index.php                your code
src/Entity/User.php
src/Entity/UserStatus.php
migrations/              the SQL migrations, generated
var/eyrie/               the cache of the translated queries, generated
```

## Eine Entität mappen

Eine Entität ist eine Klasse mit dem Attribut `#[Entity]`. Ihre Eigenschaften werden auf Spalten gemappt, deren Name in Snake Case steht: `createdAt` wird aus `created_at` gelesen.

```php
<?php

// src/Entity/User.php
namespace App\Entity;

use Eyrie\Mapping\Column;
use Eyrie\Mapping\Entity;

#[Entity(table: 'users')]
final class User
{
    public private(set) int $id;

    public function __construct(
        public string $email,
        public int $age,
        public UserStatus $status,
        public ?string $nickname,
        #[Column(name: 'registered_at')]
        public \DateTimeImmutable $createdAt,
    ) {}
}
```

Der Status ist ein Backed Enum. Eyrie speichert den Wert seiner Cases, hier einen String, und wandelt ihn beim Lesen der Zeile wieder in den Case um:

```php
<?php

// src/Entity/UserStatus.php
namespace App\Entity;

enum UserStatus: string
{
    case Active = 'active';
    case Banned = 'banned';
}
```

- Ohne `table` ist der Tabellenname der Klassenname in Snake Case: `OrderLine` liest die Tabelle `order_line`.
- `#[Column(name: ...)]` legt den Namen einer Spalte fest, die nicht der Konvention folgt.
- Der Primärschlüssel ist die Eigenschaft `id`, sofern nicht andere Eigenschaften das Attribut `#[PrimaryKey]` tragen.
- Die `id` wird von der Datenbank generiert. Sie wird außerhalb des Konstruktors deklariert, mit der asymmetrischen Sichtbarkeit von PHP 8.4: Dein Code kann sie lesen, und Eyrie weist sie nach dem Einfügen zu.
- Jede nicht statische Eigenschaft wird gemappt, außer einer Eigenschaft mit dem Attribut `#[NotMapped]` und einer virtuellen Eigenschaft (einer Eigenschaft mit Hooks, die keinen Wert speichert, etwa `public string $label { get => ...; }`).
- Die wichtigsten Typen sind `int`, `float`, `bool`, `string`, `array` (als JSON gespeichert), `\DateTimeImmutable` und Backed Enums. Ein nullbarer Typ wie `?string` mappt eine nullbare Spalte. Wertobjekte wie eine Klasse `Uuid` oder `Money` werden in [Typen der Eigenschaften](guides/types.md) beschrieben.

Eyrie erstellt die Entitäten, die es liest, ohne ihren Konstruktor aufzurufen, und weist dann ihre Eigenschaften zu: Readonly- und private Eigenschaften werden unterstützt.

## Das Datenbankobjekt erstellen

`Database` ist der Einstiegspunkt von Eyrie. Es erhält eine Verbindung und ein Cache-Verzeichnis, in dem die übersetzten Abfragen gespeichert werden. Erstelle es in einer Datei, die der restliche Code einbindet:

```php
<?php

// bootstrap.php
use Eyrie\Database;

require_once __DIR__.'/vendor/autoload.php';

return new Database(
    new \PDO('pgsql:host=localhost;dbname=app', 'app', 'secret'),
    __DIR__.'/var/eyrie',
);
```

`Database` hält keinen an eine Anfrage gebundenen Zustand: Erstelle es einmal pro Prozess, auch im Worker-Modus.

Eyrie verlässt sich darauf, dass PDO eine `\PDOException` auslöst, wenn die Datenbank eine Anweisung ablehnt. Das ist seit PHP 8.0 der Standard-Fehlermodus von PDO (`PDO::ERRMODE_EXCEPTION`): Ändere ihn nicht.

### Optionen des Konstruktors

| Argument | Standard | Beschreibung |
|---|---|---|
| `pdo` | erforderlich | Ein `\PDO`-Objekt oder eine Closure, die eines zurückgibt. Mit einer Closure wird die Verbindung durch die erste Anweisung geöffnet und in einem langlebigen Worker erneut geöffnet, wenn die Datenbank sie geschlossen hat. Siehe [Cache und Laufzeitumgebungen](guides/runtimes.md#worker-modus). |
| `cacheDir` | erforderlich | Das Verzeichnis der übersetzten Abfragen, das erstellt wird, wenn es nicht existiert. Leere es bei jedem Deployment und wärme es dann auf: siehe [Cache und Laufzeitumgebungen](guides/runtimes.md#den-cache-aufwärmen). |
| `autoReload` | `true` | Prüft das Änderungsdatum der Quelldateien und übersetzt eine Closure erneut, wenn sich ihre Datei geändert hat. Setze es in der Produktion auf `false`. |
| `logger` | `null` | Ein `Eyrie\QueryLogger`, der jede Anweisung mit ihren Parametern und ihrer Dauer erhält. |
| `driver` | `null` | Die Datenbank, nur mit einer Closure nötig, da die Verbindung noch nicht geöffnet ist: `pgsql` (Standard), `mysql`, `mariadb` oder `sqlite`. Mit einem `\PDO`-Objekt wird der Treiber daraus gelesen, und ein abweichender Wert löst eine `Eyrie\Exception\InvalidArgumentException` aus. |

Jede Methode von `Database` wird in der [API-Referenz](api/database.md) beschrieben.

## Die Tabelle erstellen

Eyrie schreibt die Tabelle als SQL-Migration, ausgehend von den Entitäten. Die Migrationsbefehle werden von `vendor/bin/eyrie` ausgeführt, das die Symfony-Console-Komponente und eine Datei `eyrie.php` benötigt.

`eyrie.php` gibt ein `Eyrie\Schema\Migrations`-Objekt zurück: die Datenbank, das Verzeichnis der Migrationen und die Verzeichnisse der Entitäten:

```php
<?php

// eyrie.php
use Eyrie\Schema\Migrations;

$db = require __DIR__.'/bootstrap.php';

return new Migrations($db, __DIR__.'/migrations', [__DIR__.'/src']);
```

`vendor/bin/eyrie` liest `eyrie.php` im aktuellen Verzeichnis: Führe die Befehle in dem Verzeichnis aus, das sie enthält, hier im Wurzelverzeichnis des Projekts.

```bash
composer require symfony/console
vendor/bin/eyrie migrations:generate create_users
vendor/bin/eyrie migrations:run
```

Der erste Befehl schreibt eine Datei wie `migrations/20261224101558_create_users.sql`, die du prüfst und mit dem Code committest:

```sql
-- Generated by Eyrie from the entities: review it before running it.

CREATE TABLE "users" (
    "id" BIGINT GENERATED BY DEFAULT AS IDENTITY PRIMARY KEY,
    "email" TEXT NOT NULL,
    "age" BIGINT NOT NULL,
    "status" TEXT NOT NULL,
    "nickname" TEXT,
    "registered_at" TIMESTAMPTZ NOT NULL
);
```

Der zweite führt sie aus. Die Anleitung [Migrationen](guides/migrations.md) beschreibt die anderen Befehle und Optionen sowie die Übernahme einer bestehenden Datenbank.

## Eine Zeile einfügen

`insert()` schreibt die Entität sofort. Nach dem Aufruf ist der Entität die von der Datenbank generierte `id` zugewiesen:

```php
<?php

// index.php
use App\Entity\User;
use App\Entity\UserStatus;

$db = require __DIR__.'/bootstrap.php';

$user = new User('ada@example.com', 36, UserStatus::Active, null, new \DateTimeImmutable());
$db->insert($user);      // INSERT INTO "users" (...) VALUES (...) RETURNING "id"

echo $user->id;          // 1
```

Es gibt keine Unit of Work und kein `flush()`: Jede Schreibmethode führt ihre Anweisungen aus, wenn sie aufgerufen wird. Die Anleitung [Daten schreiben](guides/writes.md) behandelt Aktualisierungen, Löschungen und Transaktionen.

## Eine erste Abfrage

Füge die Abfrage zu `index.php` hinzu:

```php
$min = 18;

$adults = $db->from(User::class)
    ->where(fn(User $u) => $u->age >= $min)
    ->orderBy(fn(User $u) => $u->email)
    ->toList();
```

`toList()` gibt eine Liste von `User`-Objekten zurück. Die Closure wird nie aufgerufen: Eyrie liest ihren Code, übersetzt ihn in SQL und sendet den Wert von `$min` als Parameter. [Wie Eyrie funktioniert](guides/concepts.md) erklärt diese Übersetzung und wann sie stattfindet.

Um das generierte SQL zu sehen, ohne es auszuführen, rufe `toSql()` auf. Es gibt das SQL und die Liste seiner Parameter zurück:

```php
[$sql, $parameters] = $db->from(User::class)
    ->where(fn(User $u) => $u->age >= $min)
    ->toSql();

// $sql:        SELECT t0."id", t0."email", t0."age", t0."status", t0."nickname", t0."registered_at" FROM "users" t0 WHERE (t0."age" >= ?)
// $parameters: [18]
```

Eine Closure, die nicht übersetzt werden kann, etwa eine, die eine Methode der Entität aufruft, löst eine `Eyrie\Exception\UntranslatableExpression` mit Datei und Zeile aus. Die [Übersetzungsregeln](guides/translation.md) listen auf, was eine Closure enthalten darf.

## Nächste Schritte

Beginne hier:

- [Wie Eyrie funktioniert](guides/concepts.md): die Übersetzung der Closures, der Cache, wann Abfragen laufen, Schreibvorgänge und Laden.

Anleitungen:

- [Abfragen schreiben](guides/queries.md): Filter, Sortierung, Paginierung, Projektionen, Gruppierung und Sperren.
- [Übersetzungsregeln](guides/translation.md): die Operatoren und Funktionen, die eine Closure verwenden kann.
- [Relationen](guides/relations.md): Relationen mappen, darin navigieren und sie laden.
- [Daten schreiben](guides/writes.md): Einfügen, Aktualisieren, Löschen, Upsert, Änderungsverfolgung und Transaktionen.
- [Soft Delete und Mandanten](guides/soft-delete-and-tenants.md): gelöschte Zeilen ausblenden und die Zeilen jedes Mandanten isolieren.
- [Typen der Eigenschaften](guides/types.md): JSON, Wertobjekte und eigene Typen.
- [Migrationen](guides/migrations.md): die Tabellen aus den Entitäten erstellen und ändern und die Datenbank in der CI prüfen.
- [Funktionen und Trigger](guides/database.md): den Code der Datenbank bei der Anwendung halten.
- [Cache und Laufzeitumgebungen](guides/runtimes.md): php-fpm, FrankenPHP, Worker-Modus und das Aufwärmen des Caches.
- [Testen](guides/testing.md): den Code testen, der Eyrie verwendet.
- [MySQL und MariaDB](guides/mysql.md) und [SQLite](guides/sqlite.md): die Unterschiede dieser Datenbanken.
- [Werkzeuge für die Codequalität](guides/code-tools.md): PHPStan, PHP-CS-Fixer und Rector.
- [Von Doctrine kommend](guides/doctrine.md): eine Anwendung von Doctrine umstellen.
- [Eyrie im Vergleich zu Doctrine](guides/eyrie-vs-doctrine.md): die beiden ORMs im Vergleich, Funktion für Funktion, mit Messungen.
- [Fehler und Fehlerbehebung](guides/errors.md): die Exceptions von Eyrie und wie man sie behebt.
- [Konfigurationsreferenz](guides/configuration.md): jede Option, mit und ohne Framework.
- [Upgrade](guides/upgrading.md): die Änderungen, die zwischen zwei Versionen vorzunehmen sind.

Integrationen:

- [Symfony](guides/symfony.md), [Laravel](guides/laravel.md) und [Ostrel](guides/ostrel.md): Eyrie in deinem Framework verwenden.

Referenz:

- [API-Referenz](api/index.md): jede öffentliche Klasse und Methode von Eyrie.
