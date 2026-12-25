---
title: Übersetzungsregeln
description: Was eine Closure enthalten darf und wie Eyrie sie in SQL übersetzt.
source_blob: d9dfa9cddc0b
---

Eyrie liest den Code einer Closure und übersetzt ihn in SQL. Die Closure wird nie aufgerufen. Diese Seite listet auf, was darin geschrieben werden kann: Was sich auf die Entität bezieht, muss in den folgenden Tabellen stehen, und alles andere löst eine [`Eyrie\Exception\UntranslatableExpression`](#fehler) aus.

Die Übersetzung findet statt, wenn die Abfrage zum ersten Mal läuft (siehe [Wann die Abfrage läuft](queries.md#wann-die-abfrage-läuft)), wenn `toSql()` aufgerufen wird, oder im Voraus durch `$db->warm()` und die Befehle, die es aufrufen. Das Ergebnis wird zwischengespeichert: Eine Closure wird einmal pro Cache übersetzt. Die [PHPStan-Regel](code-tools.md#phpstan) und `eyrie:lint` übersetzen die Closures ebenfalls, um die Fehler zu melden, bevor der Code läuft.

Das SQL auf dieser Seite ist das von PostgreSQL. MySQL, MariaDB und SQLite schreiben dieselben Operationen in ihrer eigenen Syntax, mit demselben Ergebnis, abgesehen von den Unterschieden, die in [MySQL und MariaDB](mysql.md#was-sich-von-postgresql-unterscheidet) und [SQLite](sqlite.md#was-sich-von-postgresql-unterscheidet) aufgeführt sind.

Die Beispiele lesen die Entitäten `User` und `Order` aus [Abfragen schreiben](queries.md#die-entitäten-dieser-seite), mit zwei weiteren nullbaren Eigenschaften an `User`: `public ?string $nickname` und `public ?int $bonus`.

## Operatoren

| PHP | SQL (PostgreSQL) |
|---|---|
| `==`, `===` | `=` |
| `!=`, `!==` | `<>` |
| `<`, `<=`, `>`, `>=` | `<`, `<=`, `>`, `>=` |
| `&&`, `and`, `\|\|`, `or`, `!` | `AND`, `OR`, `NOT` |
| `+`, `-`, `*`, `%` | `+`, `-`, `*`, `%` |
| `/` | `CAST(... AS DOUBLE PRECISION) / ...`: `7 / 2` ist `3.5`, wie in PHP |
| `.` | `\|\|` |
| `$a ?? $b` | `COALESCE(a, b)` |
| `$c ? $a : $b` | `CASE WHEN c THEN a ELSE b END` |

## Funktionen

Dies sind die einzigen PHP-Funktionen, die auf einen Wert der Entität angewendet werden können:

| PHP | SQL (PostgreSQL) |
|---|---|
| `str_starts_with($u->email, $x)` | `email LIKE 'x%'` |
| `str_ends_with($u->email, $x)` | `email LIKE '%x'` |
| `str_contains($u->email, $x)` | `email LIKE '%x%'` |
| `in_array($u->id, $ids)` | `id = ANY(?)`, `id IN (...)` auf den anderen Datenbanken |
| `strtolower`, `mb_strtolower` | `LOWER` |
| `strtoupper`, `mb_strtoupper` | `UPPER` |
| `strlen` | `OCTET_LENGTH` |
| `mb_strlen` | `CHAR_LENGTH` |
| `trim`, `ltrim`, `rtrim` | `BTRIM`, `LTRIM`, `RTRIM`, mit den Zeichen, die PHP entfernt |
| `mb_substr($u->email, 0, 3)` | `SUBSTRING(email FROM 1 FOR 3)` |
| `mb_strpos($u->email, '@')` | `POSITION('@' IN email) - 1`, `false`, wenn der Text nicht gefunden wird, wie in PHP |
| `abs`, `sqrt` | `ABS`, `SQRT` |

Die Zeichen `%` und `_` eines `LIKE`-Werts werden maskiert: `str_contains($u->email, '_')` sucht nach einem Unterstrich, nicht nach einem beliebigen Zeichen. Eine leere `in_array()`-Liste trifft auf keine Zeile zu.

Ein Text, der von der Entität abhängt, wird ohne `LIKE` verglichen: `str_contains($u->email, $u->firstName)` wird zu `POSITION(first_name IN email) > 0`.

Die an `in_array()` übergebene Liste darf nicht von der Entität abhängen.

`array_any()`, `array_all()` und `count()` lesen Collection-Relationen, und `->` folgt Many-to-one-Relationen: siehe [Relationen](relations.md).

Die mit `#[SqlFunction]` markierten Funktionen der Anwendung können ebenfalls aufgerufen werden: siehe [Funktionen in Closures](database.md#funktionen-in-closures).

### Was abgelehnt wird

Jede andere Funktion, Methode oder Konstruktion, die auf die Entität angewendet wird, löst eine `UntranslatableExpression` aus. Die häufigsten:

| Abgelehnt | Schreibe stattdessen |
|---|---|
| `isset($u->nickname)`, `empty($u->nickname)` | `$u->nickname !== null`, `$u->nickname === null \|\| $u->nickname === ''` |
| `is_null($u->nickname)` | `$u->nickname === null` |
| `substr()`, `strpos()` | `mb_substr()`, `mb_strpos()`: `substr()` und `strpos()` zählen Bytes, während die Datenbank Zeichen zählt |
| `round()`, `floor()`, `ceil()` | Eine `#[SqlFunction]` oder eine Berechnung in PHP nach der Abfrage |
| `match (...)` | `$c ? $a : $b` |
| `$u instanceof User` | Nichts: Die Entität einer Abfrage ist immer von ihrer Klasse |
| `$u->fullName()`, ein Getter | Die Eigenschaften, die er liest, etwa `$u->firstName . ' ' . $u->lastName` |

Die [Rector-Regel](code-tools.md#rector) `TranslatableClosureRector` schreibt einige davon automatisch um: `substr()`, `strpos()`, `isset()`, `is_null()` und einen Getter, der eine öffentliche Eigenschaft zurückgibt.

Diese Einschränkungen gelten nur für das, was von der Entität abhängt: siehe [In PHP berechnete Werte](#in-php-berechnete-werte).

## Datumswerte

Die Methoden von `DateTimeImmutable` können auf einem Datum aufgerufen werden:

| PHP | Bedeutung |
|---|---|
| `$o->placedAt->modify('+1 month')` | Verschiebt ein Datum: Zahlen mit `second`, `minute`, `hour`, `day`, `week`, `month` oder `year` |
| `$o->placedAt->diff($date)->days` | Anzahl der vollen Tage zwischen zwei Datumswerten |
| `$o->placedAt->format('Y-m')` | Text eines Datums. Das Muster muss ein Literal sein |
| `$o->placedAt->setTimezone($zone)` | Ändert die Zeitzone der folgenden Aufrufe |

Sie liefern das Ergebnis von PHP, in seiner Standardzeitzone, unabhängig von der der Datenbank: Ein Monat nach dem 31. Januar ist der 3. März. Die Datumswerte der Entitäten sind ebenfalls in dieser Zeitzone.

Eine Spalte ohne Zeitzone (`TIMESTAMP`, `DATE`) muss das angeben, mit `#[Column(type: 'TIMESTAMP')]`. Bevorzuge in `where()` einen Bereich wie `$o->placedAt >= $start && $o->placedAt < $end` gegenüber einem `format()`: Er kann einen Index verwenden.

## In PHP berechnete Werte

Ein Teil der Closure, der die Entität nicht verwendet, wird beim Ausführen der Abfrage in PHP berechnet und dann als Parameter gesendet. Er kann alles enthalten, was PHP erlaubt:

```php
fn(User $u) => $u->createdAt > new \DateTimeImmutable('-30 days')
fn(User $u) => $u->status === UserStatus::Active
fn(User $u) => $u->age >= $this->minimumAge && $u->age < self::MAXIMUM_AGE
fn(User $u) => $u->age > $filter->minimumAge()
```

Enums werden als ihr Wert gesendet und Wertobjekte als der Wert ihrer Spalte. Datumswerte werden im Format der Datenbank gesendet: `Y-m-d H:i:s.uP` unter PostgreSQL, ein Text in UTC unter [SQLite](sqlite.md#was-sich-von-postgresql-unterscheidet) und ein `DATETIME(6)` in UTC unter [MySQL und MariaDB](mysql.md#was-sich-von-postgresql-unterscheidet).

## Null-Werte

Eyrie behält das Verhalten von PHP bei `null` bei, dem SQL standardmäßig nicht folgt:

- `$u->nickname === null` wird zu `IS NULL`.
- `$u->nickname === $nickname` wird zu `IS NULL`, wenn `$nickname` zur Laufzeit `null` ist.
- `$u->nickname !== 'ada'` trifft auch auf die Zeilen zu, in denen `nickname` `NULL` ist, wie in PHP.
- Eine Negation ist das genaue Gegenteil ihrer Bedingung: `!($u->nickname === 'ada')` und `!in_array($u->nickname, ['ada'])` treffen auch auf die `NULL`-Zeilen zu. Ein `null` in der Liste von `in_array()` trifft ebenfalls auf sie zu.
- Zwei nullbare Spalten, die beide `NULL` sind, sind gleich.

Zwei Ausnahmen:

- `<`, `<=`, `>` und `>=` sind falsch, wenn eine Seite `NULL` ist, während PHP sagt, dass `null < 5` wahr ist. Teste `null` explizit, wenn diese Zeilen wichtig sind: `$u->age === null || $u->age < 18`.
- Eine Berechnung mit `null` ergibt `null`, wie in SQL, während PHP `null` als `0` oder leeren String liest. Mit einem `null`-Bonus ist `$u->bonus + 1` in der Datenbank `NULL` und in PHP `1`, und `$u->firstName . $u->nickname` ist `NULL`. Wähle den Wert mit `??`: `($u->bonus ?? 0) + 1`, `$u->firstName . ($u->nickname ?? '')`. Siehe [ADR 0006](../../adr/0006-null-semantics.md).

## Der Pipe-Operator

Ab PHP 8.5 kann der Pipe-Operator in einer Closure verwendet werden:

```php
fn(User $u) => ($u->email |> trim(...) |> strtolower(...)) === $email
fn(User $u) => $u->email |> (fn(string $e) => str_ends_with($e, '.org'))
```

Unter PHP 8.6 kann ihm auch eine partielle Anwendung folgen: `$u->email |> str_starts_with(?, 'admin')`.

## Fehler

Eine Closure, die nicht übersetzt werden kann, löst bei ihrer Übersetzung eine `Eyrie\Exception\UntranslatableExpression` aus: wenn die Abfrage zum ersten Mal läuft oder wenn `toSql()` oder `warm()` aufgerufen wird. Das Aufbauen der Abfrage mit `where()` löst keine Exception aus. Die Meldung nennt den Ausdruck, seine Datei und seine Zeile. Wie die anderen Exceptions von Eyrie implementiert sie `Eyrie\Exception\EyrieException`:

```
Expression cannot be translated to SQL: `$u->fullName()` (src/Repository/UserQueries.php:42)
```

Nichts wird stattdessen im Speicher ausgewertet: Eine Abfrage läuft entweder in der Datenbank oder schlägt fehl. Um diese Fehler vor der Produktion zu finden, führe in der CI `eyrie:lint` (Symfony), `eyrie:warm` (Laravel) oder [PHPStan](code-tools.md#phpstan) aus. Siehe auch [Fehler](errors.md) und die [Referenz der Exceptions](../api/exceptions.md#untranslatableexpression).

Aktuelle Einschränkungen:

- Die Closure hat genau einen Parameter, und ihr Rumpf ist ein einzelner Ausdruck (eine Arrow Function oder eine Closure mit einem einzigen `return`).
- Zwei Abfragen in derselben Zeile können keine unterschiedlichen Closures mit demselben Operator, denselben Parametern und Variablen haben: PHP gibt nur die Zeile einer Closure an. Schreibe sie in getrennte Zeilen oder überlasse das [PHP-CS-Fixer oder Rector](code-tools.md).
