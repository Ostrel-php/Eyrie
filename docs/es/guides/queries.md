---
title: Escribir consultas
description: Filtra, ordena, pagina y proyecta con Eyrie.
source_blob: 0c99e1ee0443
---

Una consulta empieza con `$db->from(Entity::class)` y encadena operadores. Cada operador devuelve una nueva consulta: una consulta se puede guardar y reutilizar como base.

```php
$active = $db->from(User::class)->where(fn(User $u) => $u->status === UserStatus::Active);

$recent = $active->orderByDescending(fn(User $u) => $u->createdAt)->take(10);
$adults = $active->where(fn(User $u) => $u->age >= 18);
```

## Filtrar

`where()` recibe una closure con un parámetro, la entidad, que devuelve una condición. Varios `where()` se combinan con `AND`:

```php
$db->from(User::class)
    ->where(fn(User $u) => $u->age >= $min)
    ->where(fn(User $u) => str_ends_with($u->email, '@example.com'));
```

Las variables que usa la closure se leen al ejecutar la consulta y se envían como parámetros SQL: nunca se concatenan en el SQL.

## Ordenar

`orderBy()` ordena de forma ascendente y `orderByDescending()` de forma descendente. Cada llamada añade un criterio de ordenación:

```php
$db->from(User::class)
    ->orderByDescending(fn(User $u) => $u->createdAt)
    ->orderBy(fn(User $u) => strtolower($u->email));
```

`orderBy()` también acepta un `SortDirection`, el enum de PHP 8.6, disponible en PHP 8.4 y 8.5 mediante `symfony/polyfill-php86`:

```php
->orderBy(fn(User $u) => $u->age, \SortDirection::Descending)
```

## Paginar

`skip()` y `take()` se traducen a `OFFSET` y `LIMIT`:

```php
$page = $db->from(User::class)->orderBy(fn(User $u) => $u->id)->skip(40)->take(20)->toList();
```

## Proyecciones

`select()` lee solo las columnas que necesitas y construye el resultado directamente, sin crear entidades.

En una clase, con argumentos posicionales o con nombre:

```php
$summaries = $db->from(User::class)
    ->select(fn(User $u) => new UserSummary($u->id, label: $u->firstName . ' ' . $u->lastName))
    ->toList();
```

En un array, o en un único valor:

```php
$rows = $db->from(User::class)->select(fn(User $u) => ['id' => $u->id, 'email' => $u->email])->toList();
$emails = $db->from(User::class)->select(fn(User $u) => $u->email)->toList();
```

Una propiedad seleccionada tal cual conserva su tipo PHP: una fecha es un `DateTimeImmutable` y un enum es un caso del enum. Un valor que no depende de la entidad, como una variable, se pasa al resultado sin pasar por la base de datos.

## Contar y agregar

Estos métodos ejecutan la consulta y devuelven un único valor. Tienen en cuenta `where()`, `take()` y `skip()`:

| Método | Devuelve |
|---|---|
| `count()` | El número de filas |
| `any()`, `any(fn(Order $o) => ...)` | Si alguna fila coincide |
| `sum(fn(Order $o) => $o->amount)` | La suma, `0` si no hay filas, como `array_sum([])` |
| `average(fn(Order $o) => $o->amount)` | La media como `float`, o `null` si no hay filas |
| `min(...)`, `max(...)` | El valor más pequeño o más grande, o `null` si no hay filas. Una propiedad conserva su tipo PHP, como una fecha |

## Agrupar

`groupBy()` recibe la clave de los grupos y después una closure que convierte cada grupo en un resultado. Esa closure recibe la clave y las filas del grupo, y las agrega con las funciones de PHP:

```php
$totals = $db->from(Order::class)->groupBy(
    fn(Order $o) => $o->user->country?->code,
    fn(?string $country, array $orders) => [
        'country' => $country,
        'orders' => count($orders),
        'total' => array_sum(array_column($orders, 'amount')),
        'largest' => max(array_map(fn(Order $o) => $o->amount, $orders)),
    ],
)->toList();
// SELECT "t0.user.country"."code", COUNT(*), SUM(t0."amount"), MAX(t0."amount") FROM "orders" t0 ... GROUP BY 1 ORDER BY 1
```

| PHP | SQL |
|---|---|
| `count($rows)` | `COUNT(*)` |
| `array_sum(array_column($rows, 'amount'))` | `SUM(amount)` |
| `array_sum(array_map(fn($o) => ..., $rows))` | `SUM(...)` |
| `min(...)`, `max(...)` de `array_column()` o `array_map()` | `MIN(...)`, `MAX(...)` |

La closure de resultado conserva su significado en PHP: con los mismos grupos en memoria, devuelve los mismos resultados. Los grupos se ordenan por clave, y `orderBy()` todavía no se puede combinar con `groupBy()`.

## Filtrar y ordenar en tiempo de ejecución

Un filtro o una ordenación elegidos por un cliente, como el nombre de un campo en una query string, no son una closure escrita en el código. `wherePath()` y `orderByPath()` reciben en su lugar la ruta de una propiedad:

```php
$query = $db->from(User::class)
    ->wherePath('age', '>=', 18)
    ->wherePath('email', 'startsWith', $search, ignoreCase: true)
    ->wherePath('country.code', 'in', ['FR', 'GB'])
    ->orderByPath('createdAt', \SortDirection::Descending);
```

La ruta se comprueba con el mapeo y puede seguir relaciones many-to-one. El valor siempre se envía como parámetro. Operadores: `=`, `<>`, `<`, `<=`, `>`, `>=`, `in`, `startsWith`, `endsWith` y `contains`.

## Ejecutar una consulta

| Método | Devuelve |
|---|---|
| `toList()` | Todas las filas, como entidades o como la proyección |
| `first()` | La primera fila, o `null` |
| `toSql()` | El SQL y sus parámetros, sin ejecutar la consulta |
