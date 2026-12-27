---
title: Fehler und Fehlerbehebung
description: Jede Exception, die Eyrie auslöst, wann sie ausgelöst wird und was zu tun ist, sowie die Lösungen für häufige Probleme.
source_blob: 6bbf9acca551
---

Eyrie scheitert früh und deutlich: Eine Closure, die nicht übersetzt werden kann, ein fehlerhaftes Mapping oder eine falsche Verwendung löst eine Exception mit einer Meldung aus, die die fehlerhafte Klasse, Eigenschaft oder Zeile nennt. Nichts wird stattdessen stillschweigend in PHP ausgewertet, und nichts wird hinter deinem Rücken geladen.

Diese Seite listet die Exceptions auf und danach die häufigen Probleme mit ihrer Ursache und ihrer Lösung. Die [API-Referenz der Exceptions](../api/exceptions.md) enthält ihre Deklarationen.

## Die Fehler von Eyrie abfangen

Jede Exception von Eyrie implementiert das Interface `Eyrie\Exception\EyrieException` und erweitert eine Exception von PHP (`\LogicException`, `\InvalidArgumentException`, `\RuntimeException` oder `\PDOException`). Jede kann über ihre eigene Klasse, über die PHP-Klasse, die sie erweitert, oder alle zusammen abgefangen werden:

```php
use Eyrie\Exception\EyrieException;
use Eyrie\Exception\StaleEntityException;

try {
    $db->update($profile);
} catch (StaleEntityException $e) {
    // one case
} catch (EyrieException $e) {
    // any other exception of Eyrie
} catch (\PDOException $e) {
    // an error of the database, such as a duplicate key
}
```

