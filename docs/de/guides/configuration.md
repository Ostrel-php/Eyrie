---
title: Konfigurationsreferenz
description: "Jede Einstellung von Eyrie an einem Ort: die Konstruktoren von Database und Migrations, die Schlüssel für Symfony und Laravel, die Verbindungs-URLs und die Befehle."
source_blob: f5c02a75bc5f
---

Diese Seite listet jede Einstellung von Eyrie mit ihrem Typ und ihrem Standardwert auf, für die drei Arten der Verwendung: reines PHP, das Symfony-Bundle und der Laravel-Service-Provider. Die Anleitungen erklären, wann man sie ändert: [Symfony](symfony.md), [Laravel](laravel.md), [Migrationen](migrations.md), [Cache und Laufzeitumgebungen](runtimes.md).

## Das Database-Objekt

`new Database()` kapselt eine Verbindung. Das Bundle und der Service-Provider erstellen es für dich aus ihrer Konfiguration.

```php
use Eyrie\Database;

$db = new Database(
    pdo: static fn (): \PDO => \PDO::connect('pgsql:host=localhost;dbname=app', 'app', 'secret'),
    cacheDir: __DIR__.'/var/eyrie',
    autoReload: false,
    logger: null,
    driver: 'pgsql',
);
```

| Parameter | Typ | Standard | Beschreibung |
|---|---|---|---|
| `pdo` | `\PDO` oder `\Closure(): \PDO` | erforderlich | Die Verbindung oder eine Closure, die sie öffnet. Die Closure wird für die erste Anweisung aufgerufen und erneut, wenn ein Worker feststellt, dass die Verbindung verloren ist: siehe [Cache und Laufzeitumgebungen](runtimes.md#worker-modus). Ein `\PDO`-Objekt wird nie ersetzt. |
| `cacheDir` | `string` | erforderlich | Verzeichnis der übersetzten Closures, das erstellt wird, wenn es fehlt: eine PHP-Datei pro Closure, von opcache gelesen. Leere es bei jedem Deployment. |
| `autoReload` | `bool` | `true` | Übersetzt eine Closure erneut, wenn sich ihre Quelldatei ändert. Verwende `true` in der Entwicklung und `false` in der Produktion. |
| `logger` | `?QueryLogger` | `null` | Erhält jede erfolgreiche Anweisung mit ihren Parametern und ihrer Dauer: siehe [QueryLogger](../api/extension.md#querylogger). |
| `driver` | `?string` | `null` | `pgsql`, `mysql`, `mariadb` oder `sqlite`. Nötig mit einer Closure, die ohne ihn als `pgsql` gelesen wird. Mit einem `\PDO`-Objekt wird der Treiber aus der Verbindung gelesen: Lass ihn weg. |

Der Treiber bestimmt den SQL-Dialekt, bevor die Verbindung geöffnet wird. Zwei Fehler lösen eine Exception aus:

- Ein `driver`, der von dem eines `\PDO`-Objekts abweicht, löst im Konstruktor `Eyrie\Exception\InvalidArgumentException` aus.
- Eine Closure, die eine Verbindung eines anderen als des angegebenen Treibers öffnet (zum Beispiel eine MySQL-Verbindung ohne `driver: 'mysql'`), löst `Eyrie\Exception\LogicException` aus, wenn die erste Anweisung sie öffnet.

Das Erstellen einer `Database` mit einer Closure sendet nichts an die Datenbank: Die Verbindung wird durch die erste Anweisung geöffnet. Siehe die [API-Referenz](../api/database.md#constructor).

## Das Migrations-Objekt

`new Migrations()` beschreibt, wo sich die Entitäten und die Migrationen befinden. Das Bundle und der Service-Provider bauen es aus den Schlüsseln der nächsten Abschnitte; ohne Framework gibt die Datei `eyrie.php` es zurück (siehe [Migrationen](migrations.md#ohne-framework)).

| Parameter | Typ | Standard | Symfony-Schlüssel | Laravel-Schlüssel |
|---|---|---|---|---|
| `db` | `Database` | erforderlich | (der Service `Database`) | (das Singleton `Database`) |
| `directory` | `string` | erforderlich | `migrations` | `migrations` |
| `paths` | `list<string>` | erforderlich | `paths` | `paths` |
| `ignoredTables` | `list<string>` | `[]` | `ignored_tables` | `ignored_tables` |
| `ignoredColumns` | `list<string>` | `[]` | `ignored_columns` | `ignored_columns` |
| `functions` | `?string` | `null` | `functions` | `functions` |
| `ignoredFunctions` | `list<string>` | `[]` | `ignored_functions` | `ignored_functions` |

- **`directory`:** wo die `.sql`-Migrationen geschrieben und gelesen werden. Es wird erstellt, wenn es fehlt.
- **`paths`:** die Dateien oder Verzeichnisse, die die Entitäten enthalten. Die Migrationen und die Schemaprüfung kennen nur die dort gefundenen Entitäten: Eine Entität außerhalb dieser Pfade ist für sie unsichtbar, und ihre Tabelle wird nie erstellt.
- **`ignoredTables`:** Tabellen, die nie verglichen werden, selbst wenn eine Entität sie verwendet. Namen oder Muster mit `*`, etwa `messenger_*`.
- **`ignoredColumns`:** Spalten, die nie verglichen werden, geschrieben als `table.column` oder als Muster wie `*.legacy_*`. Ein Wert ohne Punkt löst `Eyrie\Exception\InvalidArgumentException` aus.
- **`functions`:** das Verzeichnis der Funktionen und Prozeduren der Datenbank, eine pro `.sql`-Datei: siehe [Funktionen und Trigger](database.md).
- **`ignoredFunctions`:** Funktionen und Trigger, deren Entfernung nie vorgeschlagen wird. Namen oder Muster.

Siehe die [API-Referenz](../api/migrations.md#constructor).

## Symfony-Bundle

Die Schlüssel von `config/packages/eyrie.yaml`. `bin/console config:dump-reference eyrie` gibt dieselbe Referenz für deine installierte Version aus.

| Schlüssel | Typ | Standard | Beschreibung |
|---|---|---|---|
| `url` | `string` | `'%env(resolve:DATABASE_URL)%'` | Verbindungs-URL: siehe [Verbindungs-URLs](#verbindungs-urls). Sie darf nicht leer sein. |
| `persistent` | `bool` | `false` | Behält die Verbindung eines php-fpm-Prozesses für seine nächsten Anfragen: siehe [Persistente Verbindungen](runtimes.md#persistente-verbindungen). |
| `request_database` | `string` | `Eyrie\Database` | Der Service, der den Controller-Argumenten und `#[UniqueEntity]` die Datenbank einer Anfrage gibt: ein `Eyrie\Database` mit `shared: false`. Siehe [Die Datenbank einer Anfrage](symfony.md#die-datenbank-einer-anfrage). |
| `documents` | `?string` | `null` | URL von MongoDB, die die Datenbank nennt, für den [Dokumenten-Mapper](documents.md). Ohne sie gibt es keinen Service `DocumentStore`. |
| `request_documents` | `string` | `Eyrie\Document\DocumentStore` | Dasselbe wie `request_database`, für die Dokumente. |
| `paths` | `list<string>` | `['%kernel.project_dir%/src']` | Wo sich die Entitäten befinden, für die Migrationen und die Schemaprüfung, und wo das Aufwärmen des Caches und `eyrie:lint` die Abfragen suchen. |
| `migrations` | `string` | `'%kernel.project_dir%/migrations'` | Verzeichnis der SQL-Migrationen. Es darf nicht leer sein. |
| `ignored_tables` | `list<string>` | `[]` | Siehe `ignoredTables` oben. |
| `ignored_columns` | `list<string>` | `[]` | Siehe `ignoredColumns` oben. |
| `functions` | `string` | `'%kernel.project_dir%/database'` | Siehe `functions` oben. |
| `ignored_functions` | `list<string>` | `[]` | Siehe `ignoredFunctions` oben. |

Einige Einstellungen sind keine Schlüssel: Sie folgen `kernel.debug`.

| Einstellung | Mit `kernel.debug: true` | Mit `kernel.debug: false` |
|---|---|---|
| `autoReload` | `true` | `false` |
| `logger` | der Logger des Profiler-Panels | keiner |
| `cacheDir` | `%kernel.cache_dir%/eyrie` | `%kernel.cache_dir%/eyrie` |

Das Bundle hat keinen Schlüssel für deinen eigenen `QueryLogger`.

## Laravel-Service-Provider

Die Schlüssel von `config/eyrie.php`, veröffentlicht mit `php artisan vendor:publish --tag=eyrie-config`.

| Schlüssel | Typ | Standard | Umgebungsvariable | Beschreibung |
|---|---|---|---|---|
| `url` | `?string` | `env('EYRIE_DATABASE_URL')` | `EYRIE_DATABASE_URL` | Verbindungs-URL: siehe [Verbindungs-URLs](#verbindungs-urls). Wenn leer, wird die folgende Verbindung verwendet. |
| `connection` | `?string` | `env('EYRIE_CONNECTION')` | `EYRIE_CONNECTION` | Name einer Verbindung aus `config/database.php`. Wenn leer, wird die Standardverbindung (`database.default`) verwendet. |
| `persistent` | `bool` | `env('EYRIE_PERSISTENT', false)` | `EYRIE_PERSISTENT` | Behält die Verbindung eines php-fpm-Prozesses für seine nächsten Anfragen. `EYRIE_PERSISTENT=true` aktiviert sie: Laravel liest `true` und `false` in einer `.env`-Datei als Booleans. |
| `documents` | `?string` | `env('EYRIE_DOCUMENTS_URL')` | `EYRIE_DOCUMENTS_URL` | URL von MongoDB, die die Datenbank nennt, für den [Dokumenten-Mapper](documents.md). |
| `paths` | `list<string>` | `[app_path()]` | | Wo sich die Entitäten befinden, für die Migrationen und die Schemaprüfung, und wo `eyrie:warm` die Abfragen sucht. |
| `cache_path` | `string` | `storage_path('framework/cache/eyrie')` | | Das `cacheDir` der `Database`. |
| `migrations` | `string` | `database_path('eyrie')` | | Verzeichnis der SQL-Migrationen. |
| `ignored_tables` | `list<string>` | `[]` | | Siehe `ignoredTables` oben. |
| `ignored_columns` | `list<string>` | `[]` | | Siehe `ignoredColumns` oben. |
| `functions` | `?string` | `database_path('functions')` | | Siehe `functions` oben. |
| `ignored_functions` | `list<string>` | `[]` | | Siehe `ignoredFunctions` oben. |

`autoReload` folgt `app.debug` (`APP_DEBUG`). Der Service-Provider setzt keinen Logger.

Die Verbindung wird in dieser Reihenfolge gewählt:

1. `eyrie.url`, wenn es nicht leer ist.
2. Andernfalls die von `eyrie.connection` genannte Verbindung oder die Standardverbindung. Hat diese Verbindung eine nicht leere `url`, wird die URL verwendet.
3. Andernfalls ihre `driver`, `host`, `port`, `database`, `username` und `password`. Der Treiber muss `pgsql`, `mysql`, `mariadb` oder `sqlite` sein; ein anderer löst beim Öffnen der Verbindung `Eyrie\Exception\InvalidArgumentException` aus. Die anderen Schlüssel der Verbindung, etwa `charset`, `sslmode` oder `options`, werden nicht gelesen.

## Verbindungs-URLs

Die Symfony-`url`, die Laravel-`url` und `Eyrie\Bridge\ConnectionFactory::fromUrl()` akzeptieren diese URLs:

| Datenbank | URL | Hinweise |
|---|---|---|
| PostgreSQL | `postgresql://user:password@host:5432/database` | Die Schemata `postgres://` und `pgsql://` funktionieren ebenfalls. Der Port ist standardmäßig 5432. |
| MySQL | `mysql://user:password@host:3306/database` | Der Port ist standardmäßig 3306. |
| MariaDB | `mariadb://user:password@host:3306/database` | Oder eine `mysql://`-URL, deren Query-String eine `serverVersion` enthält, die `mariadb` enthält, etwa `?serverVersion=11.8.10-MariaDB`, wie Doctrine sie schreibt. |
| SQLite, relative Datei | `sqlite:///var/app.db` | Drei Schrägstriche: Der Pfad `var/app.db` ist relativ zum aktuellen Arbeitsverzeichnis des Prozesses. |
| SQLite, absolute Datei | `sqlite:////srv/app/var/app.db` | Vier Schrägstriche: Der Pfad ist `/srv/app/var/app.db`. In Symfony ergibt `sqlite:///%kernel.project_dir%/var/app.db` ebenfalls einen absoluten Pfad: Der Standardwert `%env(resolve:DATABASE_URL)%` ersetzt den Parameter, der mit einem Schrägstrich beginnt. |
| SQLite, im Speicher | `sqlite:///:memory:` | Die Datenbank endet mit ihrer Verbindung. |

- **Der Host** ist `localhost`, wenn die URL keinen enthält.
- **Der Benutzer und das Passwort** sind URL-kodiert: Schreibe `%40` für `@`, `%2F` für `/`, `%3A` für `:`.
- **Der Query-String wird ignoriert.** Seine einzige Verwendung ist die Erkennung von MariaDB über `serverVersion`. Optionen wie `?sslmode=require`, `?charset=utf8` oder `?serverVersion=16` haben keine Wirkung. Eine für Doctrine geschriebene `DATABASE_URL` wird unverändert akzeptiert, aber ihre Optionen werden nicht angewendet.
- **Ein anderes Schema** löst beim Öffnen der Verbindung `Eyrie\Exception\InvalidArgumentException` aus. Eine fehlgeschlagene Verbindung löst `\PDOException` aus.

## Von den Integrationen gesetzte PDO-Optionen

`ConnectionFactory`, das vom Bundle und vom Service-Provider verwendet wird, öffnet die Verbindung mit diesen Einstellungen. Ohne Framework setzt du sie selbst, wenn sie eine Rolle spielen (siehe [MySQL und MariaDB](mysql.md)).

| Einstellung | Datenbanken | Warum |
|---|---|---|
| `\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION` | alle | PDO löst bei Fehlern `\PDOException` aus. PHP 8 tut das bereits standardmäßig. |
| `\PDO::ATTR_PERSISTENT` | alle | Der Wert von `persistent`. |
| `charset=utf8mb4` im DSN | MySQL, MariaDB | Eyrie lehnt eine Verbindung mit einem anderen Zeichensatz ab. |
| `\Pdo\Mysql::ATTR_FOUND_ROWS => true` | MySQL, MariaDB | `update()` zählt die gefundenen Zeilen, wie die anderen Datenbanken, und nicht nur die Zeilen, deren Werte sich ändern. |
| `\Pdo\Mysql::ATTR_MULTI_STATEMENTS => false` | MySQL, MariaDB | Bei mehreren Anweisungen in einem Text würde PDO nur die Fehler der ersten melden. |

Siehe die [API-Referenz](../api/bridges.md#connectionfactory).

## Befehle

Dieselben Aufgaben haben in jeder Integration andere Namen. Ohne Framework stellt `vendor/bin/eyrie` nur die Befehle der Migrationen und der Indizes bereit und benötigt `symfony/console`.

| Aufgabe | Symfony | Laravel | Ohne Framework |
|---|---|---|---|
| Eine Migration generieren | `bin/console eyrie:migrations:generate [name]` | `php artisan eyrie:migrations:generate [name]` | `vendor/bin/eyrie migrations:generate [name]` |
| Die ausstehenden Migrationen ausführen | `bin/console eyrie:migrations:run` | `php artisan eyrie:migrations:run` | `vendor/bin/eyrie migrations:run` |
| Die Migrationen und ihren Zustand auflisten | `bin/console eyrie:migrations:status` | `php artisan eyrie:migrations:status` | `vendor/bin/eyrie migrations:status` |
| Die Datenbank mit den Entitäten abgleichen | `bin/console eyrie:schema:check` | `php artisan eyrie:schema:check` | `vendor/bin/eyrie schema:check` |
| Die Indizes der [Dokumente](documents.md#indizes) prüfen | `bin/console eyrie:indexes:check` | `php artisan eyrie:indexes:check` | `vendor/bin/eyrie indexes:check` |
| Die fehlenden Indizes erstellen | `bin/console eyrie:indexes:create` | `php artisan eyrie:indexes:create` | `vendor/bin/eyrie indexes:create` |
| Prüfen, dass jede Abfrage übersetzt werden kann | `bin/console eyrie:lint` | `php artisan eyrie:warm` | `$db->warm()` in einem Skript: siehe [Cache und Laufzeitumgebungen](runtimes.md#ohne-framework) |
| Die Abfragen in den Cache übersetzen | `bin/console cache:warmup` (auch von `cache:clear` ausgeführt) | `php artisan eyrie:warm` (auch von `php artisan optimize` ausgeführt) | `$db->warm()` in einem Skript |
| Die übersetzten Abfragen löschen | `bin/console cache:clear` | `php artisan eyrie:clear` (auch von `php artisan optimize:clear` ausgeführt) | die Dateien des Cache-Verzeichnisses löschen |

- `eyrie:migrations:generate` und `eyrie:schema:check` akzeptieren die Option `--detect-removed-entities`: siehe [Migrationen](migrations.md#eine-entität-entfernen-oder-umbenennen).
- `eyrie:lint` prüft nur: Es schreibt nichts in den Cache. `php artisan eyrie:warm` prüft und schreibt. Beide beenden sich mit einem Code ungleich null, wenn eine Abfrage nicht übersetzt werden kann.
- `cache:warmup` überspringt in Symfony die Abfragen, die nicht übersetzt werden können, ohne fehlzuschlagen: Führe `eyrie:lint` in der CI aus, um sie zu finden.
