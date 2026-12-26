---
title: Funktionen und Trigger
description: Funktionen, Prozeduren und Trigger von PostgreSQL beim Code halten, sie aus den Entitäten und Abfragen verwenden und rohes SQL ausführen.
source_blob: 203b966a84e4
---

Manche Regeln sind bei der Datenbank besser aufgehoben, etwa eine Summe, die stimmen muss, egal was die Zeile schreibt. Eyrie hält ihr SQL in deinem Projekt, verfolgt ihre Änderungen in den Migrationen und lässt Entitäten und Closures sie verwenden.

Diese Seite zeigt das SQL von PostgreSQL. [Unter MySQL](mysql.md#funktionen-prozeduren-und-trigger) werden die Dateien anders geschrieben; SQLite hat keinen gespeicherten Code.

## Funktionen und Prozeduren

Schreibe jede in eine `.sql`-Datei im Verzeichnis der Funktionen, mit `CREATE OR REPLACE`. Dieses Verzeichnis wird über die Option `functions` festgelegt:

| Umgebung | Option | Standard |
|---|---|---|
| Symfony | `eyrie.functions` in `config/packages/eyrie.yaml` | `%kernel.project_dir%/database` |
| Laravel | `functions` in `config/eyrie.php` | `database_path('functions')` |
| [Ohne Framework](migrations.md#ohne-framework) | das Argument `functions:` von `new Migrations()` | keiner: Keine Funktion wird verfolgt |

Siehe [Konfiguration](configuration.md) für jede Option.

```sql
-- database/set_line_total.sql
CREATE OR REPLACE FUNCTION set_line_total() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    NEW.total := NEW.unit_price * NEW.quantity;
    RETURN NEW;
END $$;
```

`eyrie:migrations:generate` führt diese Dateien in einer Transaktion aus, die es abbricht, und fragt PostgreSQL, was sich geändert hat: Eine neue Funktion oder ein anderer Rumpf kommt in die nächste Migration. `eyrie:schema:check` tut dasselbe in der CI. Eine Datei kann eine Funktion einer anderen verwenden, unabhängig von ihren Namen. Führe diese Befehle nicht auf einer Produktionsdatenbank unter Last aus: Sie sperren die Tabellen der Trigger für einen Moment.

Wenn die Datei einer Funktion verschwindet, schlägt die nächste Migration vor, sie zu löschen, als Kommentar. Die Option `ignored_functions` (`ignoredFunctions:` von `new Migrations()`) listet die Funktionen und Trigger auf, die erhalten bleiben sollen, nach Name oder Muster, etwa `pgcrypto_*`: Ihre Entfernung wird nie vorgeschlagen.

## Trigger

Ein Trigger wird an seiner Entität deklariert, und seine Funktion wird in eine Datei geschrieben:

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
| `each` | `row`, standardmäßig, oder `statement` |

Trigger benötigen PostgreSQL 14 oder neuer. Eine neue Version einer Funktion berechnet die bestehenden Zeilen nicht neu: Füge der Migration ein `UPDATE` hinzu, wenn es darauf ankommt.

## Von der Datenbank berechnete Werte

Eine Eigenschaft mit `#[Generated]` wird nie geschrieben. Sie wird nach jedem `insert()`, `update()` und `save()` zurückgelesen, ohne eine weitere Abfrage.

Für eine Berechnung in derselben Zeile ist kein Trigger nötig: `#[Generated('unit_price * quantity')]` erstellt eine von PostgreSQL berechnete Spalte. Nur die Arbeit eines `before`-Triggers wird zurückgelesen: Lade die Entität nach einem `after`-Trigger, der sie ändert, erneut.

## Funktionen in Closures

Eine statische Methode oder eine Funktion mit `#[SqlFunction]` steht für eine Funktion der Datenbank. Ihre Signatur gibt die Typen an:

```php
use Eyrie\Mapping\SqlFunction;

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

Eine Abfrage ruft den PHP-Rumpf nie auf (außer unter [SQLite](sqlite.md#was-sich-von-postgresql-unterscheidet), das ihn ausführt): Er kann eine Exception auslösen oder dieselbe Berechnung durchführen, für die Closures, die du auch auf geladenen Entitäten verwendest.

Das Attribut erhält entweder `name`, die Funktion der Datenbank, die mit den Argumenten in ihrer Reihenfolge aufgerufen wird, oder `expression`, beliebiges SQL mit `{0}`, `{1}`... für die Argumente nach Position, was die Operatoren abdeckt. Beide oder keines anzugeben löst beim Lesen des Attributs eine `Eyrie\Exception\InvalidArgumentException` aus.

## Prozeduren

`call()` führt eine Prozedur aus und gibt ihre `OUT`- und `INOUT`-Parameter nach Namen zurück:

```php
$result = $db->call('close_month', 2026, 3);          // CALL close_month(?, ?)
$result = $db->call('close_month', year: 2026, month: 3);
```

- Die Argumente sind die `IN`- und `INOUT`-Parameter, nach Position oder nach Namen. Sie werden als Parameter gesendet und wie in den Abfragen umgewandelt (Datumswerte, Enums, Wertobjekte).
- Das Ergebnis ist ein Array der `OUT`- und `INOUT`-Parameter nach Namen, so wie die Datenbank sie zurückgibt. Eine Prozedur ohne solche Parameter gibt `[]` zurück.
- Der Name, gegebenenfalls mit seinem Schema (`accounting.close_month`), kann kein Parameter sein: Er wird geprüft, und ein Name, der kein gültiger Bezeichner ist, löst eine `Eyrie\Exception\InvalidArgumentException` aus.
- Unter SQLite, das keinen gespeicherten Code hat, löst `call()` eine `Eyrie\Exception\LogicException` aus.
- Unter MySQL und MariaDB löst ein fehlendes `IN`- oder `INOUT`-Argument oder ein Argument, das die Prozedur nicht hat, eine `Eyrie\Exception\InvalidArgumentException` aus.
- Ein von der Prozedur ausgelöster Fehler löst die `\PDOException` von PDO aus.

Siehe [`call()`](../api/database.md#call) in der API-Referenz.

## Funktionen, die Zeilen zurückgeben

Eine Funktion, die die Zeilen einer Tabelle zurückgibt (`RETURNS SETOF customers`), wird wie die Tabelle abgefragt:

```php
$db->from(Customer::class, function: 'inactive_customers', arguments: [$since])
    ->where(fn(Customer $c) => $c->phone !== null)
    ->toList();                                       // FROM inactive_customers(?) t0
```

Die Argumente werden als Parameter gesendet. Die Funktion muss die Spalten der Tabelle der Entität zurückgeben. Nur PostgreSQL hat solche Funktionen: Unter MySQL, MariaDB und SQLite löst `from()` mit einer `function` eine `Eyrie\Exception\LogicException` aus.

## Rohes SQL

Für eine Anweisung, die eine Abfrage nicht ausdrücken kann, führen drei Methoden SQL so aus, wie es geschrieben ist:

```php
use Eyrie\Database;

$rows = $db->fetchAll('SELECT id, email FROM users WHERE age >= ?', [18]);
// [[1, 'ada@example.com'], [2, 'alan@example.com']]

foreach ($db->iterate('SELECT id, email FROM users WHERE status = ?', [UserStatus::Active->value]) as [$id, $email]) {
    // one row at a time
}

$count = $db->execute('UPDATE users SET status = ? WHERE id = ?', ['disabled', 7]);
```

| Methode | Gibt zurück |
|---|---|
| [`fetchAll($sql, $params)`](../api/database.md#fetchall) | jede Zeile als Liste von Listen: die Werte jeder Zeile in der Reihenfolge des `SELECT`, so wie PDO sie zurückgibt (keine Entität, keine Umwandlung der Ergebnisse) |
| [`iterate($sql, $params)`](../api/database.md#iterate) | einen `Generator` derselben Zeilen, eine nach der anderen |
| [`execute($sql, $params)`](../api/database.md#execute) | die Anzahl der betroffenen Zeilen, für eine Anweisung, die keine zurückgibt |

- Jeder Parameter wird im SQL als `?` geschrieben und in der Liste `$params` in derselben Reihenfolge angegeben. Die Werte werden von PDO gebunden, nie in das SQL verkettet.
- Ein Parameter ist ein `int`, ein `float`, ein `bool`, ein `string`, `null` oder ein Objekt, das wie in den Abfragen umgewandelt wird: Ein Datum wird in dem Format geschrieben, das Eyrie speichert (mit seiner Zeitzone unter PostgreSQL, in UTC unter MySQL, MariaDB und SQLite), ein Enum liefert seinen Wert, ein Wertobjekt seinen gespeicherten Wert und ein Objekt mit `__toString()` seinen Text. Für eine Spalte vom Typ `DATE` gibst du `$date->format('Y-m-d')` an. Ein Array löst eine `Eyrie\Exception\InvalidArgumentException` aus (`A value of type array cannot be sent to the database`): Gib seine Werte einzeln an oder kodiere es mit `json_encode()`.
- `iterate()` kopiert die Zeilen nicht in ein PHP-Array, aber PostgreSQL sendet das gesamte Ergebnis vor der ersten Zeile an PDO, und MySQL ebenso. Für ein großes Ergebnis liest ein [`foreach` über eine Abfrage](queries.md#viele-zeilen-lesen) es stattdessen in Blöcken.
- MySQL und MariaDB zählen die Zeilen, deren Werte sich geändert haben, nicht die gefundenen Zeilen, es sei denn, die Verbindung wurde mit `\Pdo\Mysql::ATTR_FOUND_ROWS` geöffnet, wie es die Symfony- und Laravel-Bridges tun (siehe [MySQL](mysql.md)).
- Um Entitäten zu erhalten, verwende [`fromSql()`](queries.md#entitäten-aus-rohem-sql): Der Mandant, das Soft Delete und die Filter gelten für seine Zeilen.
- Das SQL dieser Methoden wird von Eyrie nicht verändert: Die [Filter](queries.md#filter-für-jede-abfrage), die [Mandanten und das Soft Delete](soft-delete-and-tenants.md) werden **nicht** angewendet. Füge ihre Bedingungen selbst hinzu.
- Die Anweisungen werden an den [Abfrage-Logger](#die-anweisungen-protokollieren) übergeben und laufen in der aktuellen Transaktion: Umschließe mehrere davon mit [`$db->transaction()`](writes.md#transaktionen), um sie atomar zu machen.
- Eine von der Datenbank abgelehnte Anweisung löst die `\PDOException` von PDO aus.

Für alles andere ist `$db->pdo` die PDO-Verbindung selbst, die bei der ersten Verwendung geöffnet wird, wenn der Datenbank eine Closure übergeben wurde. Bevorzuge die obigen Methoden, die über den Logger, die Wiederverbindung der Worker und die Erkennung von Deadlocks laufen; und starte nie eine Transaktion darauf, verwende `$db->transaction()`.

## Die Anweisungen protokollieren

Jede Anweisung, die Eyrie ausführt, aus den Abfragen, den Schreibvorgängen und rohem SQL, wird nach ihrem Erfolg an einen Logger übergeben. Ein Logger implementiert [`Eyrie\QueryLogger`](../api/extension.md#querylogger) und wird an den Konstruktor übergeben:

```php
use Eyrie\Database;
use Eyrie\QueryLogger;

final class EchoLogger implements QueryLogger
{
    public function log(string $sql, array $params, float $milliseconds): void
    {
        printf("%.1f ms  %s\n", $milliseconds, $sql);
    }
}

$db = new Database($pdo, __DIR__.'/var/eyrie', logger: new EchoLogger());
```

`$sql` ist die Anweisung, wie sie an die Datenbank gesendet wurde, `$params` die Werte ihrer Parameter nach der Umwandlung und `$milliseconds` ihre Dauer. Eine fehlgeschlagene Anweisung wird nicht protokolliert: Sie löst stattdessen eine Exception aus.

In Symfony übergibt das Bundle im Debug-Modus seinen eigenen Logger, der den [Profiler](symfony.md#profiler) speist. In der Produktion übergibt es keinen.

Als Beispiel ein Adapter für einen PSR-3-Logger, der das Paket `psr/log` benötigt (keine Abhängigkeit von Eyrie):

```php
use Eyrie\QueryLogger;
use Psr\Log\LoggerInterface;

final class PsrQueryLogger implements QueryLogger
{
    public function __construct(private LoggerInterface $logger)
    {
    }

    public function log(string $sql, array $params, float $milliseconds): void
    {
        $this->logger->debug($sql, ['params' => $params, 'ms' => $milliseconds]);
    }
}
```

## Wann ein Trigger sinnvoll ist

Ein Trigger verlangsamt jeden Schreibvorgang seiner Tabelle, und die PHP-Tests sehen seine Logik nicht. Verwende ihn für die Integrität der Daten und behalte die Regeln der Anwendung in PHP.
