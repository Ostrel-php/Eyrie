---
title: Testen
description: "Die Tabellen in Tests erstellen, jeden Test in einer Transaktion isolieren, schnelle Tests unter SQLite ausführen und das SQL und die Anzahl der Anweisungen prüfen."
source_blob: 55d5d9c7e147
---

Diese Seite zeigt, wie man Code testet, der Eyrie verwendet: die Tabellen erstellen, die Tests unabhängig halten, die Datenbank wählen und das SQL prüfen, das eine Abfrage sendet. Die Beispiele verwenden [PHPUnit][phpunit].

## Die Tabellen erstellen

Eine Testdatenbank benötigt keine Migrationen. `createTables()` erstellt die Tabellen, Indizes und Fremdschlüssel der Entitäten, die in den angegebenen Dateien oder Verzeichnissen gefunden werden, unter PostgreSQL, MySQL, MariaDB und SQLite:

```php
use Eyrie\Database;
use PHPUnit\Framework\TestCase;

final class UserRepositoryTest extends TestCase
{
    private Database $db;

    protected function setUp(): void
    {
        $this->db = new Database(\PDO::connect('sqlite::memory:'), sys_get_temp_dir().'/eyrie-tests');
        $this->db->createTables([__DIR__.'/../src/Entity']);
    }
}
```

