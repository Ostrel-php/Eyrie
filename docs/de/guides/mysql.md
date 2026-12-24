---
title: MySQL und MariaDB
description: "Eyrie auf MySQL 8.4 oder MariaDB 10.11, oder neuer, verwenden: Verbindung, Texte, Datumswerte, Migrationen, Trigger und Prozeduren."
source_blob: e384e419b5e4
---

Eyrie läuft auf MySQL 8.4 oder neuer und auf MariaDB 10.11 oder neuer, mit der Erweiterung `pdo_mysql`. Die Entitäten und die Closures sind dieselben wie auf PostgreSQL und bedeuten dasselbe:

```php
use Eyrie\Database;

$pdo = \PDO::connect('mysql:host=localhost;dbname=app;charset=utf8mb4', 'app', 'secret', [\Pdo\Mysql::ATTR_FOUND_ROWS => true]);
$db = new Database($pdo, __DIR__.'/var/eyrie');
```

- **`charset=utf8mb4`** ist Pflicht: Eyrie lehnt eine Verbindung mit einem anderen Zeichensatz ab.
- **`ATTR_FOUND_ROWS`** lässt `update()` die Anzahl der gefundenen Zeilen zurückgeben, wie auf PostgreSQL, und nicht nur die der geänderten.

Wenn eine Closure die Verbindung öffnet, gib den Driver an:

```php
$db = new Database(fn() => \PDO::connect('mysql:...'), __DIR__.'/var/eyrie', driver: 'mysql');
```

In einem Framework kommt all das aus der Konfiguration: eine URL `mysql://app:secret@localhost:3306/app` für [Symfony](symfony.md), eine `mysql`-Verbindung für [Laravel](laravel.md).

Eyrie ändert die Sitzung seiner Verbindung: strikter Modus, UTC und Namen in doppelten Anführungszeichen, wie im SQL-Standard. Teile diese Verbindung nicht mit Code, der Texte in doppelte Anführungszeichen setzt.

**Für MariaDB** gib den Driver `mariadb` an: im Konstruktor, in einer `mariadb://`-URL oder mit einer `mariadb`-Verbindung von Laravel. Eine `mysql://`-URL mit `serverVersion=11.8.10-MariaDB`, wie für Doctrine, funktioniert auch. Eyrie wirft eine Ausnahme, wenn der Server nicht der ist, den der Driver nennt.

## Texte

Standardmäßig ignoriert MySQL Groß-/Kleinschreibung und Akzente: `'ada' = 'ÀDA'`. Die von Eyrie angelegten Tabellen vergleichen Texte genau, wie PHP, mit der Collation `utf8mb4_0900_bin`, oder `utf8mb4_nopad_bin` auf MariaDB. Das gilt auch für Gruppen und Unique-Constraints.

Ein `string` ist ein `LONGTEXT`. In einem Schlüssel, einem Index, einem Unique-Constraint oder einem Fremdschlüssel ist er ein `VARCHAR(255)`, weil MySQL nur einen Text mit begrenzter Länge indiziert. `#[Column]` gibt eine andere Länge an:

```php
#[Entity(table: 'customers')]
#[Index('name')]
final class Customer
{
    public private(set) int $id;

    public string $name;                                             // VARCHAR(255): indiziert

    #[Unique, Column(type: 'VARCHAR(100)')]
    public string $email;                                            // VARCHAR(100)

    #[Column(type: 'VARCHAR(50) COLLATE utf8mb4_unicode_ci')]
    public string $city;                                             // ignoriert Groß-/Kleinschreibung und Akzente

    public string $notes;                                            // LONGTEXT
}
```

Ein längerer Text wird abgelehnt, nie abgeschnitten. Gib der Spalte für `#[Index(expression: 'lower(email)')]` einen `VARCHAR`-Typ.

## Was sich von PostgreSQL unterscheidet

- **Datumswerte** sind `DATETIME(6)`-Spalten in UTC. Schreibe sie so, wenn du Zeilen ohne Eyrie einfügst.
- **Zeitzonen:** `format()`, `modify()` und `setTimezone()` brauchen die Zeitzonen des Servers, wenn die von PHP nicht UTC ist. Lade sie einmal, auf MariaDB mit `mariadb-tzinfo-to-sql`:

```bash
mysql_tzinfo_to_sql /usr/share/zoneinfo | mysql --user=root --password mysql
```

