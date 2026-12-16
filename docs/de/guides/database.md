---
title: Funktionen und Trigger
description: Funktionen, Prozeduren und Trigger von PostgreSQL beim Code halten und aus Entitäten und Abfragen verwenden.
source_blob: 2eed3e1d904f
---

Manche Regeln sind in der Datenbank besser aufgehoben, etwa eine Summe, die stimmen muss, egal wer die Zeile schreibt. Eyrie hält ihr SQL in deinem Projekt, verfolgt ihre Änderungen in den Migrationen und macht sie für Entitäten und Closures nutzbar.

Diese Seite zeigt das SQL von PostgreSQL. [Auf MySQL](mysql.md#funktionen-prozeduren-und-trigger) werden die Dateien anders geschrieben; SQLite hat keinen gespeicherten Code.

## Funktionen und Prozeduren

Schreibe jede in eine `.sql`-Datei des Verzeichnisses `database/` (`functions` in der Konfiguration), mit `CREATE OR REPLACE`:

```sql
-- database/set_line_total.sql
CREATE OR REPLACE FUNCTION set_line_total() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    NEW.total := NEW.unit_price * NEW.quantity;
    RETURN NEW;
END $$;
```

`eyrie:migrations:generate` führt diese Dateien in einer Transaktion aus, die es verwirft, und fragt PostgreSQL, was sich geändert hat: Eine neue Funktion oder ein anderer Rumpf kommt in die nächste Migration. `eyrie:schema:check` macht dasselbe in der CI. Eine Datei kann die Funktion einer anderen verwenden, unabhängig von ihren Namen. Führe diese Befehle nicht auf einer Produktionsdatenbank unter Last aus: Sie sperren kurz die Tabellen der Trigger.

Wenn die Datei einer Funktion verschwindet, schlägt die nächste Migration als Kommentar vor, sie zu löschen. `ignored_functions` listet die auf, die bleiben sollen.

## Trigger

Ein Trigger wird an seiner Entität deklariert, und seine Funktion in einer Datei geschrieben:

```php
#[Entity(table: 'order_lines')]
#[Trigger(before: ['insert', 'update'], function: 'set_line_total')]
final class OrderLine
{
    public private(set) int $id;

    #[Generated]
    public private(set) int $total;

    public function __construct(public int $unitPrice, public int $quantity)
    {
    }
}

$db->insert($line);
echo $line->total;   // computed by the trigger
```

| Option | Bedeutung |
|---|---|
| `before`, `after` | Die Operationen: `insert`, `update`, `delete`, `truncate` |
| `function` | Die auszuführende Funktion |
| `name` | Der Name des Triggers, standardmäßig der der Funktion |
| `when` | Eine SQL-Bedingung, etwa `'NEW.price <> OLD.price'` |
| `each` | `row`, der Standard, oder `statement` |

Trigger benötigen PostgreSQL 14 oder neuer. Eine neue Version einer Funktion berechnet die vorhandenen Zeilen nicht neu: Füge der Migration bei Bedarf ein `UPDATE` hinzu.

## Von der Datenbank berechnete Werte

Eine Eigenschaft mit `#[Generated]` wird nie geschrieben. Sie wird nach jedem `insert()`, `update()` und `save()` zurückgelesen, ohne weitere Abfrage.

Für eine Berechnung in derselben Zeile ist kein Trigger nötig: `#[Generated('unit_price * quantity')]` erstellt eine von PostgreSQL berechnete Spalte. Nur die Arbeit eines `before`-Triggers wird zurückgelesen: Lade die Entität nach einem `after`-Trigger neu, der sie ändert.

## Funktionen in Closures

Eine statische Methode oder eine Funktion mit `#[SqlFunction]` steht für eine Funktion der Datenbank. Ihre Signatur liefert die Typen:

```php
final class Text
{
    #[SqlFunction('similarity')]
    public static function similarity(string $a, string $b): float
    {
        throw new \LogicException('Only available in a query');
    }

    #[SqlFunction(expression: '{0} ILIKE {1}')]
    public static function like(string $text, string $pattern): bool
    {
        throw new \LogicException('Only available in a query');
    }
}

$db->from(Product::class)->where(fn(Product $p) => Text::similarity($p->name, $search) > 0.4);
```

Eine Abfrage ruft den PHP-Rumpf nie auf: Er kann eine Exception werfen oder dieselbe Berechnung durchführen, für Closures, die du auch auf geladenen Entitäten verwendest. `expression` deckt die Operatoren ab, mit den Argumenten nach Position.

## Prozeduren

`call()` führt eine Prozedur aus und gibt ihre `OUT`- und `INOUT`-Parameter nach Namen zurück:

```php
$result = $db->call('close_month', 2026, 3);          // CALL close_month(?, ?)
$result = $db->call('close_month', year: 2026, month: 3);
```

## Funktionen, die Zeilen zurückgeben

Eine Funktion, die die Zeilen einer Tabelle zurückgibt (`RETURNS SETOF customers`), wird wie die Tabelle abgefragt:

```php
$db->from(Customer::class, function: 'inactive_customers', arguments: [$since])
    ->where(fn(Customer $c) => $c->phone !== null)
    ->toList();                                       // FROM inactive_customers(?) t0
```

## Wann ein Trigger sinnvoll ist

Ein Trigger verlangsamt jeden Schreibvorgang seiner Tabelle, und die PHP-Tests sehen seine Logik nicht. Verwende ihn für die Integrität der Daten und behalte die Regeln der Anwendung in PHP.
