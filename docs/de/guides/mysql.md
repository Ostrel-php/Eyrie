---
title: MySQL und MariaDB
description: "Eyrie unter MySQL 8.4 oder MariaDB 10.11 oder neuer betreiben: Verbindung, Texte, Datumswerte, Migrationen, Trigger und Prozeduren."
source_blob: 4df15257f1bd
---

Eyrie läuft unter MySQL 8.4 oder neuer und unter MariaDB 10.11 oder neuer, mit der Erweiterung `pdo_mysql`. Die Entitäten und die Closures sind dieselben wie unter PostgreSQL und bedeuten dasselbe:

```php
use Eyrie\Database;

$pdo = \PDO::connect('mysql:host=localhost;dbname=app;charset=utf8mb4', 'app', 'secret', [
    \Pdo\Mysql::ATTR_FOUND_ROWS => true,
    \Pdo\Mysql::ATTR_MULTI_STATEMENTS => false,
]);
$db = new Database($pdo, __DIR__.'/var/eyrie');
```

- **`charset=utf8mb4`** ist erforderlich: Eyrie lehnt eine Verbindung mit einem anderen Zeichensatz mit einer `Eyrie\Exception\LogicException` ab.
- **`ATTR_FOUND_ROWS`** sorgt dafür, dass `update()` die Anzahl der gefundenen Zeilen zurückgibt, wie unter PostgreSQL, und nicht nur die der Zeilen, deren Werte sich ändern.
- **`ATTR_MULTI_STATEMENTS => false`** wird empfohlen: Bei mehreren Anweisungen in einem Text würde PDO nur die Fehler der ersten melden.

