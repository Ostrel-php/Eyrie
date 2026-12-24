---
title: MySQL y MariaDB
description: "Usar Eyrie en MySQL 8.4 o MariaDB 10.11, o posterior: conexión, textos, fechas, migraciones, triggers y procedimientos."
source_blob: e384e419b5e4
---

Eyrie funciona en MySQL 8.4 o posterior, y en MariaDB 10.11 o posterior, con la extensión `pdo_mysql`. Las entidades y las closures son las mismas que en PostgreSQL, y significan lo mismo:

```php
use Eyrie\Database;

$pdo = \PDO::connect('mysql:host=localhost;dbname=app;charset=utf8mb4', 'app', 'secret', [\Pdo\Mysql::ATTR_FOUND_ROWS => true]);
$db = new Database($pdo, __DIR__.'/var/eyrie');
```

- **`charset=utf8mb4`** es obligatorio: Eyrie rechaza una conexión con otro juego de caracteres.
- **`ATTR_FOUND_ROWS`** hace que `update()` devuelva el número de filas encontradas, como en PostgreSQL, y no solo el de las filas cuyos valores cambian.

Cuando una closure abre la conexión, indica el driver:

```php
$db = new Database(fn() => \PDO::connect('mysql:...'), __DIR__.'/var/eyrie', driver: 'mysql');
```

En un framework, todo esto viene de la configuración: una URL `mysql://app:secret@localhost:3306/app` para [Symfony](symfony.md), una conexión `mysql` para [Laravel](laravel.md).

Eyrie cambia la sesión de su conexión: modo estricto, UTC, y nombres entre comillas dobles, como en el SQL estándar. No compartas esta conexión con código que escribe textos entre comillas dobles.

**Para MariaDB,** indica el driver `mariadb`: en el constructor, en una URL `mariadb://`, o con una conexión `mariadb` de Laravel. Una URL `mysql://` que contiene `serverVersion=11.8.10-MariaDB`, como para Doctrine, también funciona. Eyrie lanza una excepción cuando el servidor no es el que indica el driver.

## Los textos

Por defecto, MySQL ignora las mayúsculas y los acentos: `'ada' = 'ÀDA'`. Las tablas creadas por Eyrie comparan los textos exactamente, como PHP, con la colación `utf8mb4_0900_bin`, o `utf8mb4_nopad_bin` en MariaDB. Esto vale también para los grupos y las restricciones de unicidad.

Un `string` es un `LONGTEXT`. En una clave, un índice, una restricción de unicidad o una clave foránea, es un `VARCHAR(255)`, porque MySQL solo indexa un texto de tamaño limitado. `#[Column]` da otro tamaño:

```php
#[Entity(table: 'customers')]
#[Index('name')]
final class Customer
{
    public private(set) int $id;

    public string $name;                                             // VARCHAR(255): indexada

    #[Unique, Column(type: 'VARCHAR(100)')]
    public string $email;                                            // VARCHAR(100)

    #[Column(type: 'VARCHAR(50) COLLATE utf8mb4_unicode_ci')]
    public string $city;                                             // ignora mayúsculas y acentos

    public string $notes;                                            // LONGTEXT
}
```

Un texto más largo se rechaza, nunca se corta. Para `#[Index(expression: 'lower(email)')]`, da a la columna un tipo `VARCHAR`.

## Lo que difiere de PostgreSQL

- **Las fechas** son columnas `DATETIME(6)` en UTC. Escríbelas así si insertas filas sin Eyrie.
- **Las zonas horarias:** `format()`, `modify()` y `setTimezone()` necesitan las zonas horarias del servidor cuando la de PHP no es UTC. Cárgalas una vez, con `mariadb-tzinfo-to-sql` en MariaDB:

```bash
mysql_tzinfo_to_sql /usr/share/zoneinfo | mysql --user=root --password mysql
```