Die Fehler der Datenbank selbst werden nicht gekapselt: Sie sind die `\PDOException` von PDO (siehe [Fehler der Datenbank](#fehler-der-datenbank)), und für die [Dokumente](documents.md) die `MongoDB\Driver\Exception\Exception` der Erweiterung. Zwei Exceptions von Eyrie erweitern ebenfalls `\PDOException`, `LockNotAvailableException` und `TransactionCancelledException`: Setze ihr `catch` vor das von `\PDOException`.

## Exception-Klassen

Alle Klassen befinden sich im Namespace `Eyrie\Exception`.

| Exception | Erweitert | Ausgelöst, wenn | Was zu tun ist |
|---|---|---|---|
| `UntranslatableExpression` | `\LogicException` | Eine Abfrage-Closure nicht in SQL oder für MongoDB übersetzt werden kann: beim ersten Ausführen der Abfrage, durch `toSql()` oder `toCommand()` oder durch `warm()`. Die Meldung nennt den Ausdruck, seine Datei und seine Zeile. | Schreibe den Ausdruck mit dem um, was [die Übersetzung unterstützt](translation.md). Die [PHPStan-Regel und `eyrie:lint`](code-tools.md#phpstan) melden ihn, bevor der Code läuft. |
| `MappingException` | `\LogicException` | Die Attribute oder Typen einer Entität ungültig sind, etwa ein fehlender Primärschlüssel, ein Eigenschaftstyp, der nicht gespeichert werden kann, ein `#[Version]`, das kein `int` ist, zwei Eigenschaften auf einer Spalte. Ausgelöst, wenn die Entität zum ersten Mal verwendet wird. Auch ausgelöst, wenn eine Spalte einen Wert enthält, der nicht in ihre Eigenschaft gelesen werden kann (kein JSON, ein unvollständiges Wertobjekt). | Korrigiere die Entität: Die Meldung nennt die Klasse und die Eigenschaft. Siehe [Typen der Eigenschaften](types.md) und [Relationen](relations.md). |
| `StaleEntityException` | `\RuntimeException` | `update()`, `delete()`, `softDelete()`, `restore()` oder `Tracker::save()` keine Zeile gefunden hat, für eine Entität mit einem `#[Version]` (seit dem Laden geändert oder gelöscht) oder für eine Entität mit einem `#[Tenant]` (Zeile eines anderen Mandanten oder fehlend). Ihre öffentliche Eigenschaft `$entity` ist die abgelehnte Entität. | Lade die Entität erneut und wende die Änderung dann erneut an, oder zeige den Konflikt an. Siehe [Gleichzeitige Änderungen erkennen](writes.md#gleichzeitige-änderungen-erkennen). |
| `LockNotAvailableException` | `\PDOException` | Eine Abfrage mit `forUpdate(noWait: true)` oder `forShare(noWait: true)` auf Zeilen gestoßen ist, die von einer anderen Transaktion gesperrt sind. | Versuche es später erneut oder teile dem Benutzer mit, dass die Zeilen gerade bearbeitet werden. Siehe [Zeilen sperren](queries.md#zeilen-sperren). |
| `TransactionCancelledException` | `\PDOException` | MySQL oder MariaDB die gesamte Transaktion nach einem Deadlock abgebrochen hat: ausgelöst von der Anweisung, die ihn erlitten hat, mit dem SQLSTATE `40001`, und von jeder danach in derselben Transaktion gesendeten Anweisung. | Führe die gesamte Transaktion von ihrem Anfang an erneut aus. Siehe [Deadlocks](writes.md#deadlocks-unter-mysql-und-mariadb). |
| `WriteConflictException` | `\RuntimeException` | Eine andere Transaktion auf [MongoDB](documents.md#transaktionen) dasselbe Dokument geändert hat: Die ganze Transaktion wird abgebrochen. | Führe die ganze Transaktion von Anfang an erneut aus, mit neu geladenen Dokumenten. |
| `InvalidCursorException` | `\InvalidArgumentException` | Der an `Query::page()` übergebene Cursor fehlerhaft ist oder für eine Abfrage mit einer anderen Sortierung erstellt wurde: `The cursor is invalid, or was built for another sort.` | Der Cursor stammt meist aus einer URL: Antworte mit einem HTTP 400 oder beginne erneut mit der ersten Seite. |
| `MigrationException` | `\RuntimeException` | Eine Migration nicht generiert oder ausgeführt werden kann: eine Migration, die nach ihrer Ausführung geändert wurde, eine beim Vergleichen noch nicht ausgeführte Migration, eine fehlgeschlagene Anweisung, eine Migration nur mit Kommentaren, keine Entität gefunden. | Lies die Meldung: Sie nennt die Migration und die Lösung. Siehe [Migrationen](migrations.md). |
| `LogicException` | `\LogicException` | Eine falsche Verwendung von Eyrie, die im Code zu beheben ist: eine Abfrage ohne ihren Mandanten, `forUpdate()` außerhalb einer Transaktion, das Lesen einer Referenz, eine unbekannte Relation, `include()` einer Relation, die nicht null sein kann und deren Zeile zu einem anderen Mandanten gehört, eine Abfrage innerhalb einer Closure auf einer anderen Kopie der Datenbank, `upsert()` auf einer Entität mit `#[Version]`, eine Funktion, die die Datenbank nicht hat. | Korrigiere den Code: Die Meldung sagt, was erwartet wird. |
| `InvalidArgumentException` | `\InvalidArgumentException` | Ein Wert, den Eyrie nicht akzeptiert: ein nicht unterstützter Treiber, ein Parameter von rohem SQL, der kein Skalar ist, Entitäten verschiedener Klassen in einem `upsert()`, ein Ziel der falschen Klasse in `link()`, ein ungültiger Prozedurname, eine Seitengröße unter 1. | Korrigiere den übergebenen Wert: Die Meldung nennt ihn. |
| `RuntimeException` | `\RuntimeException` | Ein Fehler der Umgebung, etwa ein Cache-Verzeichnis, in das nicht geschrieben werden kann. | Korrigiere die Umgebung, etwa die Berechtigungen des Cache-Verzeichnisses. |

## Fehler der Datenbank

Eyrie prüft nicht, was die Datenbank prüft. Eine verletzte Constraint löst die `\PDOException` von PDO aus, mit dem SQLSTATE in `getCode()` und der Meldung der Datenbank:

| Problem | PostgreSQL | MySQL, MariaDB | SQLite |
|---|---|---|---|
| Doppelter Primärschlüssel oder eindeutiger Wert | `23505` | `23000` | `23000` |
| Fremdschlüssel, der auf keine Zeile verweist, oder Zeile, auf die noch verwiesen wird | `23503` | `23000` | `23000` |
| `null` in einer `NOT NULL`-Spalte | `23502` | `23000` | `23000` |

Diese SQLSTATE-Werte werden von jeder Datenbank definiert ([PostgreSQL][pg-errors], [MySQL][mysql-errors]). Unter MySQL, MariaDB und SQLite enthält `$e->errorInfo[1]` die genaue Fehlernummer des Treibers.

```php
try {
    $db->insert(new User('ada@example.com'));
} catch (\PDOException $e) {
    if ('23505' === $e->getCode()) {   // PostgreSQL
        // the email is taken
    } else {
        throw $e;
    }
}
```

Um den Fehler zu vermeiden, statt ihn abzufangen, lässt [`insertMissing()`](writes.md#über-einen-eindeutigen-schlüssel-einfügen-oder-aktualisieren) die bestehenden Zeilen unverändert.

## Fehlerbehebung

### "Typed property ... must not be accessed before initialization"

```
Error: Typed property App\Entity\Order::$user must not be accessed before initialization
```

Dieser `\Error` stammt von PHP, nicht von Eyrie. Der Eigenschaft wurde nie ein Wert gegeben. Drei Ursachen sind häufig:

- **Eine nicht geladene Relation.** Eyrie lädt eine Relation nie von selbst: Füge sie der Abfrage mit `include(fn(Order $o) => $o->user)` hinzu. Siehe [Relationen laden](relations.md#relationen-laden).
- **Ein vor dem Einfügen gelesener Primärschlüssel.** Eine generierte id erhält ihren Wert von `insert()`.
- **Eine von der Datenbank gefüllte Spalte.** Eine beim Einfügen uninitialisiert gelassene Eigenschaft erhält in der Zeile den Standardwert ihrer Spalte, bleibt im Objekt aber uninitialisiert. Gib ihr in PHP einen Wert, markiere sie mit `#[Generated]`, um sie zurückzulesen, oder lade die Entität erneut.

### "lambdas have the same signature on lines ..."

```
2 lambdas have the same signature on lines 42-42 of src/Repository/OrderQueries.php: put them on separate lines
```

PHP gibt nur die Zeile einer Closure an, nicht ihre Spalte. Wenn zwei Abfragen in einer Zeile Closures mit demselben Operator, denselben Parametern und Variablen haben, kann Eyrie nicht erkennen, welche läuft. Schreibe jeden Aufruf der Abfrage in eine eigene Zeile oder überlasse das der [Regel für PHP-CS-Fixer oder Rector](code-tools.md#php-cs-fixer).

### "has a #[Tenant]: choose it with forTenant()"

```
App\Entity\Invoice has a #[Tenant]: choose it with forTenant(), or read every tenant with allTenants()
```

Eine `Eyrie\Exception\LogicException`. Die Entität hat ein `#[Tenant]`, und der Datenbank wurde nicht mitgeteilt, welchen Mandanten sie lesen oder schreiben soll. Verwende die von `$db->forTenant($customer)` zurückgegebene Kopie oder `$db->allTenants()` für Administration und Befehle. Siehe [Mandanten](soft-delete-and-tenants.md#mandanten).

### "forUpdate() needs a transaction"

```
forUpdate() needs a transaction: the rows would be unlocked at once
```

Eine `Eyrie\Exception\LogicException`, auch für `forShare()`. Eine Sperre dauert bis zum Ende der Transaktion: Außerhalb einer Transaktion würde sie mit der Anweisung enden. Führe die Abfrage und die Schreibvorgänge, die sich auf die Sperre verlassen, innerhalb von [`$db->transaction()`](writes.md#transaktionen) aus.

### "This ... is a reference"

```
This App\Entity\Customer is a reference: only its primary key is known, load it to read the rest
```

Eine `Eyrie\Exception\LogicException`. Das Objekt stammt von [`$db->reference()`](writes.md#auf-eine-entität-verweisen-ohne-sie-zu-laden), das nur den Primärschlüssel kennt. Lade die Entität mit einer Abfrage, wenn du ihre anderen Eigenschaften brauchst.

### "has no primary key value: insert it first"

```
App\Entity\User has no primary key value: insert it first
```

Eine `Eyrie\Exception\LogicException`. Die Entität wurde an `update()`, `delete()` oder als Relation übergeben, bevor sie eingefügt wurde. Füge sie zuerst ein oder im selben `insert()`-Aufruf wie die Entitäten, die auf sie verweisen.

### Ein Fremdschlüssel wurde nach update() zu NULL

Es wird kein Fehler geworfen. Die Entität wurde mit `include()` aus einer Datenbank gelesen, in der ein [Filter](queries.md#filter-für-jede-abfrage) oder ein [Mandant](soft-delete-and-tenants.md#mandanten) die verknüpfte Entität verbirgt, daher ist ihre Eigenschaft `null`. Danach wurde eine **Kopie** davon aktualisiert: ein `clone` oder eine Entität, die aus einer Session, einem Cache oder einer Queue zurückgeholt wurde. Eyrie schützt nur den Fremdschlüssel des Objekts, das die Abfrage zurückgegeben hat.

Schreibe die Kopie mit [`$db->track($copy)`](queries.md#eine-kopie-einer-entität-mit-einer-verborgenen-relation-aktualisieren), das nur die geänderten Spalten schreibt.

### Abfragen, die nach einem Deployment nicht zum Code passen

Nach einem Deployment oder einem Upgrade von Eyrie schlagen Abfragen mit einer unbekannten Spalte fehl oder sehen eine Änderung einer Entität nicht. In der Produktion (`autoReload` auf `false` gesetzt, wie es die Bridges außerhalb des Debug-Modus tun) wird eine übersetzte Closure aus dem Cache-Verzeichnis gelesen, ohne ihre Quelldatei zu prüfen. Ein von der vorherigen Version übrig gebliebener Cache behält das vorherige SQL.

Leere das Cache-Verzeichnis bei jedem Deployment und wärme es dann auf: `bin/console cache:clear` mit Symfony, `php artisan optimize:clear` und danach `php artisan optimize` mit Laravel, oder lösche das an `new Database()` übergebene Verzeichnis und rufe [`$db->warm()`](runtimes.md#den-cache-aufwärmen) auf.

### "Cannot write in the cache directory"

Eine `Eyrie\Exception\RuntimeException`. Der Benutzer, der PHP ausführt, kann im an `new Database()` übergebenen Cache-Verzeichnis keine Dateien erstellen. Korrigiere seine Berechtigungen oder wähle ein anderes Verzeichnis.

### "eyrie.php must return the migrations"

```
No eyrie.php in /app: run the commands from the directory of this file, which ends with return new Eyrie\Schema\Migrations($database, __DIR__.'/migrations', [__DIR__.'/src']);
/app/eyrie.php must return the migrations: return new Eyrie\Schema\Migrations($database, __DIR__.'/migrations', [__DIR__.'/src']);
```

`vendor/bin/eyrie` sucht im aktuellen Verzeichnis eine Datei `eyrie.php`, die ein `Migrations`-Objekt per `return` zurückgeben muss. Führe den Befehl im Wurzelverzeichnis des Projekts aus und prüfe, dass die Datei mit `return new Migrations(...)` endet. Siehe [Ohne Framework](migrations.md#ohne-framework).

### "Eyrie needs the character set utf8mb4"

```
Eyrie needs the character set utf8mb4: add charset=utf8mb4 to the DSN of the connection
```

Eine `Eyrie\Exception\LogicException`, unter MySQL und MariaDB. Füge dem DSN `charset=utf8mb4` hinzu: `mysql:host=localhost;dbname=app;charset=utf8mb4`. Die URLs der Symfony- und Laravel-Bridges fügen es bereits hinzu. Siehe [MySQL und MariaDB](mysql.md).

### "The connection uses the driver ..."

Eyrie hat seinen SQL-Dialekt für eine Datenbank gewählt, und die Verbindung gehört zu einer anderen. Zwei Meldungen:

```
The connection uses the driver mysql, not pgsql: the driver is only needed with a closure
```

Eine `Eyrie\Exception\InvalidArgumentException` aus dem Konstruktor: Ein `\PDO` wurde mit einem Argument `driver:` übergeben, das davon abweicht. Entferne das Argument, da der Treiber aus der Verbindung gelesen wird.

```
The connection uses the driver mysql: give it to the constructor, new Database(..., driver: 'mysql'). In Symfony or Laravel, use a URL of this database, such as mariadb:// or ?serverVersion=11.8-MariaDB
```

Eine `Eyrie\Exception\LogicException` bei der ersten Anweisung: Die Verbindung wird von einer Closure geöffnet, und das Argument `driver:` fehlt (es ist standardmäßig `pgsql`) oder ist falsch. Gib den Treiber der Verbindung an: `pgsql`, `mysql`, `mariadb` oder `sqlite`. Für einen MariaDB-Server ist der Treiber `mariadb`, nicht `mysql`.

### Deadlocks unter MySQL und MariaDB

Eine Anweisung löst eine `Eyrie\Exception\TransactionCancelledException` aus, deren SQLSTATE `40001` ist: `The database cancelled the transaction after a deadlock: run it again from its beginning`. MySQL und MariaDB haben die gesamte Transaktion zurückgerollt. Fange den Fehler außerhalb von `$db->transaction()` ab und führe die gesamte Transaktion erneut aus: siehe [das Beispiel für die Wiederholung](writes.md#deadlocks-unter-mysql-und-mariadb). Die Zeilen in jeder Transaktion in derselben Reihenfolge zu sperren, macht Deadlocks seltener.

[pg-errors]: https://www.postgresql.org/docs/current/errcodes-appendix.html
[mysql-errors]: https://dev.mysql.com/doc/mysql-errors/8.4/en/server-error-reference.html
