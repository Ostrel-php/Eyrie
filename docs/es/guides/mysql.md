---
title: MySQL y MariaDB
description: "Ejecuta Eyrie en MySQL 8.4 o MariaDB 10.11, o posterior: conexión, textos, fechas, migraciones, triggers y procedimientos."
source_blob: 4df15257f1bd
---

Eyrie funciona con MySQL 8.4 o posterior, y con MariaDB 10.11 o posterior, con la extensión `pdo_mysql`. Las entidades y las closures son las mismas que en PostgreSQL, y significan lo mismo:

```php
use Eyrie\Database;

$pdo = \PDO::connect('mysql:host=localhost;dbname=app;charset=utf8mb4', 'app', 'secret', [
    \Pdo\Mysql::ATTR_FOUND_ROWS => true,
    \Pdo\Mysql::ATTR_MULTI_STATEMENTS => false,
]);
$db = new Database($pdo, __DIR__.'/var/eyrie');
```

- **`charset=utf8mb4`** es obligatorio: Eyrie rechaza una conexión con otro conjunto de caracteres, con una `Eyrie\Exception\LogicException`.
- **`ATTR_FOUND_ROWS`** hace que `update()` devuelva el número de filas encontradas, como en PostgreSQL, y no solo el de las filas cuyos valores cambian.
- **`ATTR_MULTI_STATEMENTS => false`** es recomendable: con varias sentencias en un mismo texto, PDO solo informaría de los errores de la primera.

