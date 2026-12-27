---
title: Errores y resolución de problemas
description: Cada excepción que lanza Eyrie, cuándo se lanza y qué hacer, y las soluciones a los problemas frecuentes.
source_blob: 6bbf9acca551
---

Eyrie falla pronto y de forma visible: una closure que no se puede traducir, un mapeo incorrecto o un mal uso lanza una excepción con un mensaje que nombra la clase, la propiedad o la línea responsable. Nada se evalúa en PHP de forma silenciosa en su lugar, y nada se carga a tus espaldas.

Esta página enumera las excepciones y después los problemas frecuentes con su causa y su solución. La [referencia de la API de las excepciones](../api/exceptions.md) da sus declaraciones.

## Capturar los errores de Eyrie

Cada excepción de Eyrie implementa la interfaz `Eyrie\Exception\EyrieException` y extiende una excepción de PHP (`\LogicException`, `\InvalidArgumentException`, `\RuntimeException` o `\PDOException`). Cada una se puede capturar por su propia clase, por la clase de PHP que extiende, o todas juntas:

```php
use Eyrie\Exception\EyrieException;
use Eyrie\Exception\StaleEntityException;

try {
    $db->update($profile);
} catch (StaleEntityException $e) {
    // one case
} catch (EyrieException $e) {
    // any other exception of Eyrie
} catch (\PDOException $e) {
    // an error of the database, such as a duplicate key
}
```

