---
title: Regole di traduzione
description: Cosa può contenere una closure, e come Eyrie la traduce in SQL.
source_blob: 6f16dc52a334
---

Eyrie legge il codice di una closure e lo traduce in SQL. La closure non viene mai chiamata. Questa pagina elenca cosa si può scrivere al suo interno.

## Operatori

| PHP | SQL |
|---|---|
| `==`, `===` | `=` |
| `!=`, `!==` | `<>` |
| `<`, `<=`, `>`, `>=` | `<`, `<=`, `>`, `>=` |
| `&&`, `and`, `\|\|`, `or`, `!` | `AND`, `OR`, `NOT` |
| `+`, `-`, `*`, `%` | `+`, `-`, `*`, `%` |
| `/` | `CAST(... AS DOUBLE PRECISION) / ...`: `7 / 2` vale `3.5`, come in PHP |
| `.` | `\|\|` |
| `$a ?? $b` | `COALESCE(a, b)` |
| `$c ? $a : $b` | `CASE WHEN c THEN a ELSE b END` |

## Funzioni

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
| `trim`, `ltrim`, `rtrim` | `BTRIM`, `LTRIM`, `RTRIM`, con i caratteri rimossi da PHP |
| `mb_substr($u->email, 0, 3)` | `SUBSTRING(email FROM 1 FOR 3)` |
| `mb_strpos($u->email, '@')` | `POSITION('@' IN email) - 1`, `false` se il testo non viene trovato, come in PHP |
| `abs`, `sqrt` | `ABS`, `SQRT` |

I caratteri `%` e `_` di un valore `LIKE` vengono sottoposti a escape: `str_contains($u->email, '_')` cerca un underscore, non un carattere qualsiasi. Una lista `in_array()` vuota non trova alcuna riga.

Un testo che dipende dall'entità viene confrontato senza `LIKE`: `str_contains($u->email, $u->firstName)` diventa `POSITION(first_name IN email) > 0`.

La lista passata a `in_array()` non deve dipendere dall'entità.

`array_any()`, `array_all()` e `count()` leggono le relazioni di tipo collezione, e `->` segue le relazioni many-to-one: vedi [Relazioni](relations.md).

`substr()` e `strpos()` contano i byte, mentre il database conta i caratteri: vengono rifiutate, usa la loro versione `mb_`.

## Date

I metodi di `DateTimeImmutable` possono essere chiamati su una data:

| PHP | Significato |
|---|---|
| `$o->placedAt->modify('+1 month')` | Sposta una data: numeri con `second`, `minute`, `hour`, `day`, `week`, `month` o `year` |
| `$o->placedAt->diff($date)->days` | Numero di giorni interi tra due date |
| `$o->placedAt->format('Y-m')` | Testo di una data. Il modello deve essere un letterale |
| `$o->placedAt->setTimezone($zone)` | Cambia il fuso orario delle chiamate successive |

Danno il risultato di PHP, nel suo fuso orario predefinito, qualunque sia quello del database: un mese dopo il 31 gennaio è il 3 marzo. Anche le date delle entità sono in questo fuso orario.

Una colonna senza fuso orario (`TIMESTAMP`, `DATE`) deve indicarlo, con `#[Column(type: 'TIMESTAMP')]`. In `where()`, preferisci un intervallo come `$o->placedAt >= $start && $o->placedAt < $end` a un `format()`: può usare un indice.

## Valori calcolati in PHP

Una parte della closure che non usa l'entità viene calcolata in PHP quando la query viene eseguita, poi inviata come parametro. Può contenere tutto ciò che PHP permette:

```php
fn(User $u) => $u->createdAt > new \DateTimeImmutable('-30 days')
fn(User $u) => $u->status === UserStatus::Active
fn(User $u) => $u->age >= $this->minimumAge && $u->age < self::MAXIMUM_AGE
fn(User $u) => $u->age > $filter->minimumAge()
```

Gli enum vengono inviati come il loro valore, e le date come stringhe `Y-m-d H:i:s.uP`.

## Valori null

Eyrie mantiene il comportamento di PHP per `null`, che SQL non segue per impostazione predefinita:

- `$u->nickname === null` diventa `IS NULL`.
- `$u->nickname === $nickname` diventa `IS NULL` quando `$nickname` vale `null` al momento dell'esecuzione.
- `$u->nickname !== 'ada'` trova anche le righe in cui `nickname` è `NULL`, come in PHP.
- Una negazione è l'esatto opposto della sua condizione: `!($u->nickname === 'ada')` e `!in_array($u->nickname, ['ada'])` includono anche le righe `NULL`. Anche un `null` nella lista di `in_array()` le include.
- Due colonne nullable che valgono entrambe `NULL` sono uguali.

Un'eccezione: `<`, `<=`, `>` e `>=` sono falsi quando uno dei lati è `NULL`, mentre per PHP `null < 5` è vero. Verifica `null` esplicitamente quando queste righe contano: `$u->age === null || $u->age < 18`.

## L'operatore pipe

Da PHP 8.5 in poi, l'operatore pipe può essere usato in una closure:

```php
fn(User $u) => ($u->email |> trim(...) |> strtolower(...)) === $email
fn(User $u) => $u->email |> (fn(string $e) => str_ends_with($e, '.org'))
```

Su PHP 8.6, può essere seguito anche da un'applicazione parziale: `$u->email |> str_starts_with(?, 'admin')`.

## Errori

Una closure che non può essere tradotta solleva un'eccezione `Eyrie\Exception\UntranslatableExpression` la prima volta che la query viene costruita, con l'espressione, il suo file e la sua riga. Come le altre eccezioni di Eyrie, implementa `Eyrie\Exception\EyrieException`:

```
Expression cannot be translated to SQL: `$u->fullName()` (src/Repository/UserQueries.php:42)
```

Nulla viene valutato in memoria al suo posto: una query o viene eseguita nel database, o fallisce.

Limiti attuali:

- La closure ha esattamente un parametro, e il suo corpo è una singola espressione (una arrow function, o una closure con un solo `return`).
- Due query sulla stessa riga non possono avere closure diverse con lo stesso operatore, gli stessi parametri e le stesse variabili: PHP indica solo la riga di una closure. Mettile su righe separate, o lascia fare a [PHP-CS-Fixer o Rector](code-tools.md).
