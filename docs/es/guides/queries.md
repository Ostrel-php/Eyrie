---
title: Escribir consultas
description: Filtra, ordena, pagina y proyecta con Eyrie.
source_blob: ce2cac4bc5fe
---

Una consulta empieza con `$db->from(Entity::class)` y encadena operadores. Cada operador devuelve una nueva consulta: una consulta se puede guardar y reutilizar como base.

```php
$active = $db->from(User::class)->where(fn(User $u) => $u->status === UserStatus::Active);

$recent = $active->orderByDescending(fn(User $u) => $u->createdAt)->take(10);
$adults = $active->where(fn(User $u) => $u->age >= 18);
```

## Filtrar

`where()` recibe una closure con un parámetro, la entidad, que devuelve una condición. Varios `where()` se combinan con `AND`:

```php
$db->from(User::class)
    ->where(fn(User $u) => $u->age >= $min)
    ->where(fn(User $u) => str_ends_with($u->email, '@example.com'));
```

Para un `OR`, escribe `||` en una misma closure. Lo que no depende de la entidad lo decide PHP, lo que permite un filtro opcional: sin búsqueda, la segunda línea no filtra nada.

```php
->where(fn(User $u) => $u->age < 18 || $u->status === UserStatus::Disabled)
->where(fn(User $u) => $search === null || str_contains($u->email, $search))
```

Cuando el número de condiciones solo se conoce en tiempo de ejecución, `array_any()` repite una para cada elemento de una lista con `OR`, y `array_all()` con `AND`:

```php
->where(fn(Product $p) => array_any($words, fn(string $w) => str_contains($p->name, $w)))
// WHERE (name LIKE ? OR name LIKE ?)
```

Las variables que usa la closure se leen al ejecutar la consulta y se envían como parámetros SQL: nunca se concatenan en el SQL.

## Ordenar

`orderBy()` ordena de forma ascendente y `orderByDescending()` de forma descendente. Cada llamada añade un criterio de ordenación:

```php
$db->from(User::class)
    ->orderByDescending(fn(User $u) => $u->createdAt)
    ->orderBy(fn(User $u) => strtolower($u->email));
```

`orderBy()` también acepta un `SortDirection`, el enum de PHP 8.6, disponible en PHP 8.4 y 8.5 mediante `symfony/polyfill-php86`:

```php
->orderBy(fn(User $u) => $u->age, \SortDirection::Descending)
```

## Paginar

`skip()` y `take()` se traducen a `OFFSET` y `LIMIT`:

```php
$page = $db->from(User::class)->orderBy(fn(User $u) => $u->id)->skip(40)->take(20)->toList();
```

`page()` lee una página por cursor: empieza después de la última fila de la página anterior, que la base encuentra en un índice. Una página al final de la lista es tan rápida como la primera, donde `OFFSET` lee todas las filas anteriores.

```php
$page = $db->from(User::class)
    ->orderByDescending(fn(User $u) => $u->createdAt)
    ->page(20, $cursor);

$page->items;    // los usuarios de la página
$page->next;     // cursor de la página siguiente, null en la última
$page->previous; // cursor de la página anterior, null en la primera
```

La primera página no recibe cursor. La clave primaria termina la ordenación: dos usuarios creados en el mismo momento nunca están en dos páginas. Un índice sobre las columnas ordenadas, y luego la clave primaria, sirve la consulta.

Un cursor mal formado, o creado para una consulta con otra ordenación, lanza una `InvalidCursorException`: respóndala con un error 400. `page()` no puede seguir a `take()`, `skip()` ni `distinct()`.

El cursor contiene los valores ordenados de una fila, en base64, que cualquiera puede leer: no pagine por cursor con una ordenación cuyo valor deba permanecer privado.

## Proyecciones

`select()` lee solo las columnas que necesitas y construye el resultado directamente, sin crear entidades.

En una clase, con argumentos posicionales o con nombre:

```php
$summaries = $db->from(User::class)
    ->select(fn(User $u) => new UserSummary($u->id, label: $u->firstName . ' ' . $u->lastName))
    ->toList();
```

En un array, o en un único valor:

```php
$rows = $db->from(User::class)->select(fn(User $u) => ['id' => $u->id, 'email' => $u->email])->toList();
$emails = $db->from(User::class)->select(fn(User $u) => $u->email)->toList();
```

