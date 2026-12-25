---
title: Cómo funciona Eyrie
description: Cómo traduce Eyrie las closures, las almacena en caché, ejecuta las consultas, escribe las entidades, carga las relaciones y gestiona la conexión.
source_blob: bed2fe853a2f
---

Esta página explica en un solo lugar las ideas en las que se basa Eyrie. Las demás guías se apoyan en ellas: léela una vez y vuelve cuando un comportamiento te sorprenda.

## Las closures se traducen, nunca se ejecutan

Una consulta se construye con closures, como `fn(User $u) => $u->age >= $min`. Eyrie nunca las llama. Lee el archivo fuente de cada closure, analiza su código y traduce la expresión a SQL:

```php
use App\Entity\User;
use App\Entity\UserStatus;
use Eyrie\Database;

/** @var Database $db */
$min = 18;

$adults = $db->from(User::class)
    ->where(fn(User $u) => $u->age >= $min)
    ->toList();
// SELECT t0."id", ... FROM "users" t0 WHERE (t0."age" >= ?)   parameters: [18]
```

La entidad `User` y el enum `UserStatus` se definen en [Primeros pasos](../getting-started.md#mapear-una-entidad).

- Las partes de la expresión que leen la entidad (`$u->age`) se convierten en SQL.
- Las partes que no la leen (`$min`, `$this->limit`, `new \DateTimeImmutable('-30 days')`, una constante) se calculan en PHP cuando se ejecuta la consulta y se envían como parámetros. Un valor nunca se escribe en el SQL, así que el SQL traducido no cambia de una llamada a otra.
- Una expresión que no tiene equivalente en SQL, como una llamada a un método de la entidad, lanza una `Eyrie\Exception\UntranslatableExpression`, con la expresión, su archivo y su línea. Nada se evalúa en memoria en su lugar: una consulta o se ejecuta en la base de datos, o falla.

Las [Reglas de traducción](translation.md) enumeran los operadores y las funciones que puede usar una closure.

### Cuándo ocurre la traducción

Construir una consulta (`where()`, `orderBy()`, `select()`...) solo guarda las closures. Se traducen:

- cuando la consulta se ejecuta por primera vez, o cuando se llama a `toSql()` sobre ella;
- por adelantado, con `Database::warm()`, que el bundle de Symfony ejecuta en `cache:warmup` y el service provider de Laravel en `php artisan optimize` (consulta [Caché y runtimes](runtimes.md#precalentar-la-caché));
- sin ejecutar la aplicación, con la [regla de PHPStan](code-tools.md#phpstan) y con el comando `eyrie:lint` del bundle de Symfony.

Ejecuta una de las dos últimas en la CI: así una closure que no se puede traducir se detecta antes de producción.

## La caché

Traducir una closure implica analizar su archivo fuente: unos milisegundos. Eyrie lo hace una vez por closure y después guarda el resultado:

- en memoria, durante la vida del proceso (el modo worker lo reutiliza en cada petición);
- como un archivo PHP por closure en el directorio de caché pasado a `Database`, leído a través de opcache por cada proceso php-fpm.

Una closure se identifica por su lugar en el código fuente: su archivo y sus líneas. PHP solo proporciona la línea de una closure, así que dos consultas en la misma línea no siempre se pueden distinguir. Ponlas en líneas separadas, o deja que [PHP-CS-Fixer o Rector](code-tools.md) lo hagan ([límites](translation.md#errores)).

Con `autoReload: true` (el valor por defecto), Eyrie comprueba la fecha de modificación del archivo fuente y vuelve a traducir una closure cuando su archivo ha cambiado. En producción, pon `autoReload: false`, vacía el directorio de caché en cada despliegue y después precaliéntalo. La guía [Caché y runtimes](runtimes.md) da los detalles para cada runtime.

## Las consultas solo se ejecutan con un método terminal

Cada operador devuelve una nueva `Query` y deja la original sin cambios: una consulta se puede guardar, pasar de un lado a otro y extender sin efectos secundarios.

```php
$active = $db->from(User::class)->where(fn(User $u) => $u->status === UserStatus::Active);
$adults = $active->where(fn(User $u) => $u->age >= 18);   // $active is unchanged
```

No se envía nada a la base de datos hasta que se llama a un método terminal:

| Método terminal | Ejecuta |
|---|---|
| `toList()`, `first()` | un `SELECT` de las filas, o de la primera (`null` cuando no hay ninguna) |
| `foreach ($query as $row)` | un `SELECT` leído por lotes de 1000 filas |
| `count()`, `any()` | un `SELECT COUNT(*)`, o un `SELECT EXISTS (...)` |
| `sum()`, `average()`, `min()`, `max()` | un agregado |
| `page()` | una página de filas, con los cursores de las páginas siguiente y anterior |
| `delete()`, `update()`, `softDelete()` | un único `DELETE` o `UPDATE` sobre el conjunto, sin cargar las filas |
| `groupBy(...)->toList()`, `->first()`, `->count()` | una consulta `GROUP BY` |

`toSql()` traduce la consulta y devuelve su SQL y sus parámetros, sin ejecutarla. Cada método terminal vuelve a ejecutar la consulta: los resultados no se almacenan en caché. La [referencia de la API](../api/query.md) describe cada método.

## Las escrituras son explícitas

Eyrie no tiene unit of work: cargar una entidad no la sigue, y no hay `flush()`. Cada método de escritura ejecuta sus sentencias cuando se le llama, y solo para las entidades que recibe:

```php
$user->nickname = 'ada';
$db->update($user);            // UPDATE "users" SET ... WHERE "id" = ?
```

- `insert()`, `update()`, `delete()`, `softDelete()` y `restore()` reciben una o varias entidades. Con varias, sus sentencias se ejecutan en una sola transacción: se escriben todas las entidades, o ninguna. `upsert()` siempre se ejecuta en una transacción.
- `transaction()` agrupa tus propias llamadas: se confirma cuando la closure termina y se revierte cuando lanza una excepción. En MySQL y MariaDB, un deadlock lanza una `Eyrie\Exception\TransactionCancelledException`: vuelve a ejecutar la closure entera.
- El seguimiento de cambios es opcional: `$db->track($user)` toma una instantánea, y `save()` sobre el `Tracker` devuelto escribe solo las columnas cambiadas desde entonces, en una sola transacción.

La guía [Escribir datos](writes.md) cubre todas las escrituras.

## Las relaciones se cargan de forma explícita

Eyrie nunca carga una relación por sí mismo: no hay lazy loading, así que no se ejecuta ninguna consulta oculta por entidad (el problema "N+1"). Una consulta carga las relaciones nombradas por `include()`:

```php
// Order has a many-to-one relation $user, mapped as in the Relations guide
$orders = $db->from(Order::class)->include(fn(Order $o) => $o->user)->toList();
```

Una relación que no se ha cargado queda sin inicializar, y leerla lanza un `Error` de PHP ("must not be accessed before initialization"). La solución es añadir la relación a `include()`. Consulta [Cargar relaciones](relations.md#cargar-relaciones).

## Copias de la base de datos

Algunos métodos de `Database` devuelven una copia y dejan el original sin cambios:

- `filtered(...$filters)` añade las condiciones de objetos `Eyrie\Filter` a cada consulta de la copia ([Filtros para todas las consultas](queries.md#filtros-para-todas-las-consultas));
- `forTenant($tenant)` lee y escribe solo las filas de un tenant, y `allTenants()` las filas de todos los tenants ([Soft delete y tenants](soft-delete-and-tenants.md)).

Una copia comparte la conexión, la caché y el estado de la transacción con el original: una escritura a través de la copia, dentro de `$db->transaction()`, forma parte de esa transacción.

## La conexión

`Database` recibe o bien un objeto `\PDO`, o bien una closure que devuelve uno:

- Un objeto `\PDO` se usa tal cual y nunca se reemplaza.
- Una closure la llama la primera sentencia, así que crear el objeto `Database` no necesita la base de datos. En un worker de larga duración, Eyrie comprueba la conexión antes de una sentencia que sigue a un segundo de inactividad o a un error, y vuelve a llamar a la closure cuando se ha perdido la conexión. Una sentencia nunca se ejecuta dos veces, y una transacción nunca continúa en otra conexión: la sentencia que ha perdido su conexión lanza su `\PDOException`.

Con una closure, indica el argumento `driver` cuando la base de datos no es PostgreSQL, ya que la conexión todavía no está abierta para saberlo. Los errores de la base de datos se lanzan como `\PDOException`; los errores de Eyrie implementan `Eyrie\Exception\EyrieException` ([Errores y resolución de problemas](errors.md)).
