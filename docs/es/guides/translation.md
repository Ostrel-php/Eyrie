---
title: Reglas de traducción
description: Lo que puede contener una closure y cómo Eyrie la traduce a SQL.
source_blob: 6f16dc52a334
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
| `in_array($u->id, $ids)` | `id = ANY(...)` |
| `strtolower`, `mb_strtolower` | `LOWER` |
| `strtoupper`, `mb_strtoupper` | `UPPER` |
| `strlen` | `OCTET_LENGTH` |
| `mb_strlen` | `CHAR_LENGTH` |
| `trim`, `ltrim`, `rtrim` | `BTRIM`, `LTRIM`, `RTRIM`, con los caracteres que elimina PHP |
| `mb_substr($u->email, 0, 3)` | `SUBSTRING(email FROM 1 FOR 3)` |
| `mb_strpos($u->email, '@')` | `POSITION('@' IN email) - 1`, `false` si no se encuentra el texto, como en PHP |
| `abs`, `sqrt` | `ABS`, `SQRT` |

Los caracteres `%` y `_` de un valor `LIKE` se escapan: `str_contains($u->email, '_')` busca un guion bajo, no cualquier carácter. Una lista vacía en `in_array()` no coincide con ninguna fila.

Un texto que depende de la entidad se compara sin `LIKE`: `str_contains($u->email, $u->firstName)` se convierte en `POSITION(first_name IN email) > 0`.

La lista pasada a `in_array()` no debe depender de la entidad.

`array_any()`, `array_all()` y `count()` leen las relaciones de tipo colección, y `->` sigue las relaciones many-to-one: consulta [Relaciones](relations.md).

`substr()` y `strpos()` cuentan bytes, mientras que la base de datos cuenta caracteres: se rechazan, usa su versión `mb_`.

## Fechas

Los métodos de `DateTimeImmutable` se pueden llamar sobre una fecha:

| PHP | Significado |
|---|---|
| `$o->placedAt->modify('+1 month')` | Desplaza una fecha: números con `second`, `minute`, `hour`, `day`, `week`, `month` o `year` |
| `$o->placedAt->diff($date)->days` | Número de días completos entre dos fechas |
| `$o->placedAt->format('Y-m')` | Texto de una fecha. El patrón debe ser un literal |
| `$o->placedAt->setTimezone($zone)` | Cambia la zona horaria de las llamadas siguientes |

Dan el resultado de PHP, en su zona horaria por defecto, sea cual sea la de la base de datos: un mes después del 31 de enero es el 3 de marzo. Las fechas de las entidades también están en esa zona horaria.

Una columna sin zona horaria (`TIMESTAMP`, `DATE`) debe indicarlo, con `#[Column(type: 'TIMESTAMP')]`. En `where()`, prefiere un intervalo como `$o->placedAt >= $start && $o->placedAt < $end` a un `format()`: puede usar un índice.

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
- Una negación es exactamente lo contrario de su condición: `!($u->nickname === 'ada')` y `!in_array($u->nickname, ['ada'])` también incluyen las filas `NULL`. Un `null` en la lista de `in_array()` también las incluye.
- Dos columnas que admiten nulos son iguales cuando ambas valen `NULL`.

Una excepción: `<`, `<=`, `>` y `>=` son falsos cuando uno de los lados es `NULL`, mientras que para PHP `null < 5` es verdadero. Comprueba `null` de forma explícita cuando esas filas importen: `$u->age === null || $u->age < 18`.

## El operador pipe

A partir de PHP 8.5, el operador pipe se puede usar en una closure:

```php
fn(User $u) => ($u->email |> trim(...) |> strtolower(...)) === $email
fn(User $u) => $u->email |> (fn(string $e) => str_ends_with($e, '.org'))
```

En PHP 8.6, también puede ir seguido de una aplicación parcial: `$u->email |> str_starts_with(?, 'admin')`.

## Errores

Una closure que no se puede traducir lanza una `Eyrie\Exception\UntranslatableExpression` la primera vez que se construye la consulta, con la expresión, su archivo y su línea. Como las demás excepciones de Eyrie, implementa `Eyrie\Exception\EyrieException`:

```
Expression cannot be translated to SQL: `$u->fullName()` (src/Repository/UserQueries.php:42)
```

Nada se evalúa en memoria en su lugar: una consulta o se ejecuta en la base de datos o falla.

Límites actuales:

- La closure tiene exactamente un parámetro, y su cuerpo es una única expresión (una arrow function, o una closure con un único `return`).
- Dos consultas en la misma línea no pueden tener closures distintas con el mismo operador, los mismos parámetros y las mismas variables: PHP solo indica la línea de una closure. Ponlas en líneas separadas, o deja que lo hagan [PHP-CS-Fixer o Rector](code-tools.md).
