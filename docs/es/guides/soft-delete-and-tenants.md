---
title: Soft delete y tenants
description: Oculta las filas eliminadas y limita cada tenant a sus propias filas, en cada consulta y cada escritura.
source_blob: 61c028e1bae8
---

Dos atributos de mapeo ocultan filas a todas las consultas de una entidad y comprueban sus escrituras:

- `#[SoftDelete]` marca una fila como eliminada con una fecha, en lugar de borrarla.
- `#[Tenant]` limita una consulta o una escritura a las filas de un tenant, como el cliente de una aplicación SaaS.

Eyrie los aplica por sí mismo, también en los joins y las subconsultas que alcanzan la entidad. No se pueden olvidar en una consulta, como podría ocurrir con una condición copiada en cada `where()`. Los [filtros](queries.md#filtros-para-todas-las-consultas) cubren las demás condiciones que debe tener cada consulta.

Los ejemplos de esta página usan estas dos entidades:

```php
use Eyrie\Database;
use Eyrie\Mapping\Entity;
use Eyrie\Mapping\SoftDelete;
use Eyrie\Mapping\Tenant;

#[Entity(table: 'customers')]
final class Customer
{
    public int $id;
    public string $name;
}

#[Entity(table: 'invoices')]
final class Invoice
{
    public int $id;
    public int $total;

    #[Tenant]
    public Customer $tenant;                         // column tenant_id

    #[SoftDelete]
    public ?\DateTimeImmutable $deletedAt = null;    // column deleted_at
}
```

Una entidad puede tener uno de los dos atributos, ambos o ninguno. Ambos se describen en la [referencia del mapeo](../api/mapping.md#softdelete).

## Soft delete

`#[SoftDelete]` se pone en una propiedad `DateTimeImmutable` nullable. Una fila está eliminada cuando su columna no es `NULL`.

### Lectura

Las filas eliminadas quedan fuera de:

- cada consulta de la entidad: `toList()`, `first()`, `count()`, los agregados, `page()`, `groupBy()`;
- las colecciones cargadas por `include()`, como `$c->invoices`;
- las subconsultas de `array_any()`, `array_all()` y `count()` sobre una colección, y las consultas de otra entidad escritas en una closure (consulta [Otras entidades](queries.md#otras-entidades)).

```php
$invoices = $db->from(Invoice::class)->toList();
// SELECT ... FROM "invoices" t0 WHERE t0."deleted_at" IS NULL AND ...
```

Una entidad alcanzada por una relación many-to-one se sigue leyendo cuando está eliminada, en una condición, una proyección o `include()`. Una fila eliminada sigue existiendo, igual que la fila que hace referencia a ella: ocultarla haría `null` una relación que no acepta `null`. Si `Customer` tuviera un `#[SoftDelete]`, una factura de un cliente eliminado conservaría su cliente.

Dos métodos leen las filas eliminadas cuando se pide:

```php
$db->from(Invoice::class)->withDeleted()->toList();   // the deleted rows too
$db->from(Invoice::class)->onlyDeleted()->toList();   // only the deleted rows
```

Se aplican a la entidad consultada. Las colecciones cargadas por `include()` y las subconsultas siguen dejando fuera sus filas eliminadas. En una entidad sin `#[SoftDelete]`, `withDeleted()` y `onlyDeleted()` lanzan una `Eyrie\Exception\LogicException`.

### Escritura

| Llamada | Qué hace |
|---|---|
| `$db->softDelete(...$invoices)` | Escribe la fecha actual en la columna, por clave primaria, y la asigna a cada entidad |
| `$db->restore(...$invoices)` | Escribe `NULL` en la columna, y lo asigna a cada entidad |
| `$query->softDelete()` | Escribe la fecha actual para cada fila que coincide, en una sola sentencia. Devuelve el número de filas |
| `$db->delete(...$invoices)`, `$query->delete()` | Ejecutan un `DELETE`: las filas se borran, como en cualquier entidad |

```php
$db->softDelete($invoice);
$db->restore($invoice);

$db->from(Invoice::class)->where(fn(Invoice $i) => $i->total === 0)->softDelete();
```

Varias entidades pasadas a `softDelete()` o `restore()` se escriben en una sola transacción. Estos métodos lanzan una `Eyrie\Exception\LogicException` para una entidad sin `#[SoftDelete]`, y una `Eyrie\Exception\StaleEntityException` cuando una entidad con un `#[Version]` ha cambiado desde que se cargó.

Los `delete()`, `update()` y `softDelete()` sobre el conjunto de una consulta dejan fuera las filas ya eliminadas, como cualquier consulta. Para purgarlas, añade `withDeleted()`:

```php
$db->from(Invoice::class)
    ->withDeleted()
    ->where(fn(Invoice $i) => $i->deletedAt !== null && $i->deletedAt < new \DateTimeImmutable('-1 year'))
    ->delete();
```

`upsert()` **restaura** la fila borrada que tiene la clave, ya que la entidad indicada no está borrada: una importación recupera lo que un usuario había borrado. Una entidad cuya fecha de borrado está definida la escribe. Con una clave que excluye las filas borradas, `#[Unique('sku', where: 'deleted_at IS NULL')]` en PostgreSQL y SQLite, se inserta una fila nueva junto a la borrada, y una entidad borrada lanza una `Eyrie\Exception\LogicException`: cada llamada la insertaría de nuevo.

`insertMissing()` no cambia ninguna fila existente: rechaza una entidad con un `#[SoftDelete]`, con una `Eyrie\Exception\LogicException`, salvo que su clave excluya las filas borradas.

## Tenants

`#[Tenant]` se pone en una propiedad: una relación many-to-one, como `public Customer $tenant`, o una columna, como `public int $tenantId`. Todas las entidades con un `#[Tenant]` comparten el mismo tipo de tenant.

### Elegir el tenant

`forTenant()` devuelve una copia de la base de datos que solo ve las filas de un tenant. `allTenants()` devuelve una copia que ve las filas de todos los tenants, para las páginas de administración y los comandos:

```php
$db = $db->forTenant($customer);
$db->from(Invoice::class)->toList();
// SELECT ... FROM "invoices" t0 WHERE ... AND t0."tenant_id" = ?

$admin = $db->allTenants();
```

El tenant pasado a `forTenant()` puede ser:

- una entidad, como el cliente de la petición;
- el valor de la columna del tenant: un `int`, un `string`, un `BackedEnum`, o un [objeto de valor](types.md#objetos-de-valor) almacenado como entero o como texto, como un `Uuid`.

Cualquier otro objeto lanza una `Eyrie\Exception\InvalidArgumentException`.

La copia comparte la conexión y la transacción de la base de datos de la que procede, que no cambia. Créala en cada petición, a partir del usuario actual: un tenant guardado en un servicio compartido pasaría a la siguiente petición en modo worker. Las guías de [Symfony](symfony.md#filtrar-por-el-usuario-actual) y [Laravel](laravel.md#filtrar-por-el-usuario-actual) muestran dónde.

### Seguridad ante olvidos

Una consulta o una escritura sobre una entidad con un `#[Tenant]` lanza una `Eyrie\Exception\LogicException` cuando la base de datos no tiene ni `forTenant()` ni `allTenants()`:

```
Invoice has a #[Tenant]: choose it with forTenant(), or read every tenant with allTenants()
```

Un tenant olvidado es un error, nunca las filas de todos los tenants.

### Lectura

La condición sobre el tenant se añade a:

- cada consulta de la entidad, incluidos sus agregados, páginas y grupos;
- las colecciones cargadas por `include()`, y las subconsultas de `array_any()`, `array_all()` y `count()`;
- las consultas de otra entidad escritas en una closure;
- la cláusula `ON` de los joins de una relación hacia una entidad, también cuando la ruta viene de `orderByPath()` o `wherePath()`.

Cuando los datos son coherentes, una fila relacionada tiene el mismo tenant, y la condición del join no cambia nada. Desde la 1.1, un join hecho dentro de una subconsulta, como `array_any($c->invoices, fn(Invoice $i) => $i->author->name === $name)`, también la recibe: una consulta que lee ahí una entidad con un `#[Tenant]` necesita `forTenant()` o `allTenants()`, como cualquier otra.

Cuando los datos no son coherentes, una relación hacia una fila de otro tenant se lee como `null`. El `include()` de una relación que no puede ser nula lanza entonces una `Eyrie\Exception\LogicException` que la nombra: corrige la clave foránea, o lee la fila con `allTenants()`.

### Escritura

| Llamada | Regla |
|---|---|
| `insert()` | Asigna el tenant a una entidad cuya propiedad de tenant no está inicializada. Una entidad de otro tenant lanza una `Eyrie\Exception\LogicException` |
| `update()`, `delete()`, `softDelete()` de entidades | Solo modifican una fila del tenant. La fila de otro tenant queda sin cambios, y la llamada lanza una `Eyrie\Exception\StaleEntityException`, como para una entidad obsoleta |
| `$query->update()`, `$query->delete()`, `$query->softDelete()` | Añaden la condición: solo cambian las filas del tenant |
| `link()`, `unlink()` | Rechazan una entidad o un destino de otro tenant con una `Eyrie\Exception\LogicException`. Una referencia se comprueba leyendo su fila |
| `upsert()`, `insertMissing()` | La clave debe contener la propiedad del tenant, para que la fila de otro tenant nunca se actualice. Si no, lanzan una `Eyrie\Exception\LogicException` |

```php
$db = $db->forTenant($customer);

$invoice = new Invoice();
$invoice->total = 1200;
$db->insert($invoice);          // $invoice->tenant is now $customer
```

Con `allTenants()`, las escrituras no se comprueban: las entidades indican su propio tenant.

Una relación que puede ser nula hacia una fila de otro tenant se lee como `null` con `include()`, y `update()` conserva su clave foránea. Usa `track()` para actualizar un `clone` de la entidad, o una recuperada de una sesión: consulta [Actualizar la copia de una entidad con una relación oculta](queries.md#actualizar-la-copia-de-una-entidad-con-una-relación-oculta).

### Esquema

Una migración generada (`eyrie:migrations:generate`) crea un índice sobre la columna del tenant y después la columna de la fecha de eliminación, que lee cada consulta de la entidad: `(tenant_id, deleted_at)`, o una de ellas cuando la entidad tiene un solo atributo. También sirve a una clave foránea hacia el tenant, y no se crea cuando un índice ya empieza por estas columnas. Consulta [Migraciones](migrations.md).

Un `#[Unique]` de una entidad con un `#[Tenant]` debería contener la columna del tenant: si no, dos tenants no podrían tener el mismo valor. `eyrie:schema:check` avisa de uno que no la contiene.

## Lo que no se filtra

El SQL en bruto (`fetchAll()`, `iterate()`, `execute()`), `call()` y `reference()` no se filtran: Eyrie no cambia el SQL escrito a mano, y `reference()` no lee ninguna fila. Las filas de [`fromSql()`](queries.md#entidades-a-partir-de-sql-en-bruto) se filtran, no las tablas que lee su SQL.

En PostgreSQL, la [seguridad a nivel de fila][rls] comprueba una condición en la propia base de datos, también para el SQL directo y los demás clientes. Por ejemplo, con el tenant almacenado en un ajuste de la transacción:

```sql
ALTER TABLE invoices ENABLE ROW LEVEL SECURITY;
CREATE POLICY tenant_isolation ON invoices
    USING (tenant_id = current_setting('app.tenant_id')::int);
```

```php
$db->transaction(function (Database $db) use ($customer) {
    $db->fetchAll("SELECT set_config('app.tenant_id', ?, true)", [(string) $customer->id]);
    // the queries of this transaction only see the rows of this customer
});
```

El propietario de una tabla y los superusuarios no están sujetos a sus políticas, salvo que la tabla tenga `FORCE ROW LEVEL SECURITY`: conecta la aplicación con otro rol.

[rls]: https://www.postgresql.org/docs/current/ddl-rowsecurity.html