Diese Einstellungen spielen nur ohne Framework eine Rolle. Das [Symfony](symfony.md)-Bundle und der [Laravel](laravel.md)-Service-Provider öffnen die Verbindung bereits mit `charset=utf8mb4`, `ATTR_FOUND_ROWS` und `ATTR_MULTI_STATEMENTS => false`: siehe [Von den Integrationen gesetzte PDO-Optionen](configuration.md#von-den-integrationen-gesetzte-pdo-optionen).

Wenn eine Closure die Verbindung öffnet, nenne den Treiber. Ohne ihn wird die Closure als PostgreSQL-Verbindung gelesen, und die erste Anweisung löst `Eyrie\Exception\LogicException` aus:

```php
$db = new Database(fn() => \PDO::connect('mysql:...'), __DIR__.'/var/eyrie', driver: 'mysql');
```

In einem Framework stammt all das aus der Konfiguration: eine URL `mysql://app:secret@localhost:3306/app` für [Symfony](symfony.md), eine `mysql`-Verbindung für [Laravel](laravel.md). Der Query-String einer URL wird ignoriert: `?charset=` hat keine Wirkung, da die Integrationen immer `utf8mb4` verwenden.

Eyrie ändert die Sitzung seiner Verbindung: Strict Mode, UTC und Namen zwischen doppelten Anführungszeichen, wie in Standard-SQL. Teile diese Verbindung nicht mit Code, der Texte zwischen doppelte Anführungszeichen schreibt.

**Für MariaDB** nennst du den Treiber `mariadb`: im Konstruktor, in einer `mariadb://`-URL oder mit einer `mariadb`-Verbindung von Laravel. Eine `mysql://`-URL mit `serverVersion=11.8.10-MariaDB`, wie für Doctrine, funktioniert ebenfalls. Eyrie löst eine Exception aus, wenn der Server nicht der ist, den der Treiber nennt: `Eyrie\Exception\InvalidArgumentException` im Konstruktor für ein `PDO`-Objekt, `Eyrie\Exception\LogicException` bei der ersten Anweisung für eine Closure.

## Texte

Standardmäßig ignoriert MySQL Groß- und Kleinschreibung sowie Akzente: `'ada' = 'ÀDA'`. Die von Eyrie erstellten Tabellen vergleichen Texte exakt, wie PHP, mit der Kollation `utf8mb4_0900_bin` oder `utf8mb4_nopad_bin` unter MariaDB. Das gilt auch für Gruppen und Unique-Constraints.

Ein `string` ist ein `LONGTEXT`. In einem Schlüssel, einem Index, einer Unique-Constraint oder einem Fremdschlüssel ist er ein `VARCHAR(255)`, weil MySQL nur einen Text begrenzter Größe indiziert. `#[Column]` gibt eine andere Größe an:

```php
#[Entity(table: 'customers')]
#[Index('name')]
final class Customer
{
    public private(set) int $id;

    public string $name;                                             // VARCHAR(255): indexed

    #[Unique, Column(type: 'VARCHAR(100)')]
    public string $email;                                            // VARCHAR(100)

    #[Column(type: 'VARCHAR(50) COLLATE utf8mb4_unicode_ci')]
    public string $city;                                             // ignores case and accents

    public string $notes;                                            // LONGTEXT
}
```

Ein längerer Text wird abgelehnt, nie abgeschnitten. Für `#[Index(expression: 'lower(email)')]` gibst du der Spalte einen `VARCHAR`-Typ.

## Was sich von PostgreSQL unterscheidet

- **Datumswerte** sind `DATETIME(6)`-Spalten in UTC. Schreibe sie so, wenn du Zeilen ohne Eyrie einfügst.
- **Zeitzonen:** `format()`, `modify()` und `setTimezone()` benötigen die Zeitzonen des Servers, wenn die von PHP nicht UTC ist. Lade sie einmal, mit `mariadb-tzinfo-to-sql` unter MariaDB:

```bash
mysql_tzinfo_to_sql /usr/share/zoneinfo | mysql --user=root --password mysql
```

- **Eine Zahl, die mit einem Text verglichen wird:** MySQL allein befindet, dass `'1abc'` gleich `1` und `'abc'` gleich `0` ist. Eyrie vergleicht die Texte und lehnt für eine Zahlenspalte einen Text ab, der keine Zahl ist.
- **Schlüssel:** Ein durch einen Standardwert berechneter Schlüssel, etwa `(UUID())`, kann nicht zurückgelesen werden. Gib ihn in PHP an.
- **`#[Generated]`:** Die Werte werden durch eine zusätzliche Abfrage pro Entität zurückgelesen.
- **Fremdschlüssel** werden sofort geprüft und nicht am Ende der Transaktion. Füge zwei Entitäten, die aufeinander verweisen, eine ohne die andere ein und aktualisiere dann.
- **`foreach` über eine Abfrage:** Der Treiber hält das gesamte Ergebnis im Speicher, etwa 5 MB für 100.000 Zeilen mit drei Spalten.
- **Eine Division durch null** ergibt in einer Abfrage `null`, wo PostgreSQL eine Exception auslöst.
- **JSON:** `->>` benötigt in [`#[SqlFunction]`](types.md#json) eine andere Syntax:

```php
#[SqlFunction(expression: "JSON_UNQUOTE(JSON_EXTRACT({0}, CONCAT('$.', {1})))")]
public static function text(array $json, string $key): ?string
```

`from(function: ...)` und die Optionen `where` und `using` eines Index werden abgelehnt.

## Was sich unter MariaDB unterscheidet

- **Berechnete Werte:** Die Schlüssel und die Werte von `#[Generated]` werden von `insert()` selbst zurückgegeben, auch für einen Schlüssel wie `(UUID())`.
- **Indizes:** Einen Index auf einen Ausdruck gibt es nicht. Gib den Ausdruck einer Eigenschaft, `#[Generated('lower(email)')]`, und indiziere diese Eigenschaft.
- **`forUpdate()` und `forShare()`** sperren auch die über `include()` oder eine Relation gelesenen Zeilen. `forShare()` wird als `LOCK IN SHARE MODE` geschrieben.
- **JSON** wird als Text gespeichert, mit der Reihenfolge seiner Schlüssel. Zwei Werte werden dennoch ohne diese Reihenfolge verglichen.

## Die Tabellen ändern

Die [Migrationen](migrations.md) werden wie unter PostgreSQL generiert und geprüft, mit diesen Unterschieden:

- **Eine fehlgeschlagene Migration wird nicht abgebrochen:** MySQL committet nach jedem `CREATE` und `ALTER`. `eyrie:migrations:status` zeigt sie als `failed` an. Korrigiere die Datei ab der fehlgeschlagenen Anweisung und führe dann `eyrie:migrations:run` aus: Es setzt dort fort.
- **Bei bestehenden Tabellen** werden die Typen beibehalten, die dieselben Werte aufnehmen, etwa `INT` oder `DATETIME`. Die Texte, die Groß- und Kleinschreibung ignorieren, werden umgewandelt: Prüfe zuerst die eindeutigen Werte und nenne die Kollation der Spalten, die unverändert bleiben sollen. Jedes `MODIFY COLUMN` kopiert die Tabelle: Fasse sie bei einer großen Tabelle in einem `ALTER TABLE` zusammen.
- **`createTables()`** kann nicht in einer Transaktion laufen: Es löst `Eyrie\Exception\LogicException` aus, da MySQL die Transaktion beim Erstellen einer Tabelle committen würde. Siehe [Testen](testing.md).
- **Eine persistente Verbindung** behält die temporären Tabellen und die Variablen der vorherigen Anfrage.

## Funktionen, Prozeduren und Trigger

Sie funktionieren wie in [Funktionen und Trigger](database.md), mit dem SQL von MySQL in den Dateien. Eine Funktion oder Prozedur wird so geschrieben, wie sie ist, ohne `DELIMITER`:

```sql
-- database/initials.sql
CREATE FUNCTION initials(name TEXT) RETURNS TEXT DETERMINISTIC
BEGIN
    RETURN UPPER(LEFT(name, 2));
END
```

Ein Trigger von MySQL enthält seinen eigenen Code: `function` nennt die Datei seines Rumpfs.

```php
#[Trigger(before: ['insert', 'update'], function: 'set_line_total')]
```

```sql
-- database/set_line_total.sql
SET NEW.total = NEW.unit_price * NEW.quantity
```

- Für jede Operation wird ein Trigger erstellt, benannt nach der Tabelle: `order_lines_set_line_total_insert`.
- Die Optionen `when` und `each: 'statement'` und die Operation `truncate` werden abgelehnt: Schreibe die Bedingung mit `IF` in den Rumpf.
- **Rechte:** Mit seinem standardmäßig aktivierten Binärlog lässt MySQL nur einen Administrator eine Funktion oder einen Trigger erstellen. Führe die Migrationen mit einem solchen Benutzer aus oder aktiviere `log_bin_trust_function_creators`. Prozeduren benötigen kein solches Recht.