Estos ajustes solo importan sin framework. El bundle de [Symfony](symfony.md) y el service provider de [Laravel](laravel.md) ya abren la conexión con `charset=utf8mb4`, `ATTR_FOUND_ROWS` y `ATTR_MULTI_STATEMENTS => false`: consulta [Opciones de PDO definidas por las integraciones](configuration.md#opciones-de-pdo-definidas-por-las-integraciones).

Cuando una closure abre la conexión, indica el driver. Sin él, la closure se interpreta como una conexión PostgreSQL, y la primera sentencia lanza `Eyrie\Exception\LogicException`:

```php
$db = new Database(fn() => \PDO::connect('mysql:...'), __DIR__.'/var/eyrie', driver: 'mysql');
```

En un framework, todo esto viene de la configuración: una URL `mysql://app:secret@localhost:3306/app` para [Symfony](symfony.md), una conexión `mysql` para [Laravel](laravel.md). La query string de una URL se ignora: `?charset=` no tiene ningún efecto, ya que las integraciones siempre usan `utf8mb4`.

Eyrie modifica la sesión de su conexión: modo estricto, UTC, y nombres entre comillas dobles, como en el SQL estándar. No compartas esta conexión con código que escriba textos entre comillas dobles.

**Para MariaDB,** indica el driver `mariadb`: en el constructor, en una URL `mariadb://`, o con una conexión `mariadb` de Laravel. Una URL `mysql://` que tiene `serverVersion=11.8.10-MariaDB`, como para Doctrine, también funciona. Eyrie lanza una excepción cuando el servidor no es el que indica el driver: `Eyrie\Exception\InvalidArgumentException` en el constructor para un objeto `PDO`, `Eyrie\Exception\LogicException` en la primera sentencia para una closure.

## Los textos

Por defecto, MySQL ignora las mayúsculas y los acentos: `'ada' = 'ÀDA'`. Las tablas creadas por Eyrie comparan los textos de forma exacta, como PHP, con la collation `utf8mb4_0900_bin`, o `utf8mb4_nopad_bin` en MariaDB. También se aplica a los grupos y a las restricciones únicas.

Un `string` es un `LONGTEXT`. En una clave, un índice, una restricción única o una clave foránea, es un `VARCHAR(255)`, porque MySQL solo indexa un texto de tamaño limitado. `#[Column]` da otro tamaño:

```php
#[Entity(table: 'customers')]
#[Index('name')]
final class Customer
{
    public private(set) int $id;

    public string $name;                                             // VARCHAR(255): indexed

    #[Unique, Column(type: 'VARCHAR(100)')]
    public string $email;                                            // VARCHAR(100)

    #[Column(type: 'VARCHAR(50) COLLATE utf8mb4_unicode_ci')]
    public string $city;                                             // ignores case and accents

    public string $notes;                                            // LONGTEXT
}
```

Un texto más largo se rechaza, nunca se corta. Para `#[Index(expression: 'lower(email)')]`, dale a la columna un tipo `VARCHAR`.

## Lo que difiere de PostgreSQL

- **Las fechas** son columnas `DATETIME(6)` en UTC. Escríbelas de esta forma si insertas filas sin Eyrie.
- **Zonas horarias:** `format()`, `modify()` y `setTimezone()` necesitan las zonas horarias del servidor cuando la de PHP no es UTC. Cárgalas una vez, con `mariadb-tzinfo-to-sql` en MariaDB:

```bash
mysql_tzinfo_to_sql /usr/share/zoneinfo | mysql --user=root --password mysql
```

- **Un número comparado con un texto:** solo MySQL considera que `'1abc'` es igual a `1`, y `'abc'` igual a `0`. Eyrie compara los textos, y rechaza un texto que no es un número para una columna de números.
- **Claves:** una clave calculada por un valor por defecto, como `(UUID())`, no se puede volver a leer. Indícala en PHP.
- **`#[Generated]`:** los valores se vuelven a leer con una consulta más por cada entidad.
- **Las claves foráneas** se comprueban inmediatamente, y no al final de la transacción. Inserta dos entidades que se hacen referencia mutuamente una sin la otra y después actualiza.
- **`foreach` sobre una consulta:** el driver guarda el resultado entero en memoria, unos 5 MB para 100 000 filas de tres columnas.
- **Una división por cero** da `null` en una consulta, donde PostgreSQL lanza un error.
- **JSON:** `->>` necesita otra sintaxis en [`#[SqlFunction]`](types.md#json):

```php
#[SqlFunction(expression: "JSON_UNQUOTE(JSON_EXTRACT({0}, CONCAT('$.', {1})))")]
public static function text(array $json, string $key): ?string
```

`from(function: ...)` y las opciones `where` y `using` de un índice se rechazan.

## Lo que difiere en MariaDB

- **Valores calculados:** las claves y los valores de `#[Generated]` los devuelve el propio `insert()`, también para una clave como `(UUID())`.
- **Índices:** un índice sobre una expresión no existe. Asigna la expresión a una propiedad, `#[Generated('lower(email)')]`, e indexa esta propiedad.
- **`forUpdate()` y `forShare()`** también bloquean las filas leídas a través de `include()` o de una relación. `forShare()` se escribe `LOCK IN SHARE MODE`.
- **El JSON** se guarda como texto, con el orden de sus claves. Dos valores se siguen comparando sin tener en cuenta este orden.

## Cambiar las tablas

Las [migraciones](migrations.md) se generan y se comprueban como en PostgreSQL, con estas diferencias:

- **Una migración que falla no se cancela:** MySQL hace commit después de cada `CREATE` y `ALTER`. `eyrie:migrations:status` la muestra como `failed`. Corrige el archivo a partir de la sentencia que ha fallado y después ejecuta `eyrie:migrations:run`: continúa desde ahí.
- **En las tablas existentes,** se conservan los tipos que contienen los mismos valores, como `INT` o `DATETIME`. Los textos que ignoran las mayúsculas se convierten: comprueba antes los valores únicos, e indica la collation de las columnas que haya que conservar tal cual. Cada `MODIFY COLUMN` copia la tabla: agrúpalos en un solo `ALTER TABLE` para una tabla grande.
- **`createTables()`** no se puede ejecutar en una transacción: lanza `Eyrie\Exception\LogicException`, ya que MySQL haría commit de la transacción al crear una tabla. Consulta [Pruebas](testing.md).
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

- Se crea un trigger por cada operación, nombrado según la tabla: `order_lines_set_line_total_insert`.
- Las opciones `when` y `each: 'statement'` y la operación `truncate` se rechazan: escribe la condición en el cuerpo, con `IF`.
- **Permisos:** con su binary log, activado por defecto, MySQL solo permite a un administrador crear una función o un trigger. Ejecuta las migraciones con un usuario así, o activa `log_bin_trust_function_creators`. Los procedimientos no necesitan este permiso.
