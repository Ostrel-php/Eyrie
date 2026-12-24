---
title: Escribir datos
description: Inserta, actualiza y elimina entidades, modifica muchas filas a la vez, haz un seguimiento de los cambios y usa transacciones.
source_blob: 05f675740eff
---

Eyrie escribe solo lo que le pides, cuando se lo pides: no hay ninguna unit of work que haga el flush de todas las entidades cargadas.

## Insertar, actualizar y eliminar entidades

```php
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

## Insertar o actualizar por una clave única

`upsert()` inserta las entidades cuya clave no está en la tabla, y actualiza las filas que la tienen, con una sola sentencia:

```php
$db->upsert(fn(Product $p) => $p->sku, ...$products);
// INSERT INTO "products" (...) VALUES (...), (...) ON CONFLICT ("sku") DO UPDATE SET "name" = EXCLUDED."name", ...

$db->upsert(fn(Price $p) => [$p->product, $p->currency], ...$prices);   // a key of several properties
```

`insertMissing()` recibe los mismos argumentos, y deja sin cambios las filas que existen.

- La clave es la clave primaria, o un `#[Unique]` de la entidad: la base de datos encuentra la fila por su índice único. Un `#[Unique(where: ...)]` parcial funciona en PostgreSQL y SQLite.
- Se actualiza cada columna que `insert()` escribiría, salvo la clave y la clave primaria. Después de la llamada, cada entidad tiene la clave primaria y los valores calculados de su fila, tanto si se insertó como si se actualizó.
- Una propiedad sin inicializar conserva el valor de la fila existente. Su columna debe tener un valor por defecto o aceptar `null`: la base de datos comprueba la fila que insertaría, incluso cuando actualiza otra.
- Dos entidades con la misma clave en una llamada lanzan una excepción, antes de enviar nada.
- Una entidad con un `#[Version]` lanza una excepción: no se puede comprobar la versión de la fila existente. Usa `insert()` y `update()`.
- Una entidad con un `#[SoftDelete]` lanza una excepción: una fila eliminada tendría la clave, y ninguna consulta la devolvería. Usa `insert()` y `update()`, o `restore()`.
- La clave de una entidad con un [`#[Tenant]`](queries.md#soft-delete-y-tenants) debe contenerlo.
- MySQL y MariaDB actualizan la fila que tiene el mismo valor para cualquier clave única de la tabla, no solo la indicada. Cuando la entidad tiene otra clave única, o da su clave primaria, `upsert()` lanza una excepción en su lugar. MySQL no devuelve claves: una segunda consulta las lee. Todas las entidades de una llamada se escriben en una sola transacción.

Una fila eliminada también se puede conservar y ocultar de las consultas: consulta [soft delete](queries.md#soft-delete-y-tenants).

## Hacer referencia a una entidad sin cargarla

`reference()` da una entidad de la que solo se conoce la clave primaria, para escribir una relación o eliminar una fila:

```php
$customer = $db->reference(Customer::class, 5);   // no query
$db->insert(new Order($customer, amount: 120));
$db->delete($db->reference(Order::class, 42));
```

Leer otra propiedad de una referencia, o actualizarla, lanza una excepción: nada se carga sin que lo sepas. La clave foránea de la base de datos rechaza una clave que no existe.

## Enlazar entidades

Las filas de la tabla de enlace de una relación many-to-many se añaden con `link()` y se eliminan con `unlink()`:

```php
$db->link($user, fn(User $u) => $u->tags, $math, $compiler);   // INSERT INTO "user_tags" ...
$db->unlink($user, fn(User $u) => $u->tags, $math);            // DELETE FROM "user_tags" ...
```

Ambos devuelven el número de filas. Un enlace que ya existe se conserva, siempre que la tabla tenga una clave primaria o una restricción de unicidad sobre sus dos columnas. La propiedad `$user->tags` no se modifica.

## Modificar muchas filas a la vez

`delete()` y `update()` sobre una consulta modifican todas las filas que coinciden con una única sentencia, sin cargar las entidades:

```php
$deleted = $db->from(Order::class)->where(fn(Order $o) => $o->amount < 50)->delete();

$updated = $db->from(User::class)
    ->where(fn(User $u) => $u->status === UserStatus::Active)
    ->update(fn(User $u) => ['age' => $u->age + 1, 'status' => UserStatus::Pending]);
```

Ambos devuelven el número de filas. El filtro puede navegar por las relaciones y usar `orderBy()`, `take()` y `skip()`: las filas se seleccionan entonces por clave primaria en una subconsulta. Los nuevos valores solo se pueden calcular a partir de las columnas de la propia entidad.

## Seguimiento de cambios

`track()` toma un snapshot de las entidades indicadas. Después, `save()` escribe solo las columnas que han cambiado:

```php
$changes = $db->track($user);
$user->nickname = 'ada';
$changes->save();            // UPDATE "users" SET "nickname" = ? WHERE "id" = ?
```

Solo se comparan las entidades que se pasan a `track()`. Una entidad que ya no se usa se olvida, así que nada se acumula en modo worker.

## Detectar cambios concurrentes

Dos peticiones pueden cargar la misma entidad y luego modificarla: la segunda escritura borraría la primera. Una propiedad `int` con `#[Version]` lo impide:

```php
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

Cada escritura incrementa la versión. Cuando la fila se ha modificado o eliminado desde que se cargó la entidad, `update()`, `delete()` y `save()` lanzan una `Eyrie\Exception\StaleEntityException`, cuya propiedad `$entity` es la entidad rechazada: vuelve a cargarla y aplica de nuevo el cambio. Un `update()` sobre una consulta también incrementa la versión, sin comprobarla. Tras el rollback de una transacción, vuelve a cargar sus entidades: su versión ya no coincide.

## Transacciones

```php
$order = $db->transaction(function (Database $db) use ($user): Order {
    $order = new Order($user, 120, new \DateTimeImmutable());
    $db->insert($order);
    $db->from(User::class)->where(fn(User $u) => $u->id === $user->id)->update(fn(User $u) => ['status' => UserStatus::Active]);

    return $order;
});
```

La transacción se confirma (commit) cuando la closure termina, y se revierte (rollback) cuando lanza una excepción. Una transacción dentro de otra usa un savepoint: solo se revierten sus propios cambios.
