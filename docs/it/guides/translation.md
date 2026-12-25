---
title: Regole di traduzione
description: Cosa può contenere una closure, e come Eyrie la traduce in SQL.
source_blob: d9dfa9cddc0b
---

Eyrie legge il codice di una closure e lo traduce in SQL. La closure non viene mai chiamata. Questa pagina elenca ciò che vi si può scrivere: ciò che si applica all'entità deve trovarsi nelle tabelle qui sotto, e qualsiasi altra cosa lancia una [`Eyrie\Exception\UntranslatableExpression`](#errori).

La traduzione avviene quando la query viene eseguita per la prima volta (vedi [Quando viene eseguita la query](queries.md#quando-viene-eseguita-la-query)), quando viene chiamato `toSql()`, o in anticipo tramite `$db->warm()` e i comandi che lo chiamano. Il risultato viene messo in cache: una closure viene tradotta una sola volta per cache. Anche la [regola PHPStan](code-tools.md#phpstan) ed `eyrie:lint` traducono le closure, per segnalare gli errori prima che il codice venga eseguito.

L'SQL di questa pagina è quello di PostgreSQL. MySQL, MariaDB e SQLite scrivono le stesse operazioni nella propria sintassi, con lo stesso risultato, tranne per le differenze elencate in [MySQL e MariaDB](mysql.md#cosa-cambia-rispetto-a-postgresql) e [SQLite](sqlite.md#cosa-cambia-rispetto-a-postgresql).

Gli esempi leggono le entità `User` e `Order` di [Scrivere query](queries.md#le-entità-di-questa-pagina), con due proprietà nullable in più su `User`: `public ?string $nickname` e `public ?int $bonus`.

## Operatori

| PHP | SQL (PostgreSQL) |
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

Queste sono le sole funzioni PHP che possono essere applicate a un valore dell'entità:

| PHP | SQL (PostgreSQL) |
|---|---|
| `str_starts_with($u->email, $x)` | `email LIKE 'x%'` |
| `str_ends_with($u->email, $x)` | `email LIKE '%x'` |
| `str_contains($u->email, $x)` | `email LIKE '%x%'` |
| `in_array($u->id, $ids)` | `id = ANY(?)`, `id IN (...)` sugli altri database |
| `strtolower`, `mb_strtolower` | `LOWER` |
| `strtoupper`, `mb_strtoupper` | `UPPER` |
| `strlen` | `OCTET_LENGTH` |
| `mb_strlen` | `CHAR_LENGTH` |
| `trim`, `ltrim`, `rtrim` | `BTRIM`, `LTRIM`, `RTRIM`, con i caratteri che PHP rimuove |
| `mb_substr($u->email, 0, 3)` | `SUBSTRING(email FROM 1 FOR 3)` |
| `mb_strpos($u->email, '@')` | `POSITION('@' IN email) - 1`, `false` quando il testo non viene trovato, come in PHP |
| `abs`, `sqrt` | `ABS`, `SQRT` |

I caratteri `%` e `_` di un valore `LIKE` vengono sottoposti a escape: `str_contains($u->email, '_')` cerca un trattino basso, non un carattere qualsiasi. Una lista `in_array()` vuota non trova alcuna riga.

Un testo che dipende dall'entità viene confrontato senza `LIKE`: `str_contains($u->email, $u->firstName)` diventa `POSITION(first_name IN email) > 0`.

La lista passata a `in_array()` non deve dipendere dall'entità.

`array_any()`, `array_all()` e `count()` leggono le relazioni di collezione, e `->` segue le relazioni many-to-one: vedi [Relazioni](relations.md).

Possono essere chiamate anche le funzioni dell'applicazione marcate con `#[SqlFunction]`: vedi [Funzioni nelle closure](database.md#funzioni-nelle-closure).

### Cosa viene rifiutato

Qualsiasi altra funzione, metodo o costrutto applicato all'entità lancia una `UntranslatableExpression`. I casi comuni:

| Rifiutato | Scrivi invece |
|---|---|
| `isset($u->nickname)`, `empty($u->nickname)` | `$u->nickname !== null`, `$u->nickname === null \|\| $u->nickname === ''` |
| `is_null($u->nickname)` | `$u->nickname === null` |
| `substr()`, `strpos()` | `mb_substr()`, `mb_strpos()`: `substr()` e `strpos()` contano i byte, mentre il database conta i caratteri |
| `round()`, `floor()`, `ceil()` | Una `#[SqlFunction]`, o un calcolo in PHP dopo la query |
| `match (...)` | `$c ? $a : $b` |
| `$u instanceof User` | Nulla: l'entità di una query è sempre della sua classe |
| `$u->fullName()`, un getter | Le proprietà che legge, come `$u->firstName . ' ' . $u->lastName` |

La [regola Rector](code-tools.md#rector) `TranslatableClosureRector` riscrive alcuni di essi automaticamente: `substr()`, `strpos()`, `isset()`, `is_null()` e un getter che restituisce una proprietà pubblica.

Queste restrizioni si applicano solo a ciò che dipende dall'entità: vedi [Valori calcolati in PHP](#valori-calcolati-in-php).

## Date

I metodi di `DateTimeImmutable` possono essere chiamati su una data:

| PHP | Significato |
|---|---|
| `$o->placedAt->modify('+1 month')` | Sposta una data: numeri con `second`, `minute`, `hour`, `day`, `week`, `month` o `year` |
| `$o->placedAt->diff($date)->days` | Numero di giorni interi tra due date |
| `$o->placedAt->format('Y-m')` | Testo di una data. Il pattern deve essere un letterale |
| `$o->placedAt->setTimezone($zone)` | Cambia il fuso orario delle chiamate che seguono |

Forniscono il risultato di PHP, nel suo fuso orario predefinito, qualunque sia quello del database: un mese dopo il 31 gennaio è il 3 marzo. Anche le date delle entità sono in questo fuso orario.

Una colonna senza fuso orario (`TIMESTAMP`, `DATE`) deve dichiararlo, con `#[Column(type: 'TIMESTAMP')]`. In `where()`, preferisci un intervallo come `$o->placedAt >= $start && $o->placedAt < $end` a un `format()`: può usare un indice.

## Valori calcolati in PHP

Una parte della closure che non usa l'entità viene calcolata in PHP quando la query viene eseguita, poi inviata come parametro. Può contenere qualsiasi cosa PHP permetta:

```php
fn(User $u) => $u->createdAt > new \DateTimeImmutable('-30 days')
fn(User $u) => $u->status === UserStatus::Active
fn(User $u) => $u->age >= $this->minimumAge && $u->age < self::MAXIMUM_AGE
fn(User $u) => $u->age > $filter->minimumAge()
```

Le enum vengono inviate come il loro valore, e gli oggetti valore come il valore della loro colonna. Le date vengono inviate nel formato del database: `Y-m-d H:i:s.uP` su PostgreSQL, un testo in UTC su [SQLite](sqlite.md#cosa-cambia-rispetto-a-postgresql), e un `DATETIME(6)` in UTC su [MySQL e MariaDB](mysql.md#cosa-cambia-rispetto-a-postgresql).

## Valori null

Eyrie mantiene il comportamento di PHP per `null`, che l'SQL non segue per impostazione predefinita:

- `$u->nickname === null` diventa `IS NULL`.
- `$u->nickname === $nickname` diventa `IS NULL` quando `$nickname` è `null` a runtime.
- `$u->nickname !== 'ada'` trova anche le righe in cui `nickname` è `NULL`, come in PHP.
- Una negazione è l'esatto opposto della sua condizione: `!($u->nickname === 'ada')` e `!in_array($u->nickname, ['ada'])` trovano anche le righe `NULL`. Anche un `null` nella lista di `in_array()` le trova.
- Due colonne nullable che sono entrambe `NULL` sono uguali.

Due eccezioni:

- `<`, `<=`, `>` e `>=` sono falsi quando un lato è `NULL`, mentre PHP dice che `null < 5` è vero. Verifica `null` esplicitamente quando queste righe contano: `$u->age === null || $u->age < 18`.
- Un calcolo con `null` restituisce `null`, come in SQL, mentre PHP legge `null` come `0` o una stringa vuota. Con un bonus `null`, `$u->bonus + 1` è `NULL` nel database e `1` in PHP, e `$u->firstName . $u->nickname` è `NULL`. Scegli il valore con `??`: `($u->bonus ?? 0) + 1`, `$u->firstName . ($u->nickname ?? '')`. Vedi l'[ADR 0006](../../adr/0006-null-semantics.md).

## L'operatore pipe

Da PHP 8.5 in poi, l'operatore pipe può essere usato in una closure:

```php
fn(User $u) => ($u->email |> trim(...) |> strtolower(...)) === $email
fn(User $u) => $u->email |> (fn(string $e) => str_ends_with($e, '.org'))
```

Su PHP 8.6, può anche essere seguito da un'applicazione parziale: `$u->email |> str_starts_with(?, 'admin')`.

## Errori

Una closure che non può essere tradotta lancia una `Eyrie\Exception\UntranslatableExpression` quando viene tradotta: quando la query viene eseguita per la prima volta, o quando viene chiamato `toSql()` o `warm()`. Costruire la query con `where()` non lancia eccezioni. Il messaggio fornisce l'espressione, il suo file e la sua riga. Come le altre eccezioni di Eyrie, implementa `Eyrie\Exception\EyrieException`:

```
Expression cannot be translated to SQL: `$u->fullName()` (src/Repository/UserQueries.php:42)
```

Nulla viene valutato in memoria al suo posto: una query o viene eseguita nel database o fallisce. Per trovare questi errori prima della produzione, esegui `eyrie:lint` (Symfony), `eyrie:warm` (Laravel) o [PHPStan](code-tools.md#phpstan) in CI. Vedi anche [Errori](errors.md) e il [riferimento delle eccezioni](../api/exceptions.md#untranslatableexpression).

Limiti attuali:

- La closure ha esattamente un parametro, e il suo corpo è una sola espressione (una arrow function, o una closure con un solo `return`).
- Due query sulla stessa riga non possono avere closure diverse con lo stesso operatore, gli stessi parametri e le stesse variabili: PHP fornisce solo la riga di una closure. Mettile su righe separate, o lascia che lo faccia [PHP-CS-Fixer o Rector](code-tools.md).