- **Eine Zahl im Vergleich mit einem Text:** Für MySQL allein ist `'1abc'` gleich `1` und `'abc'` gleich `0`. Eyrie vergleicht die Texte und lehnt für eine Zahlenspalte einen Text ab, der keine Zahl ist.
- **Schlüssel:** Ein Schlüssel, den ein Standardwert berechnet, etwa `(UUID())`, kann nicht zurückgelesen werden. Gib ihn in PHP an.
- **`#[Generated]`:** Die Werte werden mit einer weiteren Abfrage je Entität zurückgelesen.
- **Fremdschlüssel** werden sofort geprüft und nicht am Ende der Transaktion. Füge zwei Entitäten, die aufeinander verweisen, eine ohne die andere ein und aktualisiere dann.
- **`foreach` über eine Abfrage:** Der Driver hält das ganze Ergebnis im Speicher, etwa 5 MB für 100.000 Zeilen mit drei Spalten.
- **Eine Division durch null** ergibt in einer Abfrage `null`, während PostgreSQL einen Fehler wirft.
- **JSON:** `->>` braucht in [`#[SqlFunction]`](types.md#json) eine andere Syntax:

```php
#[SqlFunction(expression: "JSON_UNQUOTE(JSON_EXTRACT({0}, CONCAT('$.', {1})))")]
public static function text(array $json, string $key): ?string
```

`from(function: ...)` und die Optionen `where` und `using` eines Index werden abgelehnt.

## Was sich auf MariaDB unterscheidet

- **Berechnete Werte:** Die Schlüssel und die Werte von `#[Generated]` gibt `insert()` selbst zurück, auch für einen Schlüssel wie `(UUID())`.
- **Indizes:** Einen Index auf einen Ausdruck gibt es nicht. Gib den Ausdruck einer Eigenschaft, `#[Generated('lower(email)')]`, und indiziere diese Eigenschaft.
- **`forUpdate()` und `forShare()`** sperren auch die Zeilen, die mit `include()` oder über eine Beziehung gelesen werden. `forShare()` wird als `LOCK IN SHARE MODE` geschrieben.
- **JSON** wird als Text gespeichert, mit der Reihenfolge seiner Schlüssel. Zwei Werte werden trotzdem ohne diese Reihenfolge verglichen.

## Die Tabellen ändern

Die [Migrationen](migrations.md) werden wie auf PostgreSQL erzeugt und geprüft, mit diesen Unterschieden:

- **Eine fehlgeschlagene Migration wird nicht rückgängig gemacht:** MySQL bestätigt nach jedem `CREATE` und `ALTER`. `eyrie:migrations:status` zeigt sie als `failed`. Korrigiere die Datei ab der fehlgeschlagenen Anweisung und führe dann `eyrie:migrations:run` aus: Es geht dort weiter.
- **Bei bestehenden Tabellen** bleiben die Typen erhalten, die dieselben Werte aufnehmen, etwa `INT` oder `DATETIME`. Die Texte, die Groß-/Kleinschreibung ignorieren, werden umgewandelt: Prüfe zuerst die eindeutigen Werte, und gib die Collation der Spalten an, die so bleiben sollen. Jedes `MODIFY COLUMN` kopiert die Tabelle: Fasse sie bei einer großen Tabelle in einem `ALTER TABLE` zusammen.
- **`createTables()`** kann nicht in einer Transaktion laufen.
- **Eine persistente Verbindung** behält die temporären Tabellen und die Variablen der vorherigen Anfrage.

## Funktionen, Prozeduren und Trigger

Sie funktionieren wie in [Funktionen und Trigger](database.md), mit dem SQL von MySQL in den Dateien. Eine Funktion oder eine Prozedur wird unverändert geschrieben, ohne `DELIMITER`:

```sql
-- database/initials.sql
CREATE FUNCTION initials(name TEXT) RETURNS TEXT DETERMINISTIC
BEGIN
    RETURN UPPER(LEFT(name, 2));
END
```

Ein Trigger von MySQL enthält seinen eigenen Code: `function` nennt die Datei mit seinem Rumpf.

```php
#[Trigger(before: ['insert', 'update'], function: 'set_line_total')]
```

```sql
-- database/set_line_total.sql
SET NEW.total = NEW.unit_price * NEW.quantity
```

- Für jede Operation wird ein Trigger angelegt, benannt nach der Tabelle: `order_lines_set_line_total_insert`.
- Die Optionen `when` und `each: 'statement'` und die Operation `truncate` werden abgelehnt: Schreibe die Bedingung in den Rumpf, mit `IF`.
- **Rechte:** Mit seinem Binärlog, das standardmäßig aktiv ist, lässt MySQL nur einen Administrator eine Funktion oder einen Trigger anlegen. Führe die Migrationen mit einem solchen Benutzer aus, oder aktiviere `log_bin_trust_function_creators`. Prozeduren brauchen dieses Recht nicht.
