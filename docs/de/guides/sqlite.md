---
title: SQLite
description: "Eyrie auf SQLite verwenden, für eine kleine Anwendung oder für Tests ohne Server."
source_blob: 5381bbdbff54
---

Eyrie läuft auf SQLite 3.40 oder neuer, mit der Erweiterung `pdo_sqlite`. Die Entitäten und die Closures sind dieselben wie auf PostgreSQL und bedeuten dasselbe:

```php
use Eyrie\Database;

$db = new Database(\PDO::connect('sqlite::memory:'), __DIR__.'/var/eyrie');
$db = new Database(\PDO::connect('sqlite:'.__DIR__.'/var/app.db'), __DIR__.'/var/eyrie');
```

Wenn eine Closure die Verbindung öffnet, gib den Driver an:

```php
$db = new Database(fn() => \PDO::connect('sqlite:app.db'), __DIR__.'/var/eyrie', driver: 'sqlite');
```

In einem Framework kommt der Driver aus der Konfiguration: eine URL `sqlite:///%kernel.project_dir%/var/app.db` für [Symfony](symfony.md), eine `sqlite`-Verbindung für [Laravel](laravel.md).

## Tests ohne Server

`createTables()` legt die Tabellen der Entitäten an, ohne Migrationen. Das funktioniert auch auf PostgreSQL:

```php
protected function setUp(): void
{
    $this->db = new Database(\PDO::connect('sqlite::memory:'), sys_get_temp_dir().'/eyrie-tests');
    $this->db->createTables([__DIR__.'/../src/Entity']);
}
```

In Symfony setzt du die URL der Testumgebung:

```yaml
# config/packages/eyrie.yaml
when@test:
    eyrie:
        url: 'sqlite:///:memory:'
```

Eine Datenbank im Speicher endet mit ihrer Verbindung. Der Test-Client von Symfony öffnet für jede Anfrage eine neue: Rufe `$client->disableReboot()` auf, oder verwende eine Datei.

Diese Tests sind ein schneller erster Schritt. Behalte einige auf der Datenbank der Produktion, wie der nächste Abschnitt erklärt.

## Was sich von PostgreSQL unterscheidet

- **Funktionen:** Was SQLite fehlt, erledigt PHP, aufgerufen aus der Abfrage: `mb_strtolower()`, `format()`, `modify()`. Eine solche Bedingung verwendet keinen Index.
- **`#[SqlFunction]`:** Die Abfrage führt den PHP-Rumpf der [Funktion](database.md#funktionen-in-closures) aus, nicht die der Datenbank. Ein Rumpf, der eine Ausnahme wirft, lässt die Abfrage fehlschlagen.
- **Datumswerte** sind Texte in UTC, `2026-12-16 10:00:00.000000+00:00`, damit ihre Reihenfolge die der Zeit ist. Schreibe sie so, wenn du Zeilen ohne Eyrie einfügst.
- **`NUMERIC`-Spalten** sind Gleitkommazahlen: Speichere einen genauen Betrag als `int` in Cent.
- **Längen** werden nicht geprüft: Ein `VARCHAR(50)` nimmt einen längeren Text an.
- **Die Sortierung von Texten** folgt den Codes der Zeichen, wie in PHP, und nicht dem Alphabet einer Sprache.
- **Eine Division durch null** ergibt `null`, während PostgreSQL einen Fehler wirft.
- **`forUpdate()` und `forShare()`** haben keine Wirkung: Nur eine Verbindung schreibt gleichzeitig, und eine Transaktion, die einen inzwischen geänderten Wert gelesen hat, kann nicht schreiben. `skipLocked: true` und `noWait: true` werfen eine Ausnahme.
- **`insert()`** führt für jede Entität eine Anweisung aus, in einer Transaktion: etwa 50 ms für 1.000 Entitäten.

SQLite hat keinen gespeicherten Code. Die [Trigger](database.md), die Prozeduren, die Funktionen, die Zeilen zurückgeben, `#[Generated]` ohne Ausdruck und die Option `using` eines Index werden abgelehnt.

## Die Tabellen ändern

Die [Migrationen](migrations.md) werden wie auf PostgreSQL erzeugt und geprüft. SQLite kann die meisten Spalten nicht ändern: Die Migration legt die Tabelle unter einem anderen Namen an, kopiert ihre Zeilen und ersetzt dann die vorherige. Die Spalten, Indizes, Trigger und Fremdschlüssel, die die Entität nicht kennt, bleiben erhalten.

- **`-- eyrie: foreign-keys-off`** am Anfang einer solchen Datei schaltet die Fremdschlüssel während der Ausführung ab. Sonst würde SQLite die Zeilen löschen, die auf die Tabelle verweisen. Sie werden am Ende geprüft: Eine Zeile, die auf nichts verweist, bricht die Migration ab. Behalte diese Zeile, und füge sie deinen eigenen Dateien hinzu, die eine Tabelle löschen.
- **Eine Bedingung, die Eyrie nicht schreibt,** etwa `CHECK`, wird gemeldet, und die Anweisungen bleiben ein Kommentar: Vervollständige sie.
- **Die Tabellen eines anderen Werkzeugs,** etwa [Doctrine](doctrine.md), werden auf dieselbe Weise umgewandelt. Ihre Datumswerte werden in der Zeitzone von PHP gelesen.