- **Es benötigt eine leere Datenbank.** Es erstellt jede Tabelle, ohne zu prüfen, was existiert: Eine bereits vorhandene Tabelle lässt die Datenbank eine `\PDOException` auslösen.
- **Es löst `Eyrie\Exception\LogicException` aus, wenn keine Entität gefunden wird** in den angegebenen Pfaden, zum Beispiel nach einem Tippfehler im Verzeichnis.
- **Es erstellt die Funktionen der Datenbank nicht.** Unter PostgreSQL, MySQL und MariaDB lässt eine Entität mit einem [`#[Trigger]`](database.md#trigger) es `Eyrie\Exception\LogicException` auslösen: Führe stattdessen die [Migrationen](migrations.md) aus, mit `$migrations->run()`. SQLite hat keine Trigger.
- **Unter MySQL und MariaDB kann es nicht in einer Transaktion laufen:** Die Datenbank committet die Transaktion, wenn eine Tabelle erstellt wird, daher löst `createTables()` `Eyrie\Exception\LogicException` aus, wenn eine offen ist. Erstelle die Tabellen, bevor du die Transaktion des Tests startest.

Um die Migrationen selbst zu testen, führe sie statt `createTables()` aus: `$migrations->run()` erstellt dieselben Tabellen aus den Dateien des Migrationsverzeichnisses, und `$migrations->check()` gibt `[]` zurück, wenn die Datenbank den Entitäten entspricht. Siehe [Migrationen](migrations.md#aus-php).

## Jeden Test zurückrollen

Die Tabellen für jeden Test zu erstellen ist auf einem Datenbankserver langsam. Erstelle sie einmal und führe dann jeden Test in einer Transaktion aus, die in `tearDown()` zurückgerollt wird: Jeder Test beginnt mit denselben Daten, und nichts bleibt in der Datenbank zurück. Die Tests von Eyrie selbst verwenden dieses Muster:

```php
use Eyrie\Database;
use PHPUnit\Framework\TestCase;

final class OrderServiceTest extends TestCase
{
    private static Database $db;

    public static function setUpBeforeClass(): void
    {
        self::$db = new Database(\PDO::connect('pgsql:host=localhost;dbname=app_test', 'app', 'secret'), sys_get_temp_dir().'/eyrie-tests');
        // the tables are created by the migrations once, before the test suite, or here:
        // self::$db->createTables([__DIR__.'/../src/Entity']);
    }

    protected function setUp(): void
    {
        self::$db->pdo->beginTransaction();
        self::$db->insert(new Customer('Ada'), new Customer('Grace'));   // the data of the test
    }

    protected function tearDown(): void
    {
        self::$db->pdo->rollBack();
    }
}
```

- **Die Transaktion wird auf dem `PDO`-Objekt geöffnet,** über `$db->pdo`. Eyrie erkennt, dass eine Transaktion offen ist: `$db->transaction()` und die Schreibvorgänge mehrerer Entitäten, die in einer Transaktion laufen, verwenden darin einen Savepoint. Ihr Verhalten ist dasselbe wie in der Produktion, und am Ende wird trotzdem alles zurückgerollt.
- **Unter MySQL und MariaDB** committet eine `CREATE`- oder `ALTER`-Anweisung die Transaktion. Erstelle die Tabellen davor, nicht während des Tests.
- **Ein Test, der seine eigene Verbindung verwendet,** etwa ein zweiter Prozess oder ein zweites `PDO`-Objekt, sieht die Zeilen der offenen Transaktion nicht.

## SQLite im Speicher

Eine Datenbank im Speicher benötigt keinen Server, und jede Verbindung beginnt leer: Das ist der schnellste Weg, den Code zu testen, der die Abfragen aufbaut.

```php
use Eyrie\Database;

$db = new Database(\PDO::connect('sqlite::memory:'), sys_get_temp_dir().'/eyrie-tests');
$db->createTables([__DIR__.'/../src/Entity']);
```

SQLite liefert für die unterstützten Abfragen dieselben Ergebnisse wie die anderen Datenbanken, aber nicht für alles: keine gespeicherten Funktionen oder Trigger, andere Regeln für Größen, Zahlen und Sperren. Verwende es als erste Stufe und behalte Tests auf der Datenbank der Produktion. [SQLite](sqlite.md#was-sich-von-postgresql-unterscheidet) listet die Unterschiede auf.

### In einer Symfony-Anwendung

Lege die URL der Testumgebung fest:

```yaml
# config/packages/eyrie.yaml
when@test:
    eyrie:
        url: 'sqlite:///:memory:'
```

Eine Datenbank im Speicher endet mit ihrer Verbindung. Der Test-Client von Symfony startet für jede Anfrage einen neuen Kernel mit einer neuen Verbindung, und die Tabellen gehen verloren: Rufe `$client->disableReboot()` auf oder verwende eine Datei, etwa `sqlite:///%kernel.project_dir%/var/test.db`.

## Das SQL einer Abfrage prüfen

`toSql()` übersetzt eine Abfrage, ohne sie auszuführen, und gibt das SQL und seine Parameter zurück. Es wird keine Verbindung benötigt:

```php
use Eyrie\Database;

$minimum = 18;
[$sql, $params] = $db->from(User::class)->where(fn(User $u) => $u->age >= $minimum)->toSql();

self::assertStringContainsString('"age" >= ?', $sql);
self::assertSame([18], $params);
```

Der Mandant, die Filter und die Bedingung von `#[SoftDelete]` sind Teil des SQL, was `toSql()` nützlich macht, um zu prüfen, dass eine Abfrage auf ihren Mandanten beschränkt ist. Das genaue SQL, das Eyrie generiert, kann sich in jeder Version ändern: Prüfe die Teile, auf die es ankommt, statt der gesamten Anweisung. Siehe die [API-Referenz](../api/query.md#tosql).

## Die Anweisungen zählen

Ein [`QueryLogger`](../api/extension.md#querylogger) erhält jede erfolgreiche Anweisung. Ein Logger, der sie aufbewahrt, prüft, wie viele Anweisungen ein Stück Code sendet, zum Beispiel dass ein `include()` eine Relation ohne eine Anweisung pro Entität lädt (das „N+1“-Problem):

```php
use Eyrie\Database;
use Eyrie\QueryLogger;

final class StatementLog implements QueryLogger
{
    /** @var list<string> */
    public array $statements = [];

    public function log(string $sql, array $params, float $milliseconds): void
    {
        $this->statements[] = $sql;
    }
}

$log = new StatementLog();
$db = new Database(\PDO::connect('sqlite::memory:'), sys_get_temp_dir().'/eyrie-tests', logger: $log);
$db->createTables([__DIR__.'/../src/Entity']);
$log->statements = [];

$orders = $db->from(Order::class)->include(fn(Order $o) => $o->customer)->toList();

self::assertCount(1, $log->statements);   // the orders and their customers, with a join
```

## Übersetzungsfehler

Eine Closure, die nicht übersetzt werden kann, löst `Eyrie\Exception\UntranslatableExpression` aus, wenn die Abfrage zum ersten Mal läuft. Um sie alle zu finden, ohne jede Abfrage auszuführen, führe in der CI `bin/console eyrie:lint` (Symfony), `php artisan eyrie:warm` (Laravel) oder die PHPStan-Regel aus: siehe [Werkzeuge für die Codequalität](code-tools.md) und [Cache und Laufzeitumgebungen](runtimes.md#den-cache-aufwärmen).

[phpunit]: https://phpunit.de
