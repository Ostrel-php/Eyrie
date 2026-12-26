---
title: Escribir datos
description: Inserta, actualiza y elimina entidades, modifica muchas filas a la vez, haz un seguimiento de los cambios y usa transacciones.
source_blob: 702457837f68
---

Eyrie escribe solo lo que le pides, cuando se lo pides: no hay ninguna unit of work que haga el flush de todas las entidades cargadas. Cada método de esta página envía sus sentencias en el momento, y termina cuando la base de datos ha respondido.

Los ejemplos usan las entidades `User`, `Order` y `Tag` de [Mapear relaciones](relations.md#mapear-relaciones), y `$db` es un `Eyrie\Database` ([Primeros pasos](../getting-started.md#crear-el-objeto-de-base-de-datos)). `Country`, `Product`, `Stock` y `Profile` se definen más abajo. Las demás entidades, como `Customer`, `OrderLine` o `Invoice`, son entidades corrientes mapeadas de la misma forma: solo se muestra lo que importa en esta página.

## Insertar, actualizar y eliminar entidades

```php
use Eyrie\Database;
use Eyrie\Mapping\Entity;

$country = new Country('FR', 'France');
$db->insert($country);       // INSERT ... RETURNING "id"
echo $country->id;           // assigned by the database

$user->email = 'ada@example.com';
$db->update($user);          // UPDATE "users" SET ... WHERE "id" = ?

$db->delete($user);          // DELETE FROM "users" WHERE "id" = ?
```

`insert()`, `update()` y `delete()` reciben una o varias entidades.

- Solo se escriben las propiedades inicializadas. Una propiedad sin inicializar conserva su valor por defecto de la base de datos al insertar, y no se modifica al actualizar.
- Una relación many-to-one se escribe como su clave foránea, a partir de la clave primaria de la entidad relacionada. Esa entidad debe insertarse antes, o en la misma llamada.
- Las colecciones no se escriben: inserta o actualiza cada entidad de una colección por separado.
- El orden de los argumentos no importa: `$db->insert($line, $order, $customer)` inserta el cliente, el pedido y después la línea, y `delete()` hace lo contrario. Una entidad que no se pasa nunca se escribe, aunque otra haga referencia a ella: `$db->insert($order, ...$order->lines)`.
- Las entidades de una clase se insertan con una sola sentencia: `$db->insert(...$countries)` inserta 1000 entidades en unos milisegundos.
- `update()` escribe todas las columnas inicializadas, hayan cambiado o no. Para escribir solo las columnas que han cambiado, consulta [Seguimiento de cambios](#seguimiento-de-cambios).
- Una relación que `include()` leyó como `null` porque un filtro o el tenant oculta su entidad conserva su clave foránea. No es así para un `clone`, ni para una entidad recuperada de una sesión o una caché: `update()` borra la clave foránea, salvo que la copia tenga un [seguimiento](queries.md#actualizar-la-copia-de-una-entidad-con-una-relación-oculta).

Un id generado por la base de datos se puede declarar sin argumento en el constructor, con la visibilidad asimétrica de PHP 8.4: se puede leer desde cualquier lugar, y solo Eyrie lo asigna.

```php
#[Entity(table: 'countries')]
final class Country
{
    public private(set) int $id;

    public function __construct(public string $code, public string $name)
    {
    }
}
```

### Todo o nada

Cuando una llamada recibe varias entidades, sus sentencias se ejecutan en una sola transacción: o se escriben todas las entidades, o ninguna. Esto se aplica a `insert()`, `update()`, `delete()`, `softDelete()`, `restore()` y `Tracker::save()`. Dentro de una [transacción](#transacciones) tuya, la llamada usa un savepoint, para que un fallo solo revierta las sentencias de esta llamada.

Una llamada con una sola entidad ejecuta su sentencia sin transacción: una sentencia ya es atómica.

Después de un fallo, Eyrie restaura las propiedades que las escrituras revertidas habían cambiado, como una versión o una fecha de eliminación: las entidades pueden volver a escribirse. Una entidad insertada antes del fallo conserva la clave primaria que le dio la base de datos, aunque la base de datos la haya revertido: vuelve a crear las entidades, o cárgalas de nuevo, antes de volver a insertarlas.

Varias llamadas no se agrupan: si falla una segunda llamada, la primera sigue escrita. Para agrupar llamadas distintas, ejecútalas en [`$db->transaction()`](#transacciones).

### Una fila que ya no existe

`update()` y `delete()` encuentran la fila por su clave primaria. Cuando ninguna fila tiene esta clave, porque otra petición la ha eliminado, no se escribe nada y no se lanza ningún error.

Dos casos lanzan en su lugar una `Eyrie\Exception\StaleEntityException`:

- la entidad tiene un [`#[Version]`](#detectar-cambios-concurrentes): es la forma de detectar el cambio;
- la entidad tiene un [`#[Tenant]`](soft-delete-and-tenants.md#tenants), a la base de datos se le ha indicado un tenant con `forTenant()`, y la fila no existe o pertenece a otro tenant.

### Errores de la base de datos

La base de datos comprueba sus propias restricciones. Un valor duplicado de una clave primaria o de un índice único, una clave foránea que no hace referencia a ninguna fila (o una fila que todavía está referenciada, al eliminar), o un `null` en una columna `NOT NULL` lanza la `\PDOException` de PDO, con el SQLSTATE de la base de datos en `getCode()` (como `23505` para una clave duplicada en PostgreSQL, `23000` en MySQL y MariaDB). Consulta [Errores y resolución de problemas](errors.md).

## Insertar o actualizar por una clave única

`upsert()` inserta las entidades cuya clave no está en la tabla, y actualiza las filas que la tienen, con una sola sentencia:

```php
use Eyrie\Mapping\Entity;
use Eyrie\Mapping\Unique;

#[Entity(table: 'products')]
#[Unique('sku')]
final class Product
{
    public private(set) int $id;

    public function __construct(public string $sku, public string $name, public int $price)
    {
    }
}

#[Entity(table: 'stocks')]
#[Unique('product', 'warehouse')]
final class Stock
{
    public private(set) int $id;

    public function __construct(public Product $product, public string $warehouse, public int $quantity)
    {
    }
}

$db->upsert(fn(Product $p) => $p->sku, ...$products);
// INSERT INTO "products" (...) VALUES (...), (...) ON CONFLICT ("sku") DO UPDATE SET "name" = EXCLUDED."name", ...

$db->upsert(fn(Stock $s) => [$s->product, $s->warehouse], ...$stocks);   // a key of several properties
```

`insertMissing()` recibe los mismos argumentos, y deja sin cambios las filas que existen.

- La clave es la clave primaria, o un `#[Unique]` de la entidad: la base de datos encuentra la fila por su índice único. Un `#[Unique(where: ...)]` parcial funciona en PostgreSQL y SQLite. Otra clave lanza una `Eyrie\Exception\LogicException`.
- Se actualiza cada columna que `insert()` escribiría, salvo la clave y la clave primaria. Después de la llamada, cada entidad tiene la clave primaria y los valores calculados de su fila, tanto si se insertó como si se actualizó.
- Con un [`#[SoftDelete]`](soft-delete-and-tenants.md#soft-delete), `upsert()` restaura la fila borrada que tiene la clave: una importación recupera lo que un usuario había borrado.
- Una propiedad sin inicializar conserva el valor de la fila existente. Su columna debe tener un valor por defecto o aceptar `null`: la base de datos comprueba la fila que insertaría, incluso cuando actualiza otra.
- Las entidades de una llamada se escriben en una sola transacción, aunque solo haya una: todas o ninguna. Una llamada sin entidades no hace nada.

Algunas llamadas se rechazan antes de enviar nada a la base de datos:

| Llamada | Excepción |
|---|---|
| Entidades de clases distintas: una llamada recibe una sola clase | `Eyrie\Exception\InvalidArgumentException` |
| Dos entidades con la misma clave en una llamada | `Eyrie\Exception\InvalidArgumentException` |
| Una entidad con un `#[Version]`: la versión de la fila existente no se puede comprobar. Usa `insert()` y `update()` | `Eyrie\Exception\LogicException` |
| Con `insertMissing()`, una entidad con un `#[SoftDelete]`, salvo que el `#[Unique]` excluya las filas borradas: una fila borrada tendría la clave, y ninguna consulta la devolvería | `Eyrie\Exception\LogicException` |
| Con un `#[Unique]` que excluye las filas borradas, una entidad cuya fecha de borrado está definida: cada llamada la insertaría de nuevo | `Eyrie\Exception\LogicException` |
| Una entidad con un [`#[Tenant]`](soft-delete-and-tenants.md#tenants) cuya clave no contiene la propiedad del tenant | `Eyrie\Exception\LogicException` |
| En MySQL y MariaDB, una entidad con otra clave única, o una que indica su clave primaria (ver abajo) | `Eyrie\Exception\LogicException` |

MySQL y MariaDB actualizan la fila que tiene el mismo valor para cualquier clave única de la tabla, no solo la indicada: por eso `upsert()` rechaza ahí una entidad que tiene otra clave única. MySQL no devuelve ninguna clave: una segunda consulta las lee.

## Soft delete de entidades

Una entidad con una propiedad `#[SoftDelete]` se puede marcar como eliminada, y ocultar a las consultas, en lugar de eliminarse:

```php
$db->softDelete($invoice);   // UPDATE "invoices" SET "deleted_at" = ? WHERE "id" = ?
$db->restore($invoice);      // UPDATE "invoices" SET "deleted_at" = NULL WHERE "id" = ?
```

Ambos reciben una o varias entidades, y lanzan una `Eyrie\Exception\LogicException` para una entidad sin `#[SoftDelete]`. `delete()` sigue eliminando la fila. El mapeo, las consultas y el `softDelete()` sobre el conjunto se describen en [Soft delete](soft-delete-and-tenants.md#soft-delete).

## Hacer referencia a una entidad sin cargarla

`reference()` da una entidad de la que solo se conoce la clave primaria, para escribir una relación o eliminar una fila:

```php
$customer = $db->reference(Customer::class, 5);   // no query
$db->insert(new Order($customer, amount: 120));
$db->delete($db->reference(Order::class, 42));

$line = $db->reference(OrderLine::class, ['order' => 42, 'product' => 7]);   // a composite key, by property
```

- Leer otra propiedad distinta de la clave primaria lanza una `Eyrie\Exception\LogicException`: `This Customer is a reference: only its primary key is known, load it to read the rest`. Nada se carga a tus espaldas.
- Una clave compuesta se indica como un array, por propiedad. Un solo valor para una clave compuesta, o un valor que falta, lanza una `Eyrie\Exception\InvalidArgumentException`.
- `reference()` no comprueba una clave que no existe: la clave foránea de la base de datos la rechaza cuando se escribe la relación (una `\PDOException`).

## Enlazar entidades

Las filas de la tabla de enlace de una relación many-to-many se añaden con `link()` y se eliminan con `unlink()`:

```php
$db->link($user, fn(User $u) => $u->tags, $math, $compiler);   // INSERT INTO "user_tags" ...
$db->unlink($user, fn(User $u) => $u->tags, $math);            // DELETE FROM "user_tags" ...
```

Ambos devuelven el número de filas añadidas o eliminadas. Un enlace que ya existe se conserva, siempre que la tabla tenga una clave primaria o una restricción única sobre sus dos columnas. La propiedad `$user->tags` no se modifica, y las propias entidades enlazadas ni se insertan ni se eliminan.

- Una closure que no nombra una propiedad many-to-many de la entidad lanza una `Eyrie\Exception\LogicException`.
- Un destino que no es de la clase de la relación lanza una `Eyrie\Exception\InvalidArgumentException`.
- Con [`forTenant()`](soft-delete-and-tenants.md#tenants), una entidad o un destino de otro tenant lanza una `Eyrie\Exception\LogicException`.

## Modificar muchas filas a la vez

`delete()` y `update()` sobre una consulta modifican todas las filas que coinciden con una sola sentencia, sin cargar las entidades:

```php
$deleted = $db->from(Order::class)->where(fn(Order $o) => $o->amount < 50)->delete();

$updated = $db->from(User::class)
    ->where(fn(User $u) => $u->status === UserStatus::Active)
    ->update(fn(User $u) => ['age' => $u->age + 1, 'status' => UserStatus::Pending]);
```

- Ambos devuelven el número de filas.
- Las claves del array devuelto por la closure de `update()` son nombres de propiedades, no nombres de columnas: `'createdAt'`, no `'created_at'`.
- Los nuevos valores solo se pueden calcular a partir de las columnas de la propia entidad.
- El filtro puede navegar relaciones, y usar `orderBy()`, `take()` y `skip()`: las filas se seleccionan entonces por clave primaria en una subconsulta.
- Las filas que una consulta no devuelve tampoco se modifican: filas ocultas por un `#[SoftDelete]` (usa `withDeleted()` para incluirlas), filas de otro tenant, y filas excluidas por un [filtro](queries.md#filtros-para-todas-las-consultas). Consulta [Soft delete](soft-delete-and-tenants.md#soft-delete).
- En una entidad con un `#[Version]`, `update()` incrementa la versión de cada fila, sin comprobarla.
- Las entidades cargadas no se modifican: vuelve a cargarlas para ver los nuevos valores.

## Seguimiento de cambios

`track()` toma una instantánea de las entidades indicadas. `save()` escribe después solo las columnas que han cambiado:

```php
$changes = $db->track($user);
$user->nickname = 'ada';
$changes->save();            // UPDATE "users" SET "nickname" = ? WHERE "id" = ?
```

- `save()` ejecuta un `UPDATE` por cada entidad que ha cambiado, todos en una sola transacción: se escriben todos los cambios, o ninguno. Devuelve el número de entidades actualizadas. Una entidad sin cambios no envía nada.
- Después de `save()`, las instantáneas contienen los valores escritos: un segundo `save()` sin nuevos cambios no escribe nada.
- `save()` lanza una `Eyrie\Exception\StaleEntityException` cuando una entidad con un `#[Version]` ha sido modificada o eliminada desde que se cargó, y una `\PDOException` cuando la base de datos rechaza un valor.
- Solo se comparan las entidades pasadas a `track()`. Para añadir entidades más tarde, como una insertada después de crear el tracker, llama a `track()` sobre el propio tracker:

```php
$changes = $db->track($order);
$line = new OrderLine($order, $product, quantity: 2);
$db->insert($line);
$changes->track($line);

$line->quantity = 3;
$order->status = OrderStatus::Paid;
$changes->save();            // 2: two UPDATE statements, in one transaction
```

El tracker olvida una entidad que ya no se usa en ningún otro sitio, así que nada se acumula en modo worker.

## Detectar cambios concurrentes

Dos peticiones pueden cargar la misma entidad y después modificarla: la segunda escritura borraría la primera. Una propiedad `int` con `#[Version]` lo impide:

```php
use Eyrie\Mapping\Entity;
use Eyrie\Mapping\Version;

#[Entity(table: 'profiles')]
final class Profile
{
    public private(set) int $id;

    #[Version]
    public private(set) int $version;

    // ...
}

$db->update($profile);   // UPDATE "profiles" SET ..., "version" = 4 WHERE "id" = ? AND "version" = 3
```

- La propiedad debe ser un `int` que no acepte `null`. Otro tipo lanza una `Eyrie\Exception\MappingException` cuando la entidad se usa por primera vez.
- `insert()` asigna `1` a una versión sin inicializar.
- Cada `update()`, `softDelete()`, `restore()` y `save()` incrementa la versión.
- Cuando la fila ha sido modificada o eliminada desde que se cargó la entidad, `update()`, `delete()`, `softDelete()`, `restore()` y `save()` lanzan una `Eyrie\Exception\StaleEntityException`. Su propiedad pública `$entity` es la entidad rechazada: vuelve a cargarla y aplica de nuevo el cambio, o muestra el conflicto al usuario.

```php
use Eyrie\Exception\StaleEntityException;

try {
    $db->update($profile);
} catch (StaleEntityException $e) {
    $fresh = $db->from(Profile::class)->where(fn(Profile $p) => $p->id === $e->entity->id)->first();
    // null when the row was deleted; otherwise, apply the change to $fresh and update it
}
```

Un `update()` sobre una consulta también incrementa la versión, sin comprobarla. Después de revertir una transacción, vuelve a cargar sus entidades: su versión ya no coincide con la base de datos.

## Transacciones

`transaction()` ejecuta una closure en una transacción. La closure recibe la base de datos, y su valor de retorno lo devuelve `transaction()`:

```php
use Eyrie\Database;

$order = $db->transaction(function (Database $db) use ($user): Order {
    $order = new Order($user, 120, new \DateTimeImmutable());
    $db->insert($order);
    $db->from(User::class)->where(fn(User $u) => $u->id === $user->id)->update(fn(User $u) => ['status' => UserStatus::Active]);

    return $order;
});
```

- La transacción se confirma cuando la closure termina, y se revierte cuando lanza una excepción. La excepción la vuelve a lanzar entonces `transaction()`.
- Una transacción dentro de otra usa un savepoint: cuando la closure interna lanza una excepción, solo se revierten sus propios cambios, y la transacción externa puede continuar si se captura la excepción.
- Usa `$db->transaction()` en lugar de `$db->pdo->beginTransaction()`: Eyrie no tiene en cuenta una transacción iniciada sobre PDO: no detectaría un deadlock en MySQL y MariaDB (ver abajo), y después de una conexión perdida podría abrir una nueva en mitad de tu transacción, cuyas primeras sentencias habría revertido el servidor.
- El SQL directo de `execute()` y `fetchAll()` se ejecuta en la misma transacción.

### Deadlocks en MySQL y MariaDB

Cuando dos transacciones se esperan mutuamente, la base de datos cancela una de ellas. MySQL y MariaDB revierten entonces la transacción entera, no solo la sentencia que ha fallado: lo que se ejecutó antes se pierde, y no se puede volver a un savepoint.

La sentencia que ha fallado lanza una `Eyrie\Exception\TransactionCancelledException` (`The database cancelled the transaction after a deadlock: run it again from its beginning`). Extiende `\PDOException`, con el SQLSTATE `40001` de la base de datos. Si tu código la captura dentro de la transacción y continúa, la siguiente sentencia, o el commit, la vuelve a lanzar en lugar de escribir el resto sin el principio. Vuelve a ejecutar la transacción entera:

```php
use Eyrie\Database;
use Eyrie\Exception\TransactionCancelledException;

function transfer(Database $db, int $from, int $to, int $amount): void
{
    for ($attempt = 1; ; ++$attempt) {
        try {
            $db->transaction(function (Database $db) use ($from, $to, $amount): void {
                $db->execute('UPDATE accounts SET balance = balance - ? WHERE id = ?', [$amount, $from]);
                $db->execute('UPDATE accounts SET balance = balance + ? WHERE id = ?', [$amount, $to]);
            });

            return;
        } catch (TransactionCancelledException $e) {
            if (3 === $attempt) {
                throw $e;
            }
        }
    }
}
```

Reintenta solo el código cuyos efectos están todos en la base de datos: un correo enviado desde dentro de la closure se volvería a enviar.
