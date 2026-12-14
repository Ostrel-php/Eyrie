---
title: Primeros pasos
description: Mapea una entidad y escribe una primera consulta con Eyrie.
source_blob: d72114a47a9c
---

Esta página mapea una clase a una tabla y después la consulta.

:::caution
Eyrie es un spike técnico: todavía no está publicado en Packagist y cualquier API puede cambiar.
:::

## Requisitos

- PHP 8.4.28 o superior en la rama 8.4, 8.5.13 o superior en la rama 8.5, o PHP 8.6
- La extensión `pdo`, con PostgreSQL (le seguirán otras bases de datos)

## Mapear una entidad

Una entidad es una clase con el atributo `#[Entity]`. Cada propiedad no estática se mapea a una columna con nombre en snake case: `createdAt` se lee de `created_at`.

```php
use Eyrie\Mapping\Column;
use Eyrie\Mapping\Entity;

#[Entity(table: 'users')]
final class User
{
    public function __construct(
        public readonly int $id,
        public string $email,
        public int $age,
        public UserStatus $status,
        public ?string $nickname,
        #[Column(name: 'registered_at')]
        public \DateTimeImmutable $createdAt,
    ) {}
}
```

- Sin `table`, el nombre de la tabla es el nombre de la clase en snake case.
- `#[Column(name: ...)]` define el nombre de una columna que no sigue la convención.
- Tipos soportados: `int`, `float`, `bool`, `string`, `DateTimeImmutable` y los backed enums. Un tipo nullable se mapea a una columna que admite `NULL`.

Las entidades se crean sin llamar a su constructor, por lo que se admiten las propiedades readonly y privadas.

## Crear el objeto de base de datos

`Database` recibe una conexión PDO y un directorio de caché, donde se guardan las consultas traducidas:

```php
use Eyrie\Database;

$db = new Database(
    new \PDO('pgsql:host=localhost;dbname=app', 'app', 'secret'),
    __DIR__ . '/var/cache/eyrie',
);
```

`Database` no guarda ningún estado ligado a una petición: créalo una sola vez, también en modo worker.

## Una primera consulta

```php
$adults = $db->from(User::class)
    ->where(fn(User $u) => $u->age >= 18)
    ->orderBy(fn(User $u) => $u->email)
    ->toList();
```

`toList()` devuelve objetos `User`. La closure nunca se llama: Eyrie lee su código y lo traduce a SQL.

Para ver el SQL generado sin ejecutarlo, llama a `toSql()`:

```php
[$sql, $parameters] = $db->from(User::class)
    ->where(fn(User $u) => $u->age >= $min)
    ->toSql();
// SELECT t0."id", ... FROM "users" t0 WHERE (t0."age" >= ?)   [18]
```

## Siguientes pasos

- [Escribir consultas](guides/queries.md): filtros, ordenación, paginación y proyecciones.
- [Relaciones](guides/relations.md): mapeo, navegación y carga de relaciones.
- [Escribir datos](guides/writes.md): inserción, actualización, eliminación y transacciones.
- [Reglas de traducción](guides/translation.md): lo que se puede escribir en una closure.
- [Caché y runtimes](guides/runtimes.md): php-fpm, FrankenPHP y el modo worker.
