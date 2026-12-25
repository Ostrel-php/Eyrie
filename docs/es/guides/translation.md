---
title: Reglas de traducción
description: Lo que puede contener una closure, y cómo la traduce Eyrie a SQL.
source_blob: d9dfa9cddc0b
---

Eyrie lee el código de una closure y lo traduce a SQL. La closure nunca se llama. Esta página enumera lo que se puede escribir en ella: lo que se aplica a la entidad debe estar en las tablas de abajo, y cualquier otra cosa lanza una [`Eyrie\Exception\UntranslatableExpression`](#errores).

La traducción ocurre cuando la consulta se ejecuta por primera vez (consulta [Cuándo se ejecuta la consulta](queries.md#cuándo-se-ejecuta-la-consulta)), cuando se llama a `toSql()`, o por adelantado con `$db->warm()` y los comandos que lo llaman. El resultado se almacena en caché: una closure se traduce una vez por caché. La [regla de PHPStan](code-tools.md#phpstan) y `eyrie:lint` también traducen las closures, para señalar los errores antes de que se ejecute el código.

El SQL de esta página es el de PostgreSQL. MySQL, MariaDB y SQLite escriben las mismas operaciones en su propia sintaxis, con el mismo resultado, salvo las diferencias enumeradas en [MySQL y MariaDB](mysql.md#lo-que-difiere-de-postgresql) y [SQLite](sqlite.md#lo-que-difiere-de-postgresql).

Los ejemplos leen las entidades `User` y `Order` de [Escribir consultas](queries.md#las-entidades-de-esta-página), con dos propiedades nullables más en `User`: `public ?string $nickname` y `public ?int $bonus`.

## Operadores

| PHP | SQL (PostgreSQL) |
|---|---|
| `==`, `===` | `=` |
| `!=`, `!==` | `<>` |
| `<`, `<=`, `>`, `>=` | `<`, `<=`, `>`, `>=` |
| `&&`, `and`, `\|\|`, `or`, `!` | `AND`, `OR`, `NOT` |
| `+`, `-`, `*`, `%` | `+`, `-`, `*`, `%` |
| `/` | `CAST(... AS DOUBLE PRECISION) / ...`: `7 / 2` es `3.5`, como en PHP |
| `.` | `\|\|` |
| `$a ?? $b` | `COALESCE(a, b)` |
| `$c ? $a : $b` | `CASE WHEN c THEN a ELSE b END` |

## Funciones

Estas son las únicas funciones de PHP que se pueden aplicar a un valor de la entidad:

| PHP | SQL (PostgreSQL) |
|---|---|
| `str_starts_with($u->email, $x)` | `email LIKE 'x%'` |
| `str_ends_with($u->email, $x)` | `email LIKE '%x'` |
| `str_contains($u->email, $x)` | `email LIKE '%x%'` |
| `in_array($u->id, $ids)` | `id = ANY(?)`, `id IN (...)` en las demás bases de datos |
| `strtolower`, `mb_strtolower` | `LOWER` |
| `strtoupper`, `mb_strtoupper` | `UPPER` |
| `strlen` | `OCTET_LENGTH` |
| `mb_strlen` | `CHAR_LENGTH` |
| `trim`, `ltrim`, `rtrim` | `BTRIM`, `LTRIM`, `RTRIM`, con los caracteres que elimina PHP |
| `mb_substr($u->email, 0, 3)` | `SUBSTRING(email FROM 1 FOR 3)` |
| `mb_strpos($u->email, '@')` | `POSITION('@' IN email) - 1`, `false` cuando no se encuentra el texto, como en PHP |
| `abs`, `sqrt` | `ABS`, `SQRT` |

Los caracteres `%` y `_` de un valor de `LIKE` se escapan: `str_contains($u->email, '_')` busca un guion bajo, no cualquier carácter. Una lista vacía en `in_array()` no coincide con ninguna fila.

Un texto que depende de la entidad se compara sin `LIKE`: `str_contains($u->email, $u->firstName)` se convierte en `POSITION(first_name IN email) > 0`.

La lista pasada a `in_array()` no debe depender de la entidad.

`array_any()`, `array_all()` y `count()` leen relaciones de colección, y `->` sigue relaciones many-to-one: consulta [Relaciones](relations.md).

También se pueden llamar las funciones de la aplicación marcadas con `#[SqlFunction]`: consulta [Funciones en las closures](database.md#funciones-en-las-closures).

### Lo que se rechaza

Cualquier otra función, método o construcción aplicada a la entidad lanza una `UntranslatableExpression`. Los casos habituales:

| Rechazado | Escribe en su lugar |
|---|---|
| `isset($u->nickname)`, `empty($u->nickname)` | `$u->nickname !== null`, `$u->nickname === null \|\| $u->nickname === ''` |
| `is_null($u->nickname)` | `$u->nickname === null` |
| `substr()`, `strpos()` | `mb_substr()`, `mb_strpos()`: `substr()` y `strpos()` cuentan bytes, mientras que la base de datos cuenta caracteres |
| `round()`, `floor()`, `ceil()` | Un `#[SqlFunction]`, o un cálculo en PHP después de la consulta |
| `match (...)` | `$c ? $a : $b` |
| `$u instanceof User` | Nada: la entidad de una consulta siempre es de su clase |
| `$u->fullName()`, un getter | Las propiedades que lee, como `$u->firstName . ' ' . $u->lastName` |

La [regla de Rector](code-tools.md#rector) `TranslatableClosureRector` reescribe algunos de ellos automáticamente: `substr()`, `strpos()`, `isset()`, `is_null()` y un getter que devuelve una propiedad pública.

Estas restricciones solo se aplican a lo que depende de la entidad: consulta [Valores calculados en PHP](#valores-calculados-en-php).

## Fechas

Los métodos de `DateTimeImmutable` se pueden llamar sobre una fecha:

| PHP | Significado |
|---|---|
| `$o->placedAt->modify('+1 month')` | Desplaza una fecha: números con `second`, `minute`, `hour`, `day`, `week`, `month` o `year` |
| `$o->placedAt->diff($date)->days` | Número de días completos entre dos fechas |
| `$o->placedAt->format('Y-m')` | Texto de una fecha. El patrón debe ser un literal |
| `$o->placedAt->setTimezone($zone)` | Cambia la zona horaria de las llamadas que siguen |

Dan el resultado de PHP, en su zona horaria por defecto, sea cual sea la de la base de datos: un mes después del 31 de enero es el 3 de marzo. Las fechas de las entidades también están en esta zona horaria.

Una columna sin zona horaria (`TIMESTAMP`, `DATE`) debe indicarlo, con `#[Column(type: 'TIMESTAMP')]`. En `where()`, prefiere un rango como `$o->placedAt >= $start && $o->placedAt < $end` a un `format()`: puede usar un índice.

## Valores calculados en PHP

Una parte de la closure que no usa la entidad se calcula en PHP cuando se ejecuta la consulta, y después se envía como parámetro. Puede contener cualquier cosa que PHP permita:

```php
fn(User $u) => $u->createdAt > new \DateTimeImmutable('-30 days')
fn(User $u) => $u->status === UserStatus::Active
fn(User $u) => $u->age >= $this->minimumAge && $u->age < self::MAXIMUM_AGE
fn(User $u) => $u->age > $filter->minimumAge()
```

Los enums se envían como su valor, y los objetos de valor como el valor de su columna. Las fechas se envían en el formato de la base de datos: `Y-m-d H:i:s.uP` en PostgreSQL, un texto en UTC en [SQLite](sqlite.md#lo-que-difiere-de-postgresql), y un `DATETIME(6)` en UTC en [MySQL y MariaDB](mysql.md#lo-que-difiere-de-postgresql).

## Valores nulos

Eyrie conserva el comportamiento de `null` de PHP, que SQL no sigue por defecto:

- `$u->nickname === null` se convierte en `IS NULL`.
- `$u->nickname === $nickname` se convierte en `IS NULL` cuando `$nickname` es `null` en tiempo de ejecución.
- `$u->nickname !== 'ada'` también incluye las filas donde `nickname` es `NULL`, como en PHP.
- Una negación es exactamente lo contrario de su condición: `!($u->nickname === 'ada')` y `!in_array($u->nickname, ['ada'])` también incluyen las filas `NULL`. Un `null` en la lista de `in_array()` también las incluye.
- Dos columnas nullables que son ambas `NULL` son iguales.

Dos excepciones:

- `<`, `<=`, `>` y `>=` son falsos cuando un lado es `NULL`, mientras que PHP dice que `null < 5` es verdadero. Comprueba `null` de forma explícita cuando esas filas importen: `$u->age === null || $u->age < 18`.
- Un cálculo con `null` da `null`, como en SQL, mientras que PHP interpreta `null` como `0` o una cadena vacía. Con un bonus `null`, `$u->bonus + 1` es `NULL` en la base de datos y `1` en PHP, y `$u->firstName . $u->nickname` es `NULL`. Elige el valor con `??`: `($u->bonus ?? 0) + 1`, `$u->firstName . ($u->nickname ?? '')`. Consulta el [ADR 0006](../../adr/0006-null-semantics.md).

## El operador pipe

A partir de PHP 8.5, el operador pipe se puede usar en una closure:

```php
fn(User $u) => ($u->email |> trim(...) |> strtolower(...)) === $email
fn(User $u) => $u->email |> (fn(string $e) => str_ends_with($e, '.org'))
```

En PHP 8.6, también puede ir seguido de una aplicación parcial: `$u->email |> str_starts_with(?, 'admin')`.

## Errores

Una closure que no se puede traducir lanza una `Eyrie\Exception\UntranslatableExpression` cuando se traduce: cuando la consulta se ejecuta por primera vez, o cuando se llama a `toSql()` o `warm()`. Construir la consulta con `where()` no lanza ninguna excepción. El mensaje da la expresión, su archivo y su línea. Como las demás excepciones de Eyrie, implementa `Eyrie\Exception\EyrieException`:

```
Expression cannot be translated to SQL: `$u->fullName()` (src/Repository/UserQueries.php:42)
```

Nada se evalúa en memoria en su lugar: una consulta o se ejecuta en la base de datos, o falla. Para encontrar estos errores antes de producción, ejecuta `eyrie:lint` (Symfony), `eyrie:warm` (Laravel) o [PHPStan](code-tools.md#phpstan) en la CI. Consulta también [Errores](errors.md) y la [referencia de las excepciones](../api/exceptions.md#untranslatableexpression).

Límites actuales:

- La closure tiene exactamente un parámetro, y su cuerpo es una sola expresión (una arrow function, o una closure con un solo `return`).
- Dos consultas en la misma línea no pueden tener closures distintas con el mismo operador, parámetros y variables: PHP solo indica la línea de una closure. Ponlas en líneas separadas, o deja que [PHP-CS-Fixer o Rector](code-tools.md) lo hagan.
