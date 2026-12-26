---
title: SQLite
description: "Eyrie unter SQLite betreiben, für eine kleine Anwendung oder für Tests ohne Server."
source_blob: f87954639da4
---

Eyrie läuft unter SQLite 3.40 oder neuer, mit der Erweiterung `pdo_sqlite`. Die Entitäten und die Closures sind dieselben wie unter PostgreSQL und bedeuten dasselbe:

```php
use Eyrie\Database;

$db = new Database(\PDO::connect('sqlite::memory:'), __DIR__.'/var/eyrie');
$db = new Database(\PDO::connect('sqlite:'.__DIR__.'/var/app.db'), __DIR__.'/var/eyrie');
```

Wenn eine Closure die Verbindung öffnet, nenne den Treiber:

```php
$db = new Database(fn() => \PDO::connect('sqlite:'.__DIR__.'/var/app.db'), __DIR__.'/var/eyrie', driver: 'sqlite');
```

Ohne `driver: 'sqlite'` wird die Closure als PostgreSQL-Verbindung gelesen, und die erste Anweisung löst `Eyrie\Exception\LogicException` aus. Baue den Pfad der Datei aus `__DIR__` auf: Ein relativer Pfad wie `sqlite:app.db` wird vom aktuellen Arbeitsverzeichnis des Prozesses aus aufgelöst, das sich zwischen einer Web-Anfrage, einem Befehl und einem Test unterscheidet.

In einem Framework stammt der Treiber aus der Konfiguration: eine URL `sqlite:///%kernel.project_dir%/var/app.db` für [Symfony](symfony.md), eine `sqlite`-Verbindung für [Laravel](laravel.md). Eine URL mit drei Schrägstrichen enthält einen relativen Pfad und eine mit vier Schrägstrichen einen absoluten Pfad: siehe [Verbindungs-URLs](configuration.md#verbindungs-urls).

## Tests ohne Server

`createTables()` erstellt die Tabellen der Entitäten ohne Migrationen. Es funktioniert auch unter PostgreSQL, MySQL und MariaDB. Es löst `Eyrie\Exception\LogicException` aus, wenn in den angegebenen Pfaden keine Entität gefunden wird:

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

Lege in Symfony die URL der Testumgebung fest:

```yaml
# config/packages/eyrie.yaml
when@test:
    eyrie:
        url: 'sqlite:///:memory:'
```

Eine Datenbank im Speicher endet mit ihrer Verbindung. Der Test-Client von Symfony öffnet für jede Anfrage eine neue: Rufe `$client->disableReboot()` auf oder verwende eine Datei.

Diese Tests sind ein schneller erster Schritt. Behalte einige auf der Datenbank der Produktion, wie der nächste Abschnitt erläutert. [Testen](testing.md) beschreibt die anderen Möglichkeiten, etwa eine Transaktion, die nach jedem Test zurückgerollt wird.

## Was sich von PostgreSQL unterscheidet

- **Funktionen:** Was SQLite fehlt, erledigt PHP, aus der Abfrage aufgerufen: `mb_strtolower()`, `format()`, `modify()`. Eine solche Bedingung verwendet keinen Index.
- **`#[SqlFunction]`:** Die Abfrage führt den PHP-Rumpf der [Funktion](database.md#funktionen-in-closures) aus und nicht den der Datenbank. Ein Rumpf, der eine Exception auslöst, lässt die Abfrage fehlschlagen.
- **Datumswerte** sind Texte in UTC, `2026-12-16 10:00:00.000000+00:00`, damit sie in zeitlicher Reihenfolge sortiert werden. Schreibe sie so, wenn du Zeilen ohne Eyrie einfügst.
- **`NUMERIC`-Spalten** sind Gleitkommazahlen: Speichere einen exakten Betrag als `int` in Cent.
- **Größen** werden nicht geprüft: Ein `VARCHAR(50)` akzeptiert einen längeren Text.
- **Sortierungen von Texten** folgen den Codes der Zeichen, wie in PHP, und nicht dem Alphabet einer Sprache.
- **Eine Division durch null** ergibt `null`, wo PostgreSQL eine Exception auslöst.
- **`forUpdate()` und `forShare()`** haben keine Wirkung: Es schreibt immer nur eine Verbindung, und eine Transaktion, die einen inzwischen geänderten Wert gelesen hat, kann nicht schreiben. `skipLocked: true` und `noWait: true` lösen eine Exception aus.
- **`insert()`** führt für jede Entität eine Anweisung aus, in einer Transaktion: etwa 50 ms für 1.000 Entitäten.

SQLite hat keinen gespeicherten Code. Die [Trigger](database.md), die Prozeduren, die Funktionen, die Zeilen zurückgeben, `#[Generated]` ohne Ausdruck und die Option `using` eines Index werden abgelehnt.

## Die Tabellen ändern

Die [Migrationen](migrations.md) werden wie unter PostgreSQL generiert und geprüft. SQLite kann die meisten Spalten nicht ändern: Die Migration erstellt die Tabelle unter einem anderen Namen, kopiert ihre Zeilen und ersetzt dann die vorherige. Die Spalten, Indizes, Trigger und Fremdschlüssel, die die Entität nicht kennt, bleiben erhalten.

- **`-- eyrie: foreign-keys-off`** am Anfang einer solchen Datei deaktiviert die Fremdschlüssel, während sie läuft. Andernfalls würde SQLite die Zeilen löschen, die auf die Tabelle verweisen. Sie werden am Ende geprüft: Eine Zeile, die auf nichts verweist, bricht die Migration ab. Behalte diese Zeile bei und füge sie deinen eigenen Dateien hinzu, die eine Tabelle löschen.
- **Ein Constraint, den Eyrie nicht geschrieben hat,** etwa ein `CHECK` ohne [`#[Check]`](migrations.md#check-constraints), wird gemeldet, und die Anweisungen bleiben in einem Kommentar: Vervollständige sie.
- **Die Tabellen eines anderen Werkzeugs,** etwa von [Doctrine](doctrine.md), werden auf dieselbe Weise umgewandelt. Ihre Datumswerte werden in der Zeitzone von PHP gelesen.
