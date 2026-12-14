---
title: Escribir datos
description: Inserta, actualiza y elimina entidades, modifica muchas filas a la vez, haz un seguimiento de los cambios y usa transacciones.
source_blob: 58f0eedbd9e4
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
- Una relación many-to-one se escribe como su clave foránea, a partir de la clave primaria de la entidad relacionada. Esa entidad debe insertarse antes.
- Las colecciones no se escriben: inserta o actualiza cada entidad de una colección por separado.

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
