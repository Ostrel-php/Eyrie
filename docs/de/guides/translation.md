---
title: Übersetzungsregeln
description: Was eine Closure enthalten darf und wie Eyrie sie in SQL übersetzt.
source_blob: 6f16dc52a334
---

Eyrie liest den Code einer Closure und übersetzt ihn in SQL. Die Closure wird nie aufgerufen. Diese Seite listet auf, was darin geschrieben werden kann.

## Operatoren

| PHP | SQL |
|---|---|
| `==`, `===` | `=` |
| `!=`, `!==` | `<>` |
| `<`, `<=`, `>`, `>=` | `<`, `<=`, `>`, `>=` |
| `&&`, `and`, `\|\|`, `or`, `!` | `AND`, `OR`, `NOT` |
| `+`, `-`, `*`, `%` | `+`, `-`, `*`, `%` |
| `/` | `CAST(... AS DOUBLE PRECISION) / ...`: `7 / 2` ergibt `3.5`, wie in PHP |
| `.` | `\|\|` |
| `$a ?? $b` | `COALESCE(a, b)` |
| `$c ? $a : $b` | `CASE WHEN c THEN a ELSE b END` |

## Funktionen

| PHP | SQL |
|---|---|
| `str_starts_with($u->email, $x)` | `email LIKE 'x%'` |
| `str_ends_with($u->email, $x)` | `email LIKE '%x'` |
| `str_contains($u->email, $x)` | `email LIKE '%x%'` |
| `in_array($u->id, $ids)` | `id = ANY(...)` |
| `strtolower`, `mb_strtolower` | `LOWER` |
| `strtoupper`, `mb_strtoupper` | `UPPER` |
| `strlen` | `OCTET_LENGTH` |
| `mb_strlen` | `CHAR_LENGTH` |
| `trim`, `ltrim`, `rtrim` | `BTRIM`, `LTRIM`, `RTRIM`, mit den Zeichen, die PHP entfernt |
| `mb_substr($u->email, 0, 3)` | `SUBSTRING(email FROM 1 FOR 3)` |
| `mb_strpos($u->email, '@')` | `POSITION('@' IN email) - 1`, `false`, wenn der Text nicht gefunden wird, wie in PHP |
| `abs`, `sqrt` | `ABS`, `SQRT` |

Die Zeichen `%` und `_` in einem `LIKE`-Wert werden maskiert: `str_contains($u->email, '_')` sucht nach einem Unterstrich, nicht nach einem beliebigen Zeichen. Eine leere `in_array()`-Liste trifft auf keine Zeile zu.

Ein Text, der von der Entität abhängt, wird ohne `LIKE` verglichen: `str_contains($u->email, $u->firstName)` wird zu `POSITION(first_name IN email) > 0`.

Die an `in_array()` übergebene Liste darf nicht von der Entität abhängen.

`array_any()`, `array_all()` und `count()` lesen Collection-Relationen, und `->` folgt Many-to-One-Relationen: siehe [Relationen](relations.md).

`substr()` und `strpos()` zählen Bytes, die Datenbank dagegen Zeichen: Sie werden abgelehnt, verwende ihre `mb_`-Version.

## Datumswerte

Die Methoden von `DateTimeImmutable` können auf einem Datum aufgerufen werden:

| PHP | Bedeutung |
|---|---|
| `$o->placedAt->modify('+1 month')` | Verschiebt ein Datum: Zahlen mit `second`, `minute`, `hour`, `day`, `week`, `month` oder `year` |
| `$o->placedAt->diff($date)->days` | Anzahl der vollen Tage zwischen zwei Datumswerten |
| `$o->placedAt->format('Y-m')` | Text eines Datums. Das Muster muss ein Literal sein |
| `$o->placedAt->setTimezone($zone)` | Ändert die Zeitzone der folgenden Aufrufe |

