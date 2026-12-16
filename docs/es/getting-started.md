---
title: Primeros pasos
description: Mapea una entidad y escribe una primera consulta con Eyrie.
source_blob: 5427d7ab6af2
---

Esta página instala Eyrie, mapea una clase a una tabla y después la consulta.

:::caution
Eyrie está en sus versiones 0.x: su API puede cambiar entre dos versiones menores. Lee el registro de cambios antes de actualizar.
:::

## Requisitos

- PHP 8.4.28 o superior en la rama 8.4, 8.5.13 o superior en la rama 8.5, o PHP 8.6
- PostgreSQL con la extensión `pdo_pgsql`, [MySQL](guides/mysql.md) 8.4 o MariaDB 10.11 con `pdo_mysql`, o [SQLite](guides/sqlite.md) 3.40 con `pdo_sqlite`
- La extensión `mbstring`

## Instalación

```bash
composer require ostrel-php/eyrie
```

En una aplicación Symfony o Laravel, sigue la guía de [Symfony](guides/symfony.md) o de [Laravel](guides/laravel.md) en lugar de crear el objeto `Database` que se muestra más abajo: el framework lo crea por ti.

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

## Crear la tabla

Si la tabla todavía no existe, Eyrie la escribe como una migración SQL, a partir de la entidad:

```bash
composer require symfony/console
vendor/bin/eyrie migrations:generate create_users
vendor/bin/eyrie migrations:run
```

La guía [Migraciones](guides/migrations.md) muestra el archivo `eyrie.php` que leen estos comandos y cómo adoptar una base de datos existente.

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
- [Migraciones](guides/migrations.md): creación y modificación de las tablas a partir de las entidades.
- [Symfony](guides/symfony.md), [Laravel](guides/laravel.md) y [Ostrel](guides/ostrel.md): usa Eyrie en tu framework.
- [Reglas de traducción](guides/translation.md): lo que se puede escribir en una closure.
- [Caché y runtimes](guides/runtimes.md): php-fpm, FrankenPHP y el modo worker.
