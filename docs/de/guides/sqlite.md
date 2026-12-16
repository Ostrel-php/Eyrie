---
title: SQLite
description: "Eyrie auf SQLite verwenden, für eine kleine Anwendung oder für Tests ohne Server."
source_blob: e27cfe3ab46a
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
- **`forUpdate()`** hat keine Wirkung: Nur eine Verbindung schreibt gleichzeitig, und eine Transaktion, die einen inzwischen geänderten Wert gelesen hat, kann nicht schreiben. `forUpdate(skipLocked: true)` wirft eine Ausnahme.
- **`insert()`** führt für jede Entität eine Anweisung aus, in einer Transaktion: etwa 50 ms für 1.000 Entitäten.

SQLite hat keinen gespeicherten Code. Die [Trigger](database.md), die Prozeduren, die Funktionen, die Zeilen zurückgeben, `#[Generated]` ohne Ausdruck und die Option `using` eines Index werden abgelehnt.

## Die Tabellen ändern

Für SQLite werden keine Migrationen erzeugt, da es die meisten Spalten ändert, indem es die Tabelle neu anlegt. `eyrie:schema:check` sagt, was der Datenbank fehlt, und `eyrie:migrations:run` führt die Dateien aus, die du im Verzeichnis der [Migrationen](migrations.md) schreibst.