Una propiedad seleccionada tal cual conserva su tipo PHP: una fecha es un `DateTimeImmutable` y un enum es un caso del enum. Un valor que no depende de la entidad, como una variable, se pasa al resultado sin pasar por la base de datos.

`distinct()` conserva uno solo de los resultados iguales:

```php
$codes = $db->from(User::class)->select(fn(User $u) => $u->country?->code)->distinct()->toList();
```

## Contar y agregar

Estos métodos ejecutan la consulta y devuelven un único valor. Tienen en cuenta `where()`, `take()` y `skip()`:

| Método | Devuelve |
|---|---|
| `count()` | El número de filas |
| `any()`, `any(fn(Order $o) => ...)` | Si alguna fila coincide |
| `sum(fn(Order $o) => $o->amount)` | La suma, `0` si no hay filas, como `array_sum([])` |
| `average(fn(Order $o) => $o->amount)` | La media como `float`, o `null` si no hay filas |
| `min(...)`, `max(...)` | El valor más pequeño o más grande, o `null` si no hay filas. Una propiedad conserva su tipo PHP, como una fecha |

## Agrupar

`groupBy()` recibe la clave de los grupos y después una closure que convierte cada grupo en un resultado. Esa closure recibe la clave y las filas del grupo, y las agrega con las funciones de PHP:

```php
$totals = $db->from(Order::class)->groupBy(
    fn(Order $o) => $o->user->country?->code,
    fn(?string $country, array $orders) => [
        'country' => $country,
        'orders' => count($orders),
        'total' => array_sum(array_column($orders, 'amount')),
        'largest' => max(array_map(fn(Order $o) => $o->amount, $orders)),
    ],
)->toList();
// SELECT "t0.user.country"."code", COUNT(*), SUM(t0."amount"), MAX(t0."amount") FROM "orders" t0 ... GROUP BY 1 ORDER BY 1
```

| PHP | SQL |
|---|---|
| `count($rows)` | `COUNT(*)` |
| `array_sum(array_column($rows, 'amount'))` | `SUM(amount)` |
| `array_sum(array_map(fn($o) => ..., $rows))` | `SUM(...)` |
| `min(...)`, `max(...)` de `array_column()` o `array_map()` | `MIN(...)`, `MAX(...)` |

La closure de resultado conserva su significado en PHP: con los mismos grupos en memoria, devuelve los mismos resultados.

### Filtrar y ordenar los grupos

Después de `groupBy()`, los operadores se aplican a los grupos: `where()`, `orderBy()`, `take()`, `skip()` y `count()`, cuyas closures reciben el resultado de cada grupo. Un `where()` antes de `groupBy()` filtra las filas.

```php
$bestSellers = $db->from(OrderLine::class)
    ->where(fn(OrderLine $l) => $l->order->placedAt >= $start)
    ->groupBy(
        fn(OrderLine $l) => $l->product->name,
        fn(string $product, array $lines) => new Sales($product, array_sum(array_column($lines, 'quantity'))),
    )
    ->where(fn(Sales $s) => $s->quantity > 100)
    ->orderByDescending(fn(Sales $s) => $s->quantity)
    ->take(10)
    ->toList();
```

Una closure lee las claves de un array, los parámetros promovidos de un constructor, o el propio parámetro si es un único valor. Sin `orderBy()`, y con resultados iguales, los grupos se ordenan por clave.

Las fechas se agrupan por el texto de `format()`, en la zona horaria de PHP:

```php
$byMonth = $db->from(Order::class)->groupBy(
    fn(Order $o) => $o->placedAt->format('Y-m'),
    fn(string $month, array $orders) => ['month' => $month, 'total' => array_sum(array_column($orders, 'amount'))],
)->toList();
```

## Otras entidades

Una closure puede consultar una entidad que ninguna relación enlaza, con `where()`, y después `any()`, `count()`, `sum()`, `average()`, `min()` o `max()`. La lista de otra consulta también se lee en la misma sentencia:

```php
$db->from(User::class)->where(fn(User $u) => $db->from(Ban::class)->any(fn(Ban $b) => $b->email === $u->email));
// WHERE EXISTS (SELECT 1 FROM "bans" s1 WHERE (s1."email" = t0."email"))

$db->from(Product::class)->where(fn(Product $p) => $p->price > $db->from(Offer::class)->where(fn(Offer $o) => $o->sku === $p->sku)->max(fn(Offer $o) => $o->price));

$big = $db->from(Order::class)->where(fn(Order $o) => $o->amount > 1000)->select(fn(Order $o) => $o->user->id);
$db->from(User::class)->where(fn(User $u) => in_array($u->id, $big->toList(), true));
// WHERE t0."id" IN (SELECT ...)
```

En memoria, estas closures ejecutan una consulta por cada elemento, con el mismo resultado.

## Filtrar y ordenar en tiempo de ejecución

Un filtro o una ordenación elegidos por un cliente, como el nombre de un campo en una query string, no son una closure escrita en el código. `wherePath()` y `orderByPath()` reciben en su lugar la ruta de una propiedad:

```php
$query = $db->from(User::class)
    ->wherePath('age', '>=', 18)
    ->wherePath('email', 'startsWith', $search, ignoreCase: true)
    ->wherePath('country.code', 'in', ['FR', 'GB'])
    ->orderByPath('createdAt', \SortDirection::Descending);
```

La ruta se comprueba con el mapeo y puede seguir relaciones many-to-one. El valor siempre se envía como parámetro. Operadores: `=`, `<>`, `<`, `<=`, `>`, `>=`, `in`, `startsWith`, `endsWith` y `contains`.

## Soft delete y tenants

Dos atributos ocultan filas en todas las consultas de una entidad, también en los joins y las subconsultas, y comprueban las escrituras.

```php
use Eyrie\Mapping\SoftDelete;
use Eyrie\Mapping\Tenant;

#[Entity(table: 'invoices')]
final class Invoice
{
    #[Tenant]
    public Customer $tenant;                         // or a column: public int $tenantId

    #[SoftDelete]
    public ?\DateTimeImmutable $deletedAt = null;
    // ...
}
```

**Soft delete.** Las filas cuya fecha de eliminación está definida quedan fuera de las consultas de la entidad, de las colecciones cargadas con `include()`, y de `array_any()`, `array_all()` y `count()` sobre una colección. Una entidad alcanzada por una relación many-to-one se sigue leyendo cuando está eliminada: la factura de un cliente eliminado conserva su cliente.

```php
$db->softDelete($invoice);                                   // writes the date, and gives it to the entity
$db->restore($invoice);
$db->from(Invoice::class)->where(fn(Invoice $i) => $i->total === 0)->softDelete();
$db->from(Invoice::class)->withDeleted()->toList();          // the deleted rows too
$db->from(Invoice::class)->onlyDeleted()->toList();
```

`delete()` sigue eliminando la fila.

**Tenants.** Una consulta o una escritura sobre una entidad con un `#[Tenant]` necesita el tenant de la petición, y lanza una excepción sin él:

```php
$db = $db->forTenant($customer);     // an entity, or the value of the column: an id, a Uuid, an enum
$db->from(Invoice::class)->toList(); // WHERE t0."tenant_id" = ?
$db->allTenants();                   // every tenant: administration, commands
```

- La condición se añade a las consultas de la entidad, a sus colecciones y subconsultas, y a los joins que llegan a ella, también los de `orderByPath()` y `wherePath()`.
- `insert()` da el tenant a una entidad cuya propiedad no está inicializada, y rechaza una entidad de otro tenant.
- `update()`, `delete()` y `softDelete()` de una entidad solo modifican una fila del tenant: si no, lanzan una `StaleEntityException`.
- `link()` y `unlink()` rechazan una entidad o un destino de otro tenant.
- La clave de `upsert()` debe contener la propiedad del tenant.
- `forTenant()` devuelve una copia de la base de datos, como `filtered()`: créala en cada petición.

Un `#[Unique]` de la entidad debería contener el tenant: `eyrie:schema:check` avisa de uno que no lo contiene, ya que dos tenants no podrían tener el mismo valor.

## Filtros para todas las consultas

Para otras condiciones que deben tener todas las consultas de una entidad, escribe un filtro:

```php
use Eyrie\Filter;

final readonly class RegionFilter implements Filter
{
    public function __construct(private Region $region)
    {
    }

    public function condition(string $class): ?\Closure
    {
        return match ($class) {
            Invoice::class => fn(Invoice $i) => $i->region === $this->region,
            Customer::class => fn(Customer $c) => $c->region === $this->region,
            default => null,
        };
    }
}

$db = $db->filtered(new RegionFilter($region));
$db->from(Invoice::class)->toList();                         // WHERE t0."region_id" = ?
$db->unfiltered(RegionFilter::class)->from(Invoice::class);  // without it
```

`filtered()` devuelve una copia de la base de datos: la original no cambia, y la copia comparte su conexión y su transacción. Créala en cada petición, a partir del usuario actual: un filtro guardado en un servicio compartido pasaría a la siguiente petición en modo worker. Las guías de [Symfony](symfony.md#filtrar-por-el-usuario-actual) y [Laravel](laravel.md#filtrar-por-el-usuario-actual) muestran dónde.

Las condiciones se añaden a las consultas de la entidad, a sus agregados, páginas y grupos, a los `update()` y `delete()` por conjuntos, y a las colecciones cargadas con `include()`. No se añaden a:

- `insert()`, `update()`, `delete()` y `upsert()` de entidades, que escriben los objetos pasados;
- `reference()`, `call()` y el SQL directo.

Una consulta que lee una entidad filtrada a través de una relación a una entidad, en una condición, una proyección, una ordenación o `include()`, o a través de `array_any()` sobre una colección, lanza una excepción: la condición todavía no se puede añadir ahí, y la consulta devolvería filas que el filtro oculta. Consulta la entidad filtrada directamente, o quita el filtro con `unfiltered()`. Los atributos de [soft delete y tenants](#soft-delete-y-tenants) no tienen este límite.

En PostgreSQL, la [row-level security][rls] comprueba una condición en la propia base de datos, también para el SQL directo y los demás clientes.

Una condición que no es una cuestión de seguridad también se puede escribir una sola vez y pasar a `where()`:

```php
final class Invoices
{
    public static function unpaid(): \Closure
    {
        return static fn(Invoice $i) => null === $i->paidAt;
    }
}

$db->from(Invoice::class)->where(Invoices::unpaid())->toList();
```

## Ejecutar una consulta

| Método | Devuelve |
|---|---|
| `toList()` | Todas las filas, como entidades o como la proyección |
| `first()` | La primera fila, o `null` |
| `foreach ($query as $result)` | Los resultados uno a uno, leídos por lotes |
| `toSql()` | El SQL y sus parámetros, sin ejecutar la consulta |

### Leer muchas filas

`toList()` mantiene todos los resultados en memoria. Un `foreach` sobre la consulta los lee por lotes de 1000, con sus relaciones:

```php
foreach ($db->from(Order::class)->include(fn(Order $o) => $o->lines) as $order) {
    fputcsv($file, $export->row($order));
}
```

### Bloquear filas

`forUpdate()` bloquea las filas hasta el final de la transacción, para que ninguna otra las modifique mientras tanto. Con `skipLocked: true`, se omiten las filas que otra transacción ha bloqueado, lo que permite que varios workers compartan una cola:

```php
$db->transaction(function (Database $db) {
    $jobs = $db->from(Job::class)->where(fn(Job $j) => !$j->done)->take(10)->forUpdate(skipLocked: true)->toList();
    // ...
});
```

`forShare()` también bloquea las filas, pero comparte el bloqueo con los demás lectores: todavía pueden leer las filas y bloquearlas en modo compartido, y solo una modificación o `forUpdate()` esperan. Las filas no cambian mientras la transacción depende de ellas, como el stock de los productos de un pedido.

Con `noWait: true`, una fila que otra transacción ha bloqueado lanza de inmediato una `LockNotAvailableException`, en lugar de esperar. PostgreSQL anula entonces la transacción, MySQL y MariaDB no: ejecute la consulta en una transacción anidada, cuyo savepoint se revierte, para continuar de la misma forma en todas las bases:

```php
$db->transaction(function (Database $db) use ($id) {
    try {
        $account = $db->transaction(fn(Database $db) => $db->from(Account::class)->where(fn(Account $a) => $a->id === $id)->forUpdate(noWait: true)->first());
    } catch (LockNotAvailableException) {
        // otro usuario está editando esta cuenta
    }
    // la transacción continúa
});
```

[rls]: https://www.postgresql.org/docs/current/ddl-rowsecurity.html