Sie liefern das Ergebnis von PHP in dessen Standardzeitzone, unabhängig von der Zeitzone der Datenbank: Einen Monat nach dem 31. Januar ist der 3. März. Auch die Datumswerte der Entitäten sind in dieser Zeitzone.

Eine Spalte ohne Zeitzone (`TIMESTAMP`, `DATE`) muss das mit `#[Column(type: 'TIMESTAMP')]` angeben. Verwende in `where()` lieber einen Bereich wie `$o->placedAt >= $start && $o->placedAt < $end` als ein `format()`: Er kann einen Index nutzen.

## In PHP berechnete Werte

Ein Teil der Closure, der die Entität nicht verwendet, wird beim Ausführen der Abfrage in PHP berechnet und dann als Parameter gesendet. Er kann alles enthalten, was PHP erlaubt:

```php
fn(User $u) => $u->createdAt > new \DateTimeImmutable('-30 days')
fn(User $u) => $u->status === UserStatus::Active
fn(User $u) => $u->age >= $this->minimumAge && $u->age < self::MAXIMUM_AGE
fn(User $u) => $u->age > $filter->minimumAge()
```

Enums werden als ihr Wert gesendet, Datumswerte als Strings im Format `Y-m-d H:i:s.uP`.

## Null-Werte

Eyrie behält das PHP-Verhalten von `null` bei, dem SQL standardmäßig nicht folgt:

- `$u->nickname === null` wird zu `IS NULL`.
- `$u->nickname === $nickname` wird zu `IS NULL`, wenn `$nickname` zur Laufzeit `null` ist.
- `$u->nickname !== 'ada'` trifft auch auf die Zeilen zu, in denen `nickname` `NULL` ist, wie in PHP.
- Eine Negation ist das genaue Gegenteil ihrer Bedingung: `!($u->nickname === 'ada')` und `!in_array($u->nickname, ['ada'])` treffen auch auf die `NULL`-Zeilen zu. Auch ein `null` in der Liste von `in_array()` trifft auf sie zu.
- Zwei Spalten, die `NULL` erlauben, sind gleich, wenn beide `NULL` sind.

Eine Ausnahme: `<`, `<=`, `>` und `>=` sind falsch, wenn eine Seite `NULL` ist, während `null < 5` in PHP wahr ist. Prüfe `null` ausdrücklich, wenn diese Zeilen wichtig sind: `$u->age === null || $u->age < 18`.

## Der Pipe-Operator

Ab PHP 8.5 kann der Pipe-Operator in einer Closure verwendet werden:

```php
fn(User $u) => ($u->email |> trim(...) |> strtolower(...)) === $email
fn(User $u) => $u->email |> (fn(string $e) => str_ends_with($e, '.org'))
```

Unter PHP 8.6 kann ihm auch eine partielle Anwendung folgen: `$u->email |> str_starts_with(?, 'admin')`.

## Fehler

Eine Closure, die nicht übersetzt werden kann, löst beim ersten Aufbau der Abfrage eine `Eyrie\Exception\UntranslatableExpression` aus, mit dem Ausdruck, seiner Datei und seiner Zeile. Wie die anderen Exceptions von Eyrie implementiert sie `Eyrie\Exception\EyrieException`:

```
Expression cannot be translated to SQL: `$u->fullName()` (src/Repository/UserQueries.php:42)
```

Ersatzweise wird nichts im Speicher ausgewertet: Eine Abfrage läuft entweder in der Datenbank oder schlägt fehl.

Aktuelle Einschränkungen:

- Die Closure hat genau einen Parameter, und ihr Rumpf ist ein einzelner Ausdruck (eine Arrow Function oder eine Closure mit einem einzigen `return`).
- Zwei Abfragen in derselben Zeile können keine unterschiedlichen Closures mit demselben Operator, denselben Parametern und denselben Variablen haben: PHP nennt nur die Zeile einer Closure. Schreibe sie in getrennte Zeilen, oder überlasse es [PHP-CS-Fixer oder Rector](code-tools.md).
