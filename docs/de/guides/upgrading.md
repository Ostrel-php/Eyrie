---
title: Upgrade
description: "Was nach jedem Update von Eyrie zu tun ist und welche Änderungen beim Upgrade von 0.12 zu prüfen sind."
source_blob: be84e19f4352
---

Diese Seite beschreibt, was nach einem Update von Eyrie zu tun ist, und listet die Änderungen auf, die eine Anpassung deines Codes erfordern können. Das [Changelog][changelog] listet jede Änderung jeder Version auf.

## Nach jedem Update

1. **Lies das Changelog** jeder Version zwischen deiner und der neuen. Die Änderungen, die deinen Code brechen können, stehen unter „Changed“ und „Removed“, mit der vorzunehmenden Anpassung.
2. **Leere und wärme den Cache** der übersetzten Abfragen auf. Das Format der kompilierten Dateien kann sich in jeder Version ändern, und eine neue Version kann eine Closure anders übersetzen.
   - Symfony: `bin/console cache:clear`, das den Cache auch aufwärmt.
   - Laravel: `php artisan optimize:clear`, dann `php artisan optimize`.
   - Ohne Framework: Lösche die Dateien des Cache-Verzeichnisses und rufe dann `$db->warm()` auf: siehe [Cache und Laufzeitumgebungen](runtimes.md#ohne-framework).
3. **Prüfe die Abfragen und das Schema** in der CI: `eyrie:lint` (Symfony) oder `eyrie:warm` (Laravel), dann `eyrie:schema:check`. Eine neue Version kann eine Spalte anders indizieren oder typisieren: Wenn `eyrie:schema:check` fehlschlägt, generiere eine Migration und prüfe sie. Siehe [Migrationen](migrations.md).

## Kompatibilitätsregeln

Die öffentliche API ist das, was die Dokumentation beschreibt, aufgelistet in [ADR 0014][adr-0014]. Die mit `@internal` markierten Klassen und Methoden gehören nicht dazu, ebenso wenig das generierte SQL, der Inhalt des Cache-Verzeichnisses, das Profiler-Panel und die Fehlermeldungen.

- **Vor 1.0** kann eine Minor-Version, etwa 0.13, die öffentliche API brechen. Jeder Bruch wird im Changelog unter „Changed“ oder „Removed“ aufgeführt.
- **Ab 1.0** bricht eine Minor- oder Patch-Version nichts. Eine Funktion wird mindestens eine Minor-Version lang als veraltet markiert, bevor sie in einer Major-Version entfernt wird, und jede Major-Version wird von einer Datei `UPGRADE-x.0.md` begleitet.

Um vor 1.0 bei einer Minor-Version zu bleiben, fordere sie mit einer Tilde an: `composer require ostrel-php/eyrie:~0.12.2` akzeptiert 0.12.x und lehnt 0.13 ab.

## Von 0.12 zur nächsten Version

Diese Änderungen stehen im Abschnitt `[Unreleased]` des Changelogs und werden Teil der nächsten Version sein.

### Exceptions

Jede Exception, die Eyrie auslöst, implementiert nun `Eyrie\Exception\EyrieException`. Falsche Verwendungen lösen `Eyrie\Exception\LogicException` oder `Eyrie\Exception\InvalidArgumentException` aus, die `\LogicException` und `\InvalidArgumentException` erweitern.

- **Bestehende `catch`-Blöcke funktionieren weiterhin:** `catch (\LogicException $e)` und `catch (\InvalidArgumentException $e)` fangen diese Exceptions weiterhin ab.
- **`catch (EyrieException $e)`** fängt nun jede Exception von Eyrie ab. Es fängt nicht die Fehler von PDO und der Datenbank ab, die `\PDOException` bleiben.
- **Ein Deadlock, der unter MySQL eine Transaktion abbricht,** löst `Eyrie\Exception\TransactionCancelledException` aus, die `\PDOException` erweitert.

Siehe [Fehler](errors.md) und die [API-Referenz](../api/exceptions.md).

### An `new Database()` übergebener Treiber

`new Database()` löst nun `Eyrie\Exception\InvalidArgumentException` aus, wenn sein `driver` von dem eines direkt übergebenen `PDO`-Objekts abweicht. Das Argument wurde bisher ignoriert.

```php
use Eyrie\Database;

// throws now: the connection is PostgreSQL
new Database(\PDO::connect('pgsql:host=localhost;dbname=app'), __DIR__.'/var/eyrie', driver: 'mysql');

// with a PDO object, leave the driver out: it is read from the connection
new Database(\PDO::connect('pgsql:host=localhost;dbname=app'), __DIR__.'/var/eyrie');
```

Mit einer Closure ändert sich nichts: Der Treiber ist weiterhin standardmäßig `pgsql`, und eine Closure, die eine Verbindung eines anderen Treibers öffnet, löst bei der ersten Anweisung `Eyrie\Exception\LogicException` aus.

### Schreibvorgänge mehrerer Entitäten in einer Transaktion

`insert()`, `update()`, `delete()`, `softDelete()` und `restore()` mit mehreren Entitäten sowie `Tracker::save()` laufen in einer Transaktion: Alle Entitäten werden geschrieben oder keine. Bisher konnte unter PostgreSQL und MySQL ein Fehler in einer späteren Anweisung einen Teil der Entitäten geschrieben zurücklassen.

- Code, der den Fehler abfing, um die bereits geschriebenen Entitäten zu behalten, muss sie nun in einzelnen Aufrufen schreiben.
- Innerhalb deiner eigenen `$db->transaction()` verwenden die Schreibvorgänge einen Savepoint: Das Verhalten deiner Transaktion ändert sich nicht.

Siehe [Schreiben](writes.md#transaktionen).

### Interne Konstruktoren

Die Konstruktoren von `Query` und `Tracker` sowie `UntranslatableExpression::at()` sind intern. Erstelle eine Abfrage mit `$db->from()` und einen Tracker mit `$db->track()`. Code, der `new Query(...)` oder `new Tracker(...)` aufrief, muss diese Methoden verwenden.

### `wherePath()` mit einem unbekannten Operator

`wherePath()` mit einem nicht existierenden Operator löst `Eyrie\Exception\InvalidArgumentException` aus. Bisher löste es einen `\UnhandledMatchError` aus. Ersetze ein `catch (\UnhandledMatchError $e)` darum herum, falls du eines hast.

## Innerhalb von 0.12

0.12.0 und 0.12.1 sind zurückgezogen: Ihre Tags zeigten auf Commits, die aus der Historie entfernt wurden. 0.12.2 enthält denselben Code wie 0.12.1. Fordere `~0.12.2` an.

Gegenüber 0.11 haben die 0.12-Versionen diese Verhaltensweisen geändert:

- **`upsert()` und `insertMissing()` lehnen eine Entität mit `#[SoftDelete]` ab,** deren gelöschte Zeile zum Schlüssel passen würde. Ein Aufruf mit einer Entität läuft ebenfalls in einer Transaktion.
- **Mandanten:** Die Joins von `orderByPath()`, `wherePath()`, Filtern und gefiltertem `include()` haben die Bedingung des Mandanten. `orderByPath()` oder `wherePath()` über eine gefilterte Entität löst eine Exception aus, wie es eine Closure tut. `link()` und `unlink()` lehnen eine Entität oder ein Ziel eines anderen Mandanten ab.
- **MySQL und MariaDB:** `update()` einer unveränderten Entität mit einem `#[Tenant]` löst auf einer ohne `ATTR_FOUND_ROWS` geöffneten Verbindung keine `Eyrie\Exception\StaleEntityException` mehr aus.
- **`Database::$compiler`** ist intern, wie seine Klasse: Nur seine `stats` dürfen gelesen werden.
- **Die kompilierten Closures haben sich geändert:** Leere und wärme den Cache beim Deployment auf.

[adr-0014]: https://github.com/Ostrel-php/Eyrie/blob/main/docs/adr/0014-public-api-and-compatibility.md
[changelog]: https://github.com/Ostrel-php/Eyrie/blob/main/CHANGELOG.md
