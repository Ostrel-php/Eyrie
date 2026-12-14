---
title: Escribir consultas
description: Filtra, ordena, pagina y proyecta con Eyrie.
source_blob: 22044282ae60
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

## Ejecutar una consulta

| Método | Devuelve |
|---|---|
| `toList()` | Todas las filas, como entidades o como la proyección |
| `first()` | La primera fila, o `null` |
| `toSql()` | El SQL y sus parámetros, sin ejecutar la consulta |