- **Un número comparado con un texto:** MySQL por sí solo considera que `'1abc'` es igual a `1`, y `'abc'` a `0`. Eyrie compara los textos, y rechaza un texto que no es un número para una columna de números.
- **Las claves:** una clave calculada por un valor por defecto, como `(UUID())`, no se puede volver a leer. Dala en PHP.
- **`#[Generated]`:** los valores se leen con una consulta más por cada entidad.
- **Las claves foráneas** se comprueban de inmediato, y no al final de la transacción. Inserta dos entidades que se refieren la una a la otra una sin la otra, y luego actualiza.
- **`foreach` sobre una consulta:** el driver guarda todo el resultado en memoria, unos 5 MB para 100 000 filas de tres columnas.
- **Una división por cero** da `null` en una consulta, mientras que PostgreSQL lanza un error.
- **JSON:** `->>` necesita otra sintaxis en [`#[SqlFunction]`](types.md#json):

```php
#[SqlFunction(expression: "JSON_UNQUOTE(JSON_EXTRACT({0}, CONCAT('$.', {1})))")]
public static function text(array $json, string $key): ?string
```

`from(function: ...)` y las opciones `where` y `using` de un índice se rechazan.

## Lo que difiere en MariaDB

- **Los valores calculados:** las claves y los valores de `#[Generated]` los devuelve el propio `insert()`, también para una clave como `(UUID())`.
- **Los índices:** no existe un índice sobre una expresión. Da la expresión a una propiedad, `#[Generated('lower(email)')]`, e indexa esta propiedad.
- **`forUpdate()` y `forShare()`** bloquean también las filas leídas con `include()` o a través de una relación. `forShare()` se escribe `LOCK IN SHARE MODE`.
- **El JSON** se guarda como un texto, con el orden de sus claves. Aun así, dos valores se comparan sin ese orden.

## Cambiar las tablas

Las [migraciones](migrations.md) se generan y se comprueban como en PostgreSQL, con estas diferencias:

- **Una migración que falla no se cancela:** MySQL confirma después de cada `CREATE` y `ALTER`. `eyrie:migrations:status` la muestra como `failed`. Corrige el archivo a partir de la sentencia que falló, y ejecuta `eyrie:migrations:run`: continúa desde ahí.
- **En tablas existentes,** se conservan los tipos que contienen los mismos valores, como `INT` o `DATETIME`. Los textos que ignoran las mayúsculas se convierten: comprueba antes los valores únicos, e indica la colación de las columnas que quieras dejar como están. Cada `MODIFY COLUMN` copia la tabla: agrúpalos en un solo `ALTER TABLE` si es grande.
- **`createTables()`** no puede ejecutarse en una transacción.
- **Una conexión persistente** conserva las tablas temporales y las variables de la petición anterior.

## Funciones, procedimientos y triggers

Funcionan como en [Funciones y triggers](database.md), con el SQL de MySQL en los archivos. Una función o un procedimiento se escribe tal cual, sin `DELIMITER`:

```sql
-- database/initials.sql
CREATE FUNCTION initials(name TEXT) RETURNS TEXT DETERMINISTIC
BEGIN
    RETURN UPPER(LEFT(name, 2));
END
```

Un trigger de MySQL contiene su propio código: `function` nombra el archivo de su cuerpo.

```php
#[Trigger(before: ['insert', 'update'], function: 'set_line_total')]
```

```sql
-- database/set_line_total.sql
SET NEW.total = NEW.unit_price * NEW.quantity
```

- Se crea un trigger por cada operación, con el nombre de la tabla: `order_lines_set_line_total_insert`.
- Las opciones `when` y `each: 'statement'` y la operación `truncate` se rechazan: escribe la condición en el cuerpo, con `IF`.
- **Los permisos:** con su registro binario, activado por defecto, MySQL solo deja que un administrador cree una función o un trigger. Ejecuta las migraciones con un usuario así, o activa `log_bin_trust_function_creators`. Los procedimientos no necesitan este permiso.
