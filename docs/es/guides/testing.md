---
title: Pruebas
description: "Crea las tablas en las pruebas, aísla cada prueba en una transacción, ejecuta pruebas rápidas en SQLite, y comprueba el SQL y el número de sentencias."
source_blob: 55d5d9c7e147
---

Esta página muestra cómo probar el código que usa Eyrie: crear las tablas, mantener las pruebas independientes, elegir la base de datos y comprobar el SQL que envía una consulta. Los ejemplos usan [PHPUnit][phpunit].

## Crear las tablas

Una base de datos de pruebas no necesita migraciones. `createTables()` crea las tablas, los índices y las claves foráneas de las entidades que se encuentran en los archivos o directorios indicados, en PostgreSQL, MySQL, MariaDB y SQLite:

```php
use Eyrie\Database;
use PHPUnit\Framework\TestCase;

final class UserRepositoryTest extends TestCase
{
    private Database $db;

    protected function setUp(): void
    {
        $this->db = new Database(\PDO::connect('sqlite::memory:'), sys_get_temp_dir().'/eyrie-tests');
        $this->db->createTables([__DIR__.'/../src/Entity']);
    }
}
```

- **Necesita una base de datos vacía.** Crea todas las tablas sin comprobar lo que existe: una tabla que ya está ahí hace que la base de datos lance una `\PDOException`.
- **Lanza `Eyrie\Exception\LogicException` cuando no se encuentra ninguna entidad** en las rutas indicadas, por ejemplo después de un error tipográfico en el directorio.
- **No crea las funciones de la base de datos.** En PostgreSQL, MySQL y MariaDB, una entidad con un [`#[Trigger]`](database.md#triggers) hace que lance `Eyrie\Exception\LogicException`: ejecuta las [migraciones](migrations.md) en su lugar, con `$migrations->run()`. SQLite no tiene triggers.
- **En MySQL y MariaDB, no se puede ejecutar en una transacción:** la base de datos hace commit de la transacción al crear una tabla, así que `createTables()` lanza `Eyrie\Exception\LogicException` cuando hay una abierta. Crea las tablas antes de iniciar la transacción de la prueba.

Para probar las propias migraciones, ejecútalas en lugar de `createTables()`: `$migrations->run()` crea las mismas tablas a partir de los archivos del directorio de migraciones, y `$migrations->check()` devuelve `[]` cuando la base de datos coincide con las entidades. Consulta [Migraciones](migrations.md#desde-php).

## Revertir cada prueba

Crear las tablas para cada prueba es lento en un servidor de base de datos. Créalas una vez y después ejecuta cada prueba en una transacción que se revierte en `tearDown()`: cada prueba parte de los mismos datos, y no queda nada en la base de datos. Las pruebas del propio Eyrie usan este patrón:

```php
use Eyrie\Database;
use PHPUnit\Framework\TestCase;

final class OrderServiceTest extends TestCase
{
    private static Database $db;

    public static function setUpBeforeClass(): void
    {
        self::$db = new Database(\PDO::connect('pgsql:host=localhost;dbname=app_test', 'app', 'secret'), sys_get_temp_dir().'/eyrie-tests');
        // the tables are created by the migrations once, before the test suite, or here:
        // self::$db->createTables([__DIR__.'/../src/Entity']);
    }

    protected function setUp(): void
    {
        self::$db->pdo->beginTransaction();
        self::$db->insert(new Customer('Ada'), new Customer('Grace'));   // the data of the test
    }

    protected function tearDown(): void
    {
        self::$db->pdo->rollBack();
    }
}
```

- **La transacción se abre sobre el objeto `PDO`,** a través de `$db->pdo`. Eyrie ve que hay una transacción abierta: `$db->transaction()`, y las escrituras de varias entidades, que se ejecutan en una transacción, usan un savepoint dentro de ella. Su comportamiento es el mismo que en producción, y todo se sigue revirtiendo al final.
- **En MySQL y MariaDB,** una sentencia `CREATE` o `ALTER` hace commit de la transacción. Crea las tablas antes, no durante la prueba.
- **Una prueba que usa su propia conexión,** como un segundo proceso o un segundo objeto `PDO`, no ve las filas de la transacción abierta.

## SQLite en memoria

Una base de datos en memoria no necesita servidor, y cada conexión empieza vacía: es la forma más rápida de probar el código que construye las consultas.

```php
use Eyrie\Database;

$db = new Database(\PDO::connect('sqlite::memory:'), sys_get_temp_dir().'/eyrie-tests');
$db->createTables([__DIR__.'/../src/Entity']);
```

SQLite da los mismos resultados que las demás bases de datos para las consultas que admite, pero no para todo: sin funciones almacenadas ni triggers, otras reglas para los tamaños, los números y los bloqueos. Úsalo como primer nivel, y conserva pruebas sobre la base de datos de producción. [SQLite](sqlite.md#lo-que-difiere-de-postgresql) enumera las diferencias.

### En una aplicación Symfony

Define la URL del entorno de pruebas:

```yaml
# config/packages/eyrie.yaml
when@test:
    eyrie:
        url: 'sqlite:///:memory:'
```

Una base de datos en memoria termina con su conexión. El cliente de pruebas de Symfony arranca un nuevo kernel para cada petición, con una nueva conexión, y las tablas se pierden: llama a `$client->disableReboot()`, o usa un archivo, como `sqlite:///%kernel.project_dir%/var/test.db`.

## Comprobar el SQL de una consulta

`toSql()` traduce una consulta sin ejecutarla, y devuelve el SQL y sus parámetros. No hace falta ninguna conexión:

```php
use Eyrie\Database;

$minimum = 18;
[$sql, $params] = $db->from(User::class)->where(fn(User $u) => $u->age >= $minimum)->toSql();

self::assertStringContainsString('"age" >= ?', $sql);
self::assertSame([18], $params);
```

El tenant, los filtros y la condición de `#[SoftDelete]` forman parte del SQL, lo que hace que `toSql()` sea útil para comprobar que una consulta está limitada a su tenant. El SQL exacto que genera Eyrie puede cambiar en cualquier versión: comprueba las partes que importan en lugar de la sentencia entera. Consulta la [referencia de la API](../api/query.md#tosql).

## Contar las sentencias

Un [`QueryLogger`](../api/extension.md#querylogger) recibe cada sentencia que ha tenido éxito. Un logger que las guarda permite comprobar cuántas sentencias envía un fragmento de código, por ejemplo que un `include()` carga una relación sin una sentencia por entidad (el problema "N+1"):

```php
use Eyrie\Database;
use Eyrie\QueryLogger;

final class StatementLog implements QueryLogger
{
    /** @var list<string> */
    public array $statements = [];

    public function log(string $sql, array $params, float $milliseconds): void
    {
        $this->statements[] = $sql;
    }
}

$log = new StatementLog();
$db = new Database(\PDO::connect('sqlite::memory:'), sys_get_temp_dir().'/eyrie-tests', logger: $log);
$db->createTables([__DIR__.'/../src/Entity']);
$log->statements = [];

$orders = $db->from(Order::class)->include(fn(Order $o) => $o->customer)->toList();

self::assertCount(1, $log->statements);   // the orders and their customers, with a join
```

## Errores de traducción

Una closure que no se puede traducir lanza `Eyrie\Exception\UntranslatableExpression` cuando la consulta se ejecuta por primera vez. Para encontrarlas todas sin ejecutar cada consulta, ejecuta `bin/console eyrie:lint` (Symfony), `php artisan eyrie:warm` (Laravel) o la regla de PHPStan en la CI: consulta [Herramientas de calidad de código](code-tools.md) y [Caché y runtimes](runtimes.md#precalentar-la-caché).

[phpunit]: https://phpunit.de
