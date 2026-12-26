---
title: Funciones y triggers
description: Mantén las funciones, los procedimientos y los triggers de PostgreSQL junto con el código, úsalos desde las entidades y las consultas, y ejecuta SQL directo.
source_blob: 203b966a84e4
---

Algunas reglas es mejor que las mantenga la base de datos, como un total que debe seguir siendo correcto sea quien sea quien escriba la fila. Eyrie guarda su SQL en tu proyecto, sigue sus cambios en las migraciones, y permite que las entidades y las closures las usen.

Esta página muestra el SQL de PostgreSQL. [En MySQL](mysql.md#funciones-procedimientos-y-triggers), los archivos se escriben de otra forma; SQLite no tiene código almacenado.

## Funciones y procedimientos

Escribe cada uno en un archivo `.sql` del directorio de las funciones, con `CREATE OR REPLACE`. Este directorio lo define la opción `functions`:

| Configuración | Opción | Por defecto |
|---|---|---|
| Symfony | `eyrie.functions` en `config/packages/eyrie.yaml` | `%kernel.project_dir%/database` |
| Laravel | `functions` en `config/eyrie.php` | `database_path('functions')` |
| [Sin framework](migrations.md#sin-framework) | el argumento `functions:` de `new Migrations()` | ninguno: no se sigue ninguna función |

Consulta [Configuración](configuration.md) para ver cada opción.

```sql
-- database/set_line_total.sql
CREATE OR REPLACE FUNCTION set_line_total() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    NEW.total := NEW.unit_price * NEW.quantity;
    RETURN NEW;
END $$;
```

`eyrie:migrations:generate` ejecuta estos archivos en una transacción que cancela, y pregunta a PostgreSQL qué ha cambiado: una función nueva, u otro cuerpo, va a la siguiente migración. `eyrie:schema:check` hace lo mismo en la CI. Un archivo puede usar una función de otro, sean cuales sean sus nombres. No ejecutes estos comandos en una base de datos de producción con carga: bloquean las tablas de los triggers durante un momento.

Cuando desaparece el archivo de una función, la siguiente migración propone eliminarla, como un comentario. La opción `ignored_functions` (`ignoredFunctions:` de `new Migrations()`) enumera las funciones y los triggers que hay que conservar, por nombre o patrón, como `pgcrypto_*`: nunca se propone su eliminación.

## Triggers

Un trigger se declara en su entidad, y su función se escribe en un archivo:

```php
#[Entity(table: 'order_lines')]
#[Trigger(before: ['insert', 'update'], function: 'set_line_total')]
final class OrderLine
{
    public private(set) int $id;

    #[Generated]
    public private(set) int $total;

    public function __construct(public int $unitPrice, public int $quantity)
    {
    }
}

$db->insert($line);
echo $line->total;   // computed by the trigger
```

| Opción | Significado |
|---|---|
| `before`, `after` | Las operaciones: `insert`, `update`, `delete`, `truncate` |
| `function` | La función que se ejecuta |
| `name` | El nombre del trigger, por defecto el de la función |
| `when` | Una condición SQL, como `'NEW.price <> OLD.price'` |
| `each` | `row`, por defecto, o `statement` |

Los triggers necesitan PostgreSQL 14 o posterior. Una nueva versión de una función no vuelve a calcular las filas existentes: añade un `UPDATE` a la migración cuando importe.

## Valores calculados por la base de datos

Una propiedad con `#[Generated]` nunca se escribe. Se vuelve a leer después de cada `insert()`, `update()` y `save()`, sin otra consulta.

Para un cálculo sobre la misma fila, no hace falta ningún trigger: `#[Generated('unit_price * quantity')]` crea una columna calculada por PostgreSQL. Solo se vuelve a leer el trabajo de un trigger `before`: vuelve a cargar la entidad después de un trigger `after` que la modifique.

## Funciones en las closures

Un método estático o una función con `#[SqlFunction]` representa una función de la base de datos. Su firma indica los tipos:

```php
use Eyrie\Mapping\SqlFunction;

final class Text
{
    #[SqlFunction('similarity')]
    public static function similarity(string $a, string $b): float
    {
        throw new \LogicException('Only available in a query');
    }

    #[SqlFunction(expression: '{0} ILIKE {1}')]
    public static function like(string $text, string $pattern): bool
    {
        throw new \LogicException('Only available in a query');
    }
}

$db->from(Product::class)->where(fn(Product $p) => Text::similarity($p->name, $search) > 0.4);
```

Una consulta nunca llama al cuerpo PHP (salvo en [SQLite](sqlite.md#lo-que-difiere-de-postgresql), que lo ejecuta): puede lanzar una excepción, o hacer el mismo cálculo, para las closures que también usas sobre entidades cargadas.

El atributo recibe o bien `name`, la función de la base de datos llamada con los argumentos en orden, o bien `expression`, cualquier SQL con `{0}`, `{1}`... para los argumentos por posición, lo que cubre los operadores. Indicar ambos, o ninguno, lanza una `Eyrie\Exception\InvalidArgumentException` cuando se lee el atributo.

## Procedimientos

`call()` ejecuta un procedimiento y devuelve sus parámetros `OUT` e `INOUT` por nombre:

```php
$result = $db->call('close_month', 2026, 3);          // CALL close_month(?, ?)
$result = $db->call('close_month', year: 2026, month: 3);
```

- Los argumentos son los parámetros `IN` e `INOUT`, por posición o por nombre. Se envían como parámetros, convertidos como en las consultas (fechas, enums, objetos de valor).
- El resultado es un array de los parámetros `OUT` e `INOUT`, por nombre, tal como los devuelve la base de datos. Un procedimiento sin tales parámetros devuelve `[]`.
- El nombre, posiblemente con su esquema (`accounting.close_month`), no puede ser un parámetro: se comprueba, y un nombre que no es un identificador válido lanza una `Eyrie\Exception\InvalidArgumentException`.
- En SQLite, que no tiene código almacenado, `call()` lanza una `Eyrie\Exception\LogicException`.
- En MySQL y MariaDB, un argumento `IN` o `INOUT` que falta, o un argumento que el procedimiento no tiene, lanza una `Eyrie\Exception\InvalidArgumentException`.
- Un error lanzado por el procedimiento lanza la `\PDOException` de PDO.

Consulta [`call()`](../api/database.md#call) en la referencia de la API.

## Funciones que devuelven filas

Una función que devuelve las filas de una tabla (`RETURNS SETOF customers`) se consulta como la tabla:

```php
$db->from(Customer::class, function: 'inactive_customers', arguments: [$since])
    ->where(fn(Customer $c) => $c->phone !== null)
    ->toList();                                       // FROM inactive_customers(?) t0
```

Los argumentos se envían como parámetros. La función debe devolver las columnas de la tabla de la entidad. Solo PostgreSQL tiene este tipo de funciones: en MySQL, MariaDB y SQLite, `from()` con un `function` lanza una `Eyrie\Exception\LogicException`.

## SQL directo

Para una sentencia que una consulta no puede expresar, tres métodos ejecutan SQL tal como está escrito:

```php
use Eyrie\Database;

$rows = $db->fetchAll('SELECT id, email FROM users WHERE age >= ?', [18]);
// [[1, 'ada@example.com'], [2, 'alan@example.com']]

foreach ($db->iterate('SELECT id, email FROM users WHERE status = ?', [UserStatus::Active->value]) as [$id, $email]) {
    // one row at a time
}

$count = $db->execute('UPDATE users SET status = ? WHERE id = ?', ['disabled', 7]);
```

| Método | Devuelve |
|---|---|
| [`fetchAll($sql, $params)`](../api/database.md#fetchall) | todas las filas, como una lista de listas: los valores de cada fila en el orden del `SELECT`, tal como los devuelve PDO (sin entidades, sin conversión de los resultados) |
| [`iterate($sql, $params)`](../api/database.md#iterate) | un `Generator` de las mismas filas, de una en una |
| [`execute($sql, $params)`](../api/database.md#execute) | el número de filas afectadas, para una sentencia que no devuelve ninguna |

- Cada parámetro se escribe `?` en el SQL y se indica en la lista `$params`, en el mismo orden. PDO vincula los valores, que nunca se concatenan en el SQL.
- Un parámetro es un `int`, un `float`, un `bool`, un `string`, `null`, o un objeto convertido como en las consultas: una fecha se escribe en el formato que almacena Eyrie (con su zona horaria en PostgreSQL, en UTC en MySQL, MariaDB y SQLite), un enum da su valor, un objeto de valor su valor almacenado, y un objeto con `__toString()` su texto. Para una columna de tipo `DATE`, indica `$date->format('Y-m-d')`. Un array lanza una `Eyrie\Exception\InvalidArgumentException` (`A value of type array cannot be sent to the database`): indica sus valores uno a uno, o codifícalo con `json_encode()`.
- `iterate()` no copia las filas en un array PHP, pero PostgreSQL envía el resultado entero a PDO antes de la primera fila, y MySQL también. Para un resultado grande, un [`foreach` sobre una consulta](queries.md#leer-muchas-filas) lo lee por lotes en su lugar.
- MySQL y MariaDB cuentan las filas cuyos valores han cambiado, no las filas encontradas, salvo que la conexión se haya abierto con `\Pdo\Mysql::ATTR_FOUND_ROWS`, como hacen los bridges de Symfony y Laravel (consulta [MySQL](mysql.md)).
- Para obtener entidades, usa [`fromSql()`](queries.md#entidades-a-partir-de-sql-en-bruto): el tenant, el borrado lógico y los filtros se aplican a sus filas.
- Eyrie no cambia el SQL de estos métodos: los [filtros](queries.md#filtros-para-todas-las-consultas), los [tenants y el borrado lógico](soft-delete-and-tenants.md) **no** se aplican. Añade sus condiciones tú mismo.
- Las sentencias se pasan al [logger de consultas](#registrar-las-sentencias) y se ejecutan en la transacción actual: envuelve varias en [`$db->transaction()`](writes.md#transacciones) para que sean atómicas.
- Una sentencia rechazada por la base de datos lanza la `\PDOException` de PDO.

Para cualquier otra cosa, `$db->pdo` es la propia conexión PDO, abierta en el primer uso cuando a la base de datos se le pasó una closure. Prefiere los métodos anteriores, que pasan por el logger, la reconexión de los workers y la detección de deadlocks; y nunca inicies una transacción sobre ella, usa `$db->transaction()`.

## Registrar las sentencias

Cada sentencia que ejecuta Eyrie, de las consultas, las escrituras y el SQL directo, se pasa a un logger después de tener éxito. Un logger implementa [`Eyrie\QueryLogger`](../api/extension.md#querylogger) y se pasa al constructor:

```php
use Eyrie\Database;
use Eyrie\QueryLogger;

final class EchoLogger implements QueryLogger
{
    public function log(string $sql, array $params, float $milliseconds): void
    {
        printf("%.1f ms  %s\n", $milliseconds, $sql);
    }
}

$db = new Database($pdo, __DIR__.'/var/eyrie', logger: new EchoLogger());
```

`$sql` es la sentencia tal como se envía a la base de datos, `$params` los valores de sus parámetros después de la conversión, y `$milliseconds` su duración. Una sentencia que falla no se registra: lanza una excepción en su lugar.

En Symfony, el bundle pasa su propio logger en modo debug, que alimenta el [profiler](symfony.md#profiler). En producción no pasa ninguno.

Como ejemplo, un adaptador a un logger PSR-3, que necesita el paquete `psr/log` (no es una dependencia de Eyrie):

```php
use Eyrie\QueryLogger;
use Psr\Log\LoggerInterface;

final class PsrQueryLogger implements QueryLogger
{
    public function __construct(private LoggerInterface $logger)
    {
    }

    public function log(string $sql, array $params, float $milliseconds): void
    {
        $this->logger->debug($sql, ['params' => $params, 'ms' => $milliseconds]);
    }
}
```

## Cuándo usar un trigger

Un trigger ralentiza cada escritura de su tabla, y las pruebas PHP no ven su lógica. Resérvalo para la integridad de los datos, y deja las reglas de la aplicación en PHP.
