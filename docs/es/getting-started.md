---
title: Primeros pasos
description: Instala Eyrie, mapea una entidad, crea su tabla, inserta una fila y escribe una primera consulta.
source_blob: 82355b056b46
---

Esta página construye un pequeño proyecto desde cero: instala Eyrie, mapea una clase a una tabla, crea la tabla, inserta una fila y después la consulta. Si se siguen en orden, cada paso funciona tal como está escrito. Los ejemplos usan PostgreSQL; las guías de [MySQL](guides/mysql.md) y [SQLite](guides/sqlite.md) indican las diferencias de las otras bases de datos.

:::note
Eyrie sigue el versionado semántico desde la 1.0: una versión menor o de corrección no rompe la API pública. Si vienes de la 0.12, lee la [guía de actualización](guides/upgrading.md).
:::

## Requisitos

- PHP 8.4.28 o superior en la rama 8.4, 8.5.13 o superior en la rama 8.5, o PHP 8.6
- PostgreSQL con la extensión `pdo_pgsql`, [MySQL](guides/mysql.md) 8.4 o MariaDB 10.11 con `pdo_mysql`, o [SQLite](guides/sqlite.md) 3.40 con `pdo_sqlite`
- La extensión `mbstring`

## Instalación

```bash
composer require ostrel-php/eyrie
```

En una aplicación Symfony o Laravel, sigue la guía de [Symfony](guides/symfony.md) o de [Laravel](guides/laravel.md) en lugar de crear el objeto `Database` de abajo: el framework lo crea por ti, y ofrece los comandos como `bin/console eyrie:...` o `php artisan eyrie:...`.

Las entidades deben cargarse con el autoloader de Composer: Eyrie las encuentra por su nombre de clase. Esta página las coloca en `src/`, bajo el namespace `App\`. Si tu `composer.json` todavía no tiene una sección `autoload`, añade una y después ejecuta `composer dump-autoload`:

```json
{
    "autoload": {
        "psr-4": {
            "App\\": "src/"
        }
    }
}
```

Al final de esta página, el proyecto contiene estos archivos:

```
composer.json
bootstrap.php            creates the Database object
eyrie.php                configures the migration commands
index.php                your code
src/Entity/User.php
src/Entity/UserStatus.php
migrations/              the SQL migrations, generated
var/eyrie/               the cache of the translated queries, generated
```

## Mapear una entidad

Una entidad es una clase con el atributo `#[Entity]`. Sus propiedades se mapean a columnas nombradas en snake case: `createdAt` se lee de `created_at`.

```php
<?php

// src/Entity/User.php
namespace App\Entity;

use Eyrie\Mapping\Column;
use Eyrie\Mapping\Entity;

#[Entity(table: 'users')]
final class User
{
    public private(set) int $id;

    public function __construct(
        public string $email,
        public int $age,
        public UserStatus $status,
        public ?string $nickname,
        #[Column(name: 'registered_at')]
        public \DateTimeImmutable $createdAt,
    ) {}
}
```

El estado es un backed enum. Eyrie almacena el valor de sus casos, aquí una cadena, y lo convierte de nuevo en el caso cuando lee la fila:

```php
<?php

// src/Entity/UserStatus.php
namespace App\Entity;

enum UserStatus: string
{
    case Active = 'active';
    case Banned = 'banned';
}
```

- Sin `table`, el nombre de la tabla es el nombre de la clase en snake case: `OrderLine` lee la tabla `order_line`.
- `#[Column(name: ...)]` define el nombre de una columna que no sigue la convención.
- La clave primaria es la propiedad `id`, salvo que otras propiedades tengan el atributo `#[PrimaryKey]`.
- El `id` lo genera la base de datos. Se declara fuera del constructor, con la visibilidad asimétrica de PHP 8.4: tu código puede leerlo, y Eyrie lo asigna después del insert.
- Se mapea cada propiedad no estática, salvo una propiedad con el atributo `#[NotMapped]` y una propiedad virtual (una propiedad con hooks que no almacena ningún valor, como `public string $label { get => ...; }`).
- Los tipos principales son `int`, `float`, `bool`, `string`, `array` (almacenado como JSON), `\DateTimeImmutable` y los backed enums. Un tipo nullable, como `?string`, mapea una columna que acepta `null`. Los objetos de valor, como una clase `Uuid` o `Money`, se describen en [Tipos de propiedades](guides/types.md).