Los errores de la propia base de datos no se envuelven: son la `\PDOException` de PDO (consulta [Errores de la base de datos](#errores-de-la-base-de-datos)), y la `MongoDB\Driver\Exception\Exception` de la extensión para los [documentos](documents.md). Dos excepciones de Eyrie también extienden `\PDOException`, `LockNotAvailableException` y `TransactionCancelledException`: pon su `catch` antes del de `\PDOException`.

## Clases de excepciones

Todas las clases están en el namespace `Eyrie\Exception`.

| Excepción | Extiende | Se lanza cuando | Qué hacer |
|---|---|---|---|
| `UntranslatableExpression` | `\LogicException` | Una closure de consulta no se puede traducir a SQL, o para MongoDB: cuando la consulta se ejecuta por primera vez, con `toSql()` o `toCommand()`, o con `warm()`. El mensaje da la expresión, su archivo y su línea. | Reescribe la expresión con lo que [admite la traducción](translation.md). La [regla de PHPStan y `eyrie:lint`](code-tools.md#phpstan) la señalan antes de que se ejecute el código. |
| `MappingException` | `\LogicException` | Los atributos o los tipos de una entidad no son válidos, como una clave primaria que falta, un tipo de propiedad que no se puede almacenar, un `#[Version]` que no es un `int`, dos propiedades sobre una columna. Se lanza cuando la entidad se usa por primera vez. También se lanza cuando una columna contiene un valor que no se puede leer en su propiedad (no es JSON, un objeto de valor incompleto). | Corrige la entidad: el mensaje nombra la clase y la propiedad. Consulta [Tipos de propiedades](types.md) y [Relaciones](relations.md). |
| `StaleEntityException` | `\RuntimeException` | `update()`, `delete()`, `softDelete()`, `restore()` o `Tracker::save()` no han encontrado ninguna fila para una entidad con un `#[Version]` (modificada o eliminada desde que se cargó), o para una entidad con un `#[Tenant]` (fila de otro tenant, o inexistente). Su propiedad pública `$entity` es la entidad rechazada. | Vuelve a cargar la entidad y aplica de nuevo el cambio, o muestra el conflicto. Consulta [Detectar cambios concurrentes](writes.md#detectar-cambios-concurrentes). |
| `LockNotAvailableException` | `\PDOException` | Una consulta con `forUpdate(noWait: true)` o `forShare(noWait: true)` ha encontrado filas bloqueadas por otra transacción. | Vuelve a intentarlo más tarde, o indica al usuario que las filas se están editando. Consulta [Bloquear filas](queries.md#bloquear-filas). |
| `TransactionCancelledException` | `\PDOException` | MySQL o MariaDB han cancelado la transacción entera después de un deadlock: la lanza la sentencia que lo ha sufrido, con el SQLSTATE `40001`, y cualquier sentencia enviada después en la misma transacción. | Vuelve a ejecutar la transacción entera desde su inicio. Consulta [Deadlocks](writes.md#deadlocks-en-mysql-y-mariadb). |
| `WriteConflictException` | `\RuntimeException` | En [MongoDB](documents.md#transacciones), otra transacción cambió el mismo documento: se cancela toda la transacción. | Ejecuta de nuevo toda la transacción desde el principio, con los documentos cargados otra vez. |
| `InvalidCursorException` | `\InvalidArgumentException` | El cursor pasado a `Query::page()` está mal formado, o se construyó para una consulta con otro orden: `The cursor is invalid, or was built for another sort.` | El cursor suele venir de una URL: responde con un HTTP 400, o vuelve a empezar desde la primera página. |
| `MigrationException` | `\RuntimeException` | Una migración no se puede generar o ejecutar: una migración modificada después de ejecutarse, una migración aún no ejecutada al comparar, una sentencia fallida, una migración con solo comentarios, ninguna entidad encontrada. | Lee el mensaje: nombra la migración y la solución. Consulta [Migraciones](migrations.md). |
| `LogicException` | `\LogicException` | Un mal uso de Eyrie, que hay que corregir en el código: una consulta sin su tenant, `forUpdate()` fuera de una transacción, leer una referencia, una relación desconocida, el `include()` de una relación que no puede ser nula cuya fila pertenece a otro tenant, una consulta dentro de una closure sobre otra copia de la base de datos, `upsert()` en una entidad con `#[Version]`, una función que la base de datos no tiene. | Corrige el código: el mensaje dice lo que se espera. |
| `InvalidArgumentException` | `\InvalidArgumentException` | Un valor que Eyrie no acepta: un driver no admitido, un parámetro de SQL directo que no es un escalar, entidades de clases distintas en un mismo `upsert()`, un destino de la clase equivocada en `link()`, un nombre de procedimiento no válido, un tamaño de página inferior a 1. | Corrige el valor indicado: el mensaje lo nombra. |
| `RuntimeException` | `\RuntimeException` | Un error del entorno, como un directorio de caché en el que no se puede escribir. | Corrige el entorno, como los permisos del directorio de caché. |

## Errores de la base de datos

Eyrie no comprueba lo que comprueba la base de datos. Una restricción incumplida lanza la `\PDOException` de PDO, con el SQLSTATE en `getCode()` y el mensaje de la base de datos:

| Problema | PostgreSQL | MySQL, MariaDB | SQLite |
|---|---|---|---|
| Clave primaria o valor único duplicado | `23505` | `23000` | `23000` |
| Clave foránea que no hace referencia a ninguna fila, o fila todavía referenciada | `23503` | `23000` | `23000` |
| `null` en una columna `NOT NULL` | `23502` | `23000` | `23000` |

Estos valores SQLSTATE los define cada base de datos ([PostgreSQL][pg-errors], [MySQL][mysql-errors]). En MySQL, MariaDB y SQLite, `$e->errorInfo[1]` contiene el número de error preciso del driver.

```php
try {
    $db->insert(new User('ada@example.com'));
} catch (\PDOException $e) {
    if ('23505' === $e->getCode()) {   // PostgreSQL
        // the email is taken
    } else {
        throw $e;
    }
}
```

Para evitar el error en lugar de capturarlo, [`insertMissing()`](writes.md#insertar-o-actualizar-por-una-clave-única) deja sin cambios las filas existentes.

## Resolución de problemas

### "Typed property ... must not be accessed before initialization"

```
Error: Typed property App\Entity\Order::$user must not be accessed before initialization
```

Este `\Error` viene de PHP, no de Eyrie. La propiedad nunca ha recibido un valor. Hay tres causas frecuentes:

- **Una relación que no se ha cargado.** Eyrie nunca carga una relación por sí mismo: añádela a la consulta con `include(fn(Order $o) => $o->user)`. Consulta [Cargar relaciones](relations.md#cargar-relaciones).
- **Una clave primaria leída antes del insert.** Un id generado recibe su valor de `insert()`.
- **Una columna rellenada por la base de datos.** Una propiedad sin inicializar al insertar recibe el valor por defecto de su columna en la fila, pero sigue sin inicializar en el objeto. Dale un valor en PHP, márcala con `#[Generated]` para volver a leerla, o vuelve a cargar la entidad.

### "lambdas have the same signature on lines ..."

```
2 lambdas have the same signature on lines 42-42 of src/Repository/OrderQueries.php: put them on separate lines
```

PHP solo indica la línea de una closure, no su columna. Cuando dos consultas en una misma línea tienen closures con el mismo operador, parámetros y variables, Eyrie no puede saber cuál se ejecuta. Pon cada llamada de la consulta en su propia línea, o deja que lo haga la [regla de PHP-CS-Fixer o de Rector](code-tools.md#php-cs-fixer).

### "has a #[Tenant]: choose it with forTenant()"

```
App\Entity\Invoice has a #[Tenant]: choose it with forTenant(), or read every tenant with allTenants()
```

Una `Eyrie\Exception\LogicException`. La entidad tiene un `#[Tenant]`, y no se le ha indicado a la base de datos qué tenant leer o escribir. Usa la copia que devuelve `$db->forTenant($customer)`, o `$db->allTenants()` para la administración y los comandos. Consulta [Tenants](soft-delete-and-tenants.md#tenants).

### "forUpdate() needs a transaction"

```
forUpdate() needs a transaction: the rows would be unlocked at once
```

Una `Eyrie\Exception\LogicException`, también para `forShare()`. Un bloqueo dura hasta el final de la transacción: fuera de una, terminaría con la sentencia. Ejecuta la consulta, y las escrituras que dependen del bloqueo, dentro de [`$db->transaction()`](writes.md#transacciones).

### "This ... is a reference"

```
This App\Entity\Customer is a reference: only its primary key is known, load it to read the rest
```

Una `Eyrie\Exception\LogicException`. El objeto viene de [`$db->reference()`](writes.md#hacer-referencia-a-una-entidad-sin-cargarla), que solo conoce la clave primaria. Carga la entidad con una consulta cuando necesites sus demás propiedades.

### "has no primary key value: insert it first"

```
App\Entity\User has no primary key value: insert it first
```

Una `Eyrie\Exception\LogicException`. La entidad se ha pasado a `update()`, `delete()` o como relación antes de insertarse. Insértala antes, o en la misma llamada a `insert()` que las entidades que hacen referencia a ella.

### Una clave foránea pasó a NULL después de update()

No se lanza ningún error. La entidad se leyó con `include()` desde una base de datos con un [filtro](queries.md#filtros-para-todas-las-consultas) o un [tenant](soft-delete-and-tenants.md#tenants) que oculta la entidad relacionada, así que su propiedad es `null`. Después se actualizó una **copia**: un `clone`, o una entidad recuperada de una sesión, una caché o una cola. Eyrie solo protege la clave foránea del objeto que devolvió la consulta.

Escribe la copia con [`$db->track($copy)`](queries.md#actualizar-la-copia-de-una-entidad-con-una-relación-oculta), que solo escribe las columnas que cambiaron.

### Consultas que no coinciden con el código después de un despliegue

Después de un despliegue o de una actualización de Eyrie, las consultas fallan con una columna desconocida, o no ven un cambio de una entidad. En producción (`autoReload` a `false`, como hacen los bridges fuera del modo debug), una closure traducida se lee del directorio de caché sin comprobar su archivo fuente. Una caché que queda de la versión anterior conserva el SQL anterior.

Vacía el directorio de caché en cada despliegue y después precaliéntalo: `bin/console cache:clear` con Symfony, `php artisan optimize:clear` y después `php artisan optimize` con Laravel, o elimina el directorio pasado a `new Database()` y llama a [`$db->warm()`](runtimes.md#precalentar-la-caché).

### "Cannot write in the cache directory"

Una `Eyrie\Exception\RuntimeException`. El usuario que ejecuta PHP no puede crear archivos en el directorio de caché pasado a `new Database()`. Corrige sus permisos, o elige otro directorio.

### "eyrie.php must return the migrations"

```
No eyrie.php in /app: run the commands from the directory of this file, which ends with return new Eyrie\Schema\Migrations($database, __DIR__.'/migrations', [__DIR__.'/src']);
/app/eyrie.php must return the migrations: return new Eyrie\Schema\Migrations($database, __DIR__.'/migrations', [__DIR__.'/src']);
```

`vendor/bin/eyrie` busca un archivo `eyrie.php` en el directorio actual, que debe hacer `return` de un objeto `Migrations`. Ejecuta el comando desde la raíz del proyecto, y comprueba que el archivo termina con `return new Migrations(...)`. Consulta [Sin framework](migrations.md#sin-framework).

### "Eyrie needs the character set utf8mb4"

```
Eyrie needs the character set utf8mb4: add charset=utf8mb4 to the DSN of the connection
```

Una `Eyrie\Exception\LogicException`, en MySQL y MariaDB. Añade `charset=utf8mb4` al DSN: `mysql:host=localhost;dbname=app;charset=utf8mb4`. Las URLs de los bridges de Symfony y Laravel ya lo añaden. Consulta [MySQL y MariaDB](mysql.md).

### "The connection uses the driver ..."

Eyrie ha elegido su dialecto SQL para una base de datos, y la conexión es de otra. Dos mensajes:

```
The connection uses the driver mysql, not pgsql: the driver is only needed with a closure
```

Una `Eyrie\Exception\InvalidArgumentException` del constructor: se ha pasado un `\PDO` con un argumento `driver:` distinto de él. Elimina el argumento, ya que el driver se lee de la conexión.

```
The connection uses the driver mysql: give it to the constructor, new Database(..., driver: 'mysql'). In Symfony or Laravel, use a URL of this database, such as mariadb:// or ?serverVersion=11.8-MariaDB
```

Una `Eyrie\Exception\LogicException` en la primera sentencia: la conexión la abre una closure, y falta el argumento `driver:` (su valor por defecto es `pgsql`) o es incorrecto. Indica el driver de la conexión: `pgsql`, `mysql`, `mariadb` o `sqlite`. Para un servidor MariaDB, el driver es `mariadb`, no `mysql`.

### Deadlocks en MySQL y MariaDB

Una sentencia lanza una `Eyrie\Exception\TransactionCancelledException`, cuyo SQLSTATE es `40001`: `The database cancelled the transaction after a deadlock: run it again from its beginning`. MySQL y MariaDB han revertido la transacción entera. Captura el error fuera de `$db->transaction()` y vuelve a ejecutar la transacción entera: consulta [el ejemplo de reintento](writes.md#deadlocks-en-mysql-y-mariadb). Bloquear las filas en el mismo orden en cada transacción hace que los deadlocks sean menos frecuentes.

[pg-errors]: https://www.postgresql.org/docs/current/errcodes-appendix.html
[mysql-errors]: https://dev.mysql.com/doc/mysql-errors/8.4/en/server-error-reference.html
