---
title: Reglas de traducción
description: Lo que puede contener una closure y cómo Eyrie la traduce a SQL.
source_blob: 41e0893c7830
---

Eyrie lee el código de una closure y lo traduce a SQL. La closure nunca se llama. Esta página enumera lo que se puede escribir en ella.

## Operadores

| PHP | SQL |
|---|---|
| `==`, `===` | `=` |
| `!=`, `!==` | `<>` |
| `<`, `<=`, `>`, `>=` | `<`, `<=`, `>`, `>=` |
| `&&`, `and`, `\|\|`, `or`, `!` | `AND`, `OR`, `NOT` |
| `+`, `-`, `*`, `%` | `+`, `-`, `*`, `%` |
| `/` | `CAST(... AS DOUBLE PRECISION) / ...`: `7 / 2` vale `3.5`, como en PHP |
| `.` | `\|\|` |
| `$a ?? $b` | `COALESCE(a, b)` |
| `$c ? $a : $b` | `CASE WHEN c THEN a ELSE b END` |

## Funciones

| PHP | SQL |
|---|---|
| `str_starts_with($u->email, $x)` | `email LIKE 'x%'` |
| `str_ends_with($u->email, $x)` | `email LIKE '%x'` |
| `str_contains($u->email, $x)` | `email LIKE '%x%'` |
| `in_array($u->id, $ids)` | `id IN (...)` |
| `strtolower`, `mb_strtolower` | `LOWER` |
| `strtoupper`, `mb_strtoupper` | `UPPER` |
| `strlen` | `OCTET_LENGTH` |
| `mb_strlen` | `CHAR_LENGTH` |
| `trim` | `TRIM` |
| `abs` | `ABS` |

Los caracteres `%` y `_` de un valor `LIKE` se escapan: `str_contains($u->email, '_')` busca un guion bajo, no cualquier carácter. Una lista vacía en `in_array()` no coincide con ninguna fila.

El segundo argumento de `str_*()` y de `in_array()` no debe depender de la entidad.

`array_any()`, `array_all()` y `count()` leen las relaciones de tipo colección, y `->` sigue las relaciones many-to-one: consulta [Relaciones](relations.md).

## Valores calculados en PHP

Una parte de la closure que no usa la entidad se calcula en PHP al ejecutar la consulta y después se envía como parámetro. Puede contener cualquier cosa que PHP permita:

```php
fn(User $u) => $u->createdAt > new \DateTimeImmutable('-30 days')
fn(User $u) => $u->status === UserStatus::Active
fn(User $u) => $u->age >= $this->minimumAge && $u->age < self::MAXIMUM_AGE
fn(User $u) => $u->age > $filter->minimumAge()
```

Los enums se envían como su valor, y las fechas como cadenas `Y-m-d H:i:s.uP`.

## Valores nulos

Eyrie conserva el comportamiento de PHP con `null`, que SQL no sigue por defecto:

- `$u->nickname === null` se convierte en `IS NULL`.
- `$u->nickname === $nickname` se convierte en `IS NULL` cuando `$nickname` vale `null` en tiempo de ejecución.
- `$u->nickname !== 'ada'` también incluye las filas donde `nickname` es `NULL`, como en PHP.

## El operador pipe

A partir de PHP 8.5, el operador pipe se puede usar en una closure:

```php
fn(User $u) => ($u->email |> trim(...) |> strtolower(...)) === $email
fn(User $u) => $u->email |> (fn(string $e) => str_ends_with($e, '.org'))
```

En PHP 8.6, también puede ir seguido de una aplicación parcial: `$u->email |> str_starts_with(?, 'admin')`.

## Errores

Una closure que no se puede traducir lanza una `Eyrie\Exception\UntranslatableExpression` la primera vez que se construye la consulta, con la expresión, su archivo y su línea:

```
Expression cannot be translated to SQL: `$u->fullName()` (src/Repository/UserQueries.php:42)
```

Nada se evalúa en memoria en su lugar: una consulta o se ejecuta en la base de datos o falla.

Límites actuales:

- La closure tiene exactamente un parámetro, y su cuerpo es una única expresión (una arrow function, o una closure con un único `return`).
- Dos closures distintas con los mismos parámetros y las mismas variables no pueden compartir una línea: ponlas en líneas separadas.