Eyrie crea las entidades que lee sin llamar a su constructor y después asigna sus propiedades: se admiten las propiedades readonly y privadas.

## Crear el objeto de base de datos

`Database` es el punto de entrada de Eyrie. Recibe una conexión y un directorio de caché, donde se almacenan las consultas traducidas. Créalo en un archivo que el resto del código incluya:

```php
<?php

// bootstrap.php
use Eyrie\Database;

require_once __DIR__.'/vendor/autoload.php';

return new Database(
    new \PDO('pgsql:host=localhost;dbname=app', 'app', 'secret'),
    __DIR__.'/var/eyrie',
);
```

`Database` no guarda ningún estado ligado a una petición: créalo una vez por proceso, también en modo worker.

Eyrie cuenta con que PDO lance una `\PDOException` cuando la base de datos rechaza una sentencia. Es el modo de errores por defecto de PDO desde PHP 8.0 (`PDO::ERRMODE_EXCEPTION`): no lo cambies.

### Opciones del constructor

| Argumento | Por defecto | Descripción |
|---|---|---|
| `pdo` | obligatorio | Un objeto `\PDO`, o una closure que devuelve uno. Con una closure, la conexión la abre la primera sentencia, y se vuelve a abrir en un worker de larga duración cuando la base de datos la ha cerrado. Consulta [Caché y runtimes](guides/runtimes.md#modo-worker). |
| `cacheDir` | obligatorio | El directorio de las consultas traducidas, que se crea si no existe. Vacíalo en cada despliegue y después precaliéntalo: consulta [Caché y runtimes](guides/runtimes.md#precalentar-la-caché). |
| `autoReload` | `true` | Comprueba la fecha de modificación de los archivos fuente, y vuelve a traducir una closure cuando su archivo ha cambiado. Ponlo a `false` en producción. |
| `logger` | `null` | Un `Eyrie\QueryLogger`, que recibe cada sentencia con sus parámetros y su duración. |
| `driver` | `null` | La base de datos, solo necesaria con una closure, ya que la conexión todavía no está abierta: `pgsql` (por defecto), `mysql`, `mariadb` o `sqlite`. Con un objeto `\PDO`, el driver se lee de él, y un valor distinto lanza una `Eyrie\Exception\InvalidArgumentException`. |

Cada método de `Database` se describe en la [referencia de la API](api/database.md).

## Crear la tabla

Eyrie escribe la tabla como una migración SQL, a partir de las entidades. Los comandos de migración se ejecutan con `vendor/bin/eyrie`, que necesita el componente console de Symfony y un archivo `eyrie.php`.

`eyrie.php` devuelve un objeto `Eyrie\Schema\Migrations`: la base de datos, el directorio de las migraciones y los directorios de las entidades:

```php
<?php

// eyrie.php
use Eyrie\Schema\Migrations;

$db = require __DIR__.'/bootstrap.php';

return new Migrations($db, __DIR__.'/migrations', [__DIR__.'/src']);
```

`vendor/bin/eyrie` lee `eyrie.php` en el directorio actual: ejecuta los comandos desde el directorio que lo contiene, aquí la raíz del proyecto.

```bash
composer require symfony/console
vendor/bin/eyrie migrations:generate create_users
vendor/bin/eyrie migrations:run
```

El primer comando escribe un archivo como `migrations/20261224101558_create_users.sql`, que hay que revisar y hacer commit con el código:

```sql
-- Generated by Eyrie from the entities: review it before running it.

CREATE TABLE "users" (
    "id" BIGINT GENERATED BY DEFAULT AS IDENTITY PRIMARY KEY,
    "email" TEXT NOT NULL,
    "age" BIGINT NOT NULL,
    "status" TEXT NOT NULL,
    "nickname" TEXT,
    "registered_at" TIMESTAMPTZ NOT NULL
);
```

El segundo la ejecuta. La guía de [Migraciones](guides/migrations.md) describe los demás comandos y opciones, y cómo adoptar una base de datos existente.

## Insertar una fila

`insert()` escribe la entidad inmediatamente. Después de la llamada, el `id` generado por la base de datos se asigna a la entidad:

```php
<?php

// index.php
use App\Entity\User;
use App\Entity\UserStatus;

$db = require __DIR__.'/bootstrap.php';

$user = new User('ada@example.com', 36, UserStatus::Active, null, new \DateTimeImmutable());
$db->insert($user);      // INSERT INTO "users" (...) VALUES (...) RETURNING "id"

echo $user->id;          // 1
```

No hay unit of work ni `flush()`: cada método de escritura ejecuta sus sentencias cuando se le llama. La guía [Escribir datos](guides/writes.md) cubre las actualizaciones, las eliminaciones y las transacciones.

## Una primera consulta

Añade la consulta a `index.php`:

```php
$min = 18;

$adults = $db->from(User::class)
    ->where(fn(User $u) => $u->age >= $min)
    ->orderBy(fn(User $u) => $u->email)
    ->toList();
```

`toList()` devuelve una lista de objetos `User`. La closure nunca se llama: Eyrie lee su código, lo traduce a SQL y envía el valor de `$min` como parámetro. [Cómo funciona Eyrie](guides/concepts.md) explica esta traducción y cuándo ocurre.

Para ver el SQL generado sin ejecutarlo, llama a `toSql()`. Devuelve el SQL y la lista de sus parámetros:

```php
[$sql, $parameters] = $db->from(User::class)
    ->where(fn(User $u) => $u->age >= $min)
    ->toSql();

// $sql:        SELECT t0."id", t0."email", t0."age", t0."status", t0."nickname", t0."registered_at" FROM "users" t0 WHERE (t0."age" >= ?)
// $parameters: [18]
```

Una closure que no se puede traducir, como una que llama a un método de la entidad, lanza una `Eyrie\Exception\UntranslatableExpression` con su archivo y su línea. Las [Reglas de traducción](guides/translation.md) enumeran lo que puede contener una closure.

## Siguientes pasos

Empieza aquí:

- [Cómo funciona Eyrie](guides/concepts.md): la traducción de las closures, la caché, cuándo se ejecutan las consultas, las escrituras y la carga.

Guías:

- [Escribir consultas](guides/queries.md): filtros, ordenación, paginación, proyecciones, agrupación y bloqueos.
- [Reglas de traducción](guides/translation.md): los operadores y las funciones que puede usar una closure.
- [Relaciones](guides/relations.md): mapear, navegar y cargar relaciones.
- [Escribir datos](guides/writes.md): insertar, actualizar, eliminar, upsert, seguimiento de cambios y transacciones.
- [Soft delete y tenants](guides/soft-delete-and-tenants.md): ocultar las filas eliminadas y aislar las filas de cada tenant.
- [Tipos de propiedades](guides/types.md): JSON, objetos de valor y tipos personalizados.
- [Migraciones](guides/migrations.md): crear y cambiar las tablas a partir de las entidades, y comprobar la base de datos en la CI.
- [Funciones y triggers](guides/database.md): mantener el código de la base de datos junto con la aplicación.
- [Caché y runtimes](guides/runtimes.md): php-fpm, FrankenPHP, el modo worker y el precalentamiento de la caché.
- [Pruebas](guides/testing.md): probar el código que usa Eyrie.
- [MySQL y MariaDB](guides/mysql.md) y [SQLite](guides/sqlite.md): las diferencias de estas bases de datos.
- [Herramientas de calidad de código](guides/code-tools.md): PHPStan, PHP-CS-Fixer y Rector.
- [Migrar desde Doctrine](guides/doctrine.md): convertir una aplicación de Doctrine.
- [Eyrie frente a Doctrine](guides/eyrie-vs-doctrine.md): los dos ORM comparados, funcionalidad por funcionalidad, con mediciones.
- [Errores y resolución de problemas](guides/errors.md): las excepciones de Eyrie y cómo resolverlas.
- [Referencia de configuración](guides/configuration.md): cada opción, con y sin framework.
- [Actualizar](guides/upgrading.md): los cambios que hay que hacer entre dos versiones.

Integraciones:

- [Symfony](guides/symfony.md), [Laravel](guides/laravel.md) y [Ostrel](guides/ostrel.md): usar Eyrie en tu framework.

Referencia:

- [Referencia de la API](api/index.md): cada clase y método público de Eyrie.
