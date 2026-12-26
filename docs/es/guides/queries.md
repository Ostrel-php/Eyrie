---
title: Escribir consultas
description: Filtra, ordena, pagina, proyecta, agrupa y bloquea filas con Eyrie.
source_blob: f2ef157e84c5
---

Una consulta empieza con `$db->from(Entity::class)` y encadena operadores. Cada operador devuelve una nueva consulta y deja sin cambios aquella sobre la que se llamó: una consulta se puede guardar y reutilizar como base.

```php
use App\Entity\User;
use App\Entity\UserStatus;
use Eyrie\Database;

$active = $db->from(User::class)->where(fn(User $u) => $u->status === UserStatus::Active);

$recent = $active->orderByDescending(fn(User $u) => $u->createdAt)->take(10);
$adults = $active->where(fn(User $u) => $u->age >= 18);
```

`$db` es el `Eyrie\Database` creado en [Primeros pasos](../getting-started.md#crear-el-objeto-de-base-de-datos). `$query->entity()` devuelve la clase que lee una consulta, como `User::class`. Cada método se enumera en la [referencia de la API](../api/query.md).

## Las entidades de esta página

Los ejemplos usan estas entidades. Las demás, como `Product` o `Job`, son entidades simples con las propiedades que lee el ejemplo.

```php
namespace App\Entity;

use Eyrie\Mapping\Entity;
use Eyrie\Mapping\ReferencedBy;

enum UserStatus: string
{
    case Active = 'active';
    case Disabled = 'disabled';
}

#[Entity(table: 'countries')]
final class Country
{
    public int $id;
    public string $code;
}

#[Entity(table: 'users')]
final class User
{
    public int $id;
    public string $email;
    public string $firstName;
    public string $lastName;
    public int $age;
    public UserStatus $status;
    public ?Country $country;
    public \DateTimeImmutable $createdAt;

    /** @var list<Order> */
    #[ReferencedBy(Order::class, 'user')]
    public array $orders;
}

#[Entity(table: 'orders')]
final class Order
{
    public int $id;
    public int $amount;
    public User $user;
    public \DateTimeImmutable $placedAt;
}
```

[Relaciones](relations.md) explica cómo se mapean `$country`, `$user` y `$orders`.

## Cuándo se ejecuta la consulta

Construir una consulta no ejecuta ningún SQL. Los operadores (`where()`, `orderBy()`, `select()`, `include()`...) solo registran lo que debe hacer la consulta. El SQL se ejecuta cuando se llama a un método terminal:

| Método terminal | Ejecuta |
|---|---|
| `toList()`, `first()` | Un `SELECT` de los resultados |
| `foreach ($query as $result)` | Un `SELECT` leído por lotes |
| `page()` | Un `SELECT` de una página |
| `count()`, `any()`, `sum()`, `average()`, `min()`, `max()` | Un `SELECT` de un solo valor |
| `delete()`, `update()`, `softDelete()` | Un `DELETE` o un `UPDATE` de las filas que coinciden |

Las closures también se traducen a SQL en ese momento: una closure que no se puede traducir lanza una `Eyrie\Exception\UntranslatableExpression` cuando la consulta se ejecuta por primera vez, no cuando se llama a `where()`. `toSql()` traduce sin ejecutar, y PHPStan o `eyrie:lint` señalan el error antes de que se ejecute el código (consulta [Reglas de traducción](translation.md#errores)). [Conceptos](concepts.md) explica este ciclo de vida.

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

Lo que puede contener una closure, y el SQL en el que se convierte, se enumera en [Reglas de traducción](translation.md).

## Ordenar

`orderBy()` ordena de forma ascendente, `orderByDescending()` de forma descendente. Cada llamada añade una clave de ordenación:

```php
$db->from(User::class)
    ->orderByDescending(fn(User $u) => $u->createdAt)
    ->orderBy(fn(User $u) => strtolower($u->email));
```

Los valores `null` van al final en orden ascendente y primero en orden descendente, en todas las bases de datos, como en PostgreSQL.

`orderBy()` también acepta un `SortDirection`, el enum de PHP 8.6, disponible en PHP 8.4 y 8.5 a través de `symfony/polyfill-php86`:

```php
->orderBy(fn(User $u) => $u->age, \SortDirection::Descending)
```

Sin `orderBy()`, la base de datos devuelve las filas en cualquier orden, que puede cambiar de una ejecución a otra.

## Paginar

`skip()` y `take()` se traducen a `OFFSET` y `LIMIT`:

```php
$page = $db->from(User::class)->orderBy(fn(User $u) => $u->id)->skip(40)->take(20)->toList();
```

`page()` lee una página por cursor: empieza después de la última fila de la página anterior, que la base de datos encuentra en un índice. Una página lejos en la lista es igual de rápida que la primera, mientras que `OFFSET` lee todas las filas anteriores.

```php
$page = $db->from(User::class)
    ->orderByDescending(fn(User $u) => $u->createdAt)
    ->page(20, $cursor);

$page->items;    // the users of the page
$page->next;     // cursor of the next page, null on the last one
$page->previous; // cursor of the previous page, null on the first one
```

`page()` devuelve un [`Eyrie\Page`](../api/page.md). La primera página no recibe cursor, o `null`. La clave primaria termina el orden: dos usuarios creados al mismo tiempo nunca están en dos páginas. Un índice sobre las columnas ordenadas, seguidas de la clave primaria, sirve a la consulta.

`page()` lanza:

- una `Eyrie\Exception\InvalidCursorException` cuando el cursor está mal formado, o se construyó para una consulta con otro orden: respóndela con un error 400;
- una `Eyrie\Exception\InvalidArgumentException` cuando el tamaño es inferior a 1;
- una `Eyrie\Exception\LogicException` cuando la consulta tiene `take()`, `skip()` o `distinct()`.

El cursor contiene los valores ordenados de una fila, en base64, que cualquiera puede leer: no ordenes una página por cursor sobre un valor que deba seguir siendo privado.

## Proyecciones

`select()` lee solo las columnas que necesitas y construye el resultado directamente, sin crear entidades.

En una clase, con argumentos por posición o con nombre:

```php
final readonly class UserSummary
{
    public function __construct(public int $id, public string $label)
    {
    }
}

$summaries = $db->from(User::class)
    ->select(fn(User $u) => new UserSummary($u->id, label: $u->firstName . ' ' . $u->lastName))
    ->toList();
```

En un array, o un solo valor:

```php
$rows = $db->from(User::class)->select(fn(User $u) => ['id' => $u->id, 'email' => $u->email])->toList();
$emails = $db->from(User::class)->select(fn(User $u) => $u->email)->toList();
```

Una propiedad seleccionada tal cual conserva su tipo PHP: una fecha es un `DateTimeImmutable`, un enum es un caso del enum. Un valor que no depende de la entidad, como una variable, se pasa al resultado sin pasar por la base de datos. `include()` se ignora con `select()`.

`distinct()` conserva uno de los resultados iguales:

```php
$codes = $db->from(User::class)->select(fn(User $u) => $u->country?->code)->distinct()->toList();
```

## Contar y agregar

Estos métodos ejecutan la consulta y devuelven un solo valor. Tienen en cuenta `where()`, `take()` y `skip()`:

| Método | Devuelve |
|---|---|
| `count()` | El número de filas. Después de `distinct()`, el número de resultados distintos |
| `any()`, `any(fn(Order $o) => ...)` | Si alguna fila coincide. La closure es una condición adicional, como en `where()` |
| `sum(fn(Order $o) => $o->amount)` | La suma, `0` sin filas, como `array_sum([])` |
| `average(fn(Order $o) => $o->amount)` | La media como `float`, o `null` sin filas |
| `min(...)`, `max(...)` | El valor más pequeño o más grande, o `null` sin filas. Una propiedad conserva su tipo PHP, como una fecha |

La closure de `sum()`, `average()`, `min()` y `max()` debe devolver un solo valor. Un array o un objeto lanza una `Eyrie\Exception\LogicException`.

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

`groupBy()` lanza una `Eyrie\Exception\LogicException` cuando `orderBy()`, `take()` o `skip()` van antes (se aplican a los grupos: llámalos después), o cuando la consulta tiene `distinct()`, `forUpdate()` o `forShare()`.

### Varios valores en una clave

La closure de la clave puede devolver un array. La closure del resultado lee sus valores en la clave:

```php
$byStatusAndCountry = $db->from(Order::class)->groupBy(
    fn(Order $o) => ['status' => $o->status, 'country' => $o->user->country?->code],
    fn(array $key, array $orders) => [
        'status' => $key['status'],
        'country' => $key['country'],
        'total' => array_sum(array_column($orders, 'amount')),
    ],
)->toList();
// ... GROUP BY 1, 2 ORDER BY 1, 2
```

Los nombres son opcionales: con `[$o->status, $o->amount]`, el estado es `$key[0]`. El resultado devuelve los valores uno a uno, y no la `$key` entera.

### Filtrar y ordenar los grupos

`groupBy()` devuelve un [`Eyrie\Groups`](../api/groups.md). Sus métodos se aplican a los grupos, y sus closures reciben el resultado de cada grupo:

| Método | Hace |
|---|---|
| `where()` | Conserva los grupos cuyo resultado coincide (`HAVING` en SQL) |
| `orderBy()`, `orderByDescending()` | Ordena los grupos por su resultado |
| `take()`, `skip()` | Conserva los primeros grupos, o los omite |
| `count()` | Ejecuta la consulta y devuelve el número de grupos |
| `toList()`, `first()` | Ejecuta la consulta y devuelve los resultados, o el primero o `null` |
| `toSql()` | Devuelve el SQL y sus parámetros, sin ejecutar la consulta |

Un `where()` antes de `groupBy()` filtra las filas, un `where()` después filtra los grupos:

```php
final readonly class Sales
{
    public function __construct(public string $product, public int $quantity)
    {
    }
}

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

Una closure lee las claves de un array, los parámetros promovidos de un constructor, o el propio parámetro para un solo valor. Sin `orderBy()`, y para resultados iguales, los grupos se ordenan por clave.

Las fechas se agrupan por el texto de `format()`, en la zona horaria de PHP:

```php
$byMonth = $db->from(Order::class)->groupBy(
    fn(Order $o) => $o->placedAt->format('Y-m'),
    fn(string $month, array $orders) => ['month' => $month, 'total' => array_sum(array_column($orders, 'amount'))],
)->toList();
```

## Otras entidades

Una closure puede consultar una entidad que ninguna relación enlaza, con `where()` y después `any()`, `count()`, `sum()`, `average()`, `min()` o `max()`. La lista de otra consulta también se lee en la misma sentencia:

```php
$db->from(User::class)->where(fn(User $u) => $db->from(Ban::class)->any(fn(Ban $b) => $b->email === $u->email));
// WHERE EXISTS (SELECT 1 FROM "bans" s1 WHERE (s1."email" = t0."email"))

$db->from(Product::class)->where(fn(Product $p) => $p->price > $db->from(Offer::class)->where(fn(Offer $o) => $o->sku === $p->sku)->max(fn(Offer $o) => $o->price));

$big = $db->from(Order::class)->where(fn(Order $o) => $o->amount > 1000)->select(fn(Order $o) => $o->user->id);
$db->from(User::class)->where(fn(User $u) => in_array($u->id, $big->toList(), true));
// WHERE t0."id" IN (SELECT ...)
```

Estas consultas internas se ejecutan dentro del SQL de la externa: `$big->toList()` no se llama por separado. En memoria, estas closures ejecutarían una consulta por cada elemento, con el mismo resultado.

## Entidades a partir de SQL en bruto

Algunas consultas no tienen closure: una consulta recursiva sobre un árbol, un `UNION`, una función de ventana. `fromSql()` recibe el `SELECT`, y empieza una consulta sobre sus filas:

```php
$tree = $db->fromSql(Category::class, <<<'SQL'
    WITH RECURSIVE tree AS (
        SELECT * FROM categories WHERE id = ?
        UNION ALL
        SELECT c.* FROM categories c JOIN tree t ON c.parent_id = t.id
    )
    SELECT * FROM tree
    SQL, [$root->id]);

$tree->where(fn(Category $c) => $c->isPublished)->orderBy(fn(Category $c) => $c->name)->toList();
$tree->count();
```

Se aplican todos los operadores, incluidos `include()`, `page()` y los `update()` y `delete()` sobre el conjunto. También el [tenant, el borrado lógico](soft-delete-and-tenants.md) y los [filtros](#filtros-para-todas-las-consultas), que `fetchAll()` no conoce.

- **Las columnas:** el `SELECT` devuelve las de la tabla de la entidad, por sus nombres, como hace `SELECT *`. Las demás se ignoran.
- **Los parámetros** se escriben `?`, y se convierten como en [`fetchAll()`](database.md#sql-directo).
- **El orden** del SQL no se conserva: usa `orderBy()`.
- **El tenant y los filtros se aplican a las filas que devuelve el SQL,** no a las tablas que lee: una suma calculada en el SQL suma las filas de todos los tenants, salvo que el SQL tenga la condición.
- **`forUpdate()` y `forShare()`** lanzan una `Eyrie\Exception\LogicException`: bloquea las filas en el SQL.
- El precalentamiento y PHPStan no comprueban el SQL.

## Filtrar y ordenar en tiempo de ejecución

Un filtro o un orden elegido por un cliente, como un nombre de campo en una query string, no es una closure escrita en el código. `wherePath()` y `orderByPath()` reciben en su lugar la ruta de una propiedad:

```php
$query = $db->from(User::class)
    ->wherePath('age', '>=', 18)
    ->wherePath('email', 'startsWith', $search, ignoreCase: true)
    ->wherePath('country.code', 'in', ['FR', 'GB'])
    ->orderByPath('createdAt', \SortDirection::Descending);
```

La ruta es un nombre de propiedad, o varios separados por puntos para seguir relaciones many-to-one. Se comprueba frente al mapeo. El valor siempre se envía como parámetro.

| Operador | Coincide con las filas donde la propiedad |
|---|---|
| `=`, `<>` | Es igual, o distinta, al valor |
| `<`, `<=`, `>`, `>=` | Se compara con el valor |
| `in` | Es uno de los valores de una lista |
| `startsWith`, `endsWith`, `contains` | Empieza por, termina en o contiene el texto |

`ignoreCase: true` compara en minúsculas, y solo se aplica a `startsWith`, `endsWith` y `contains`: se ignora con los demás operadores. Las reglas de `null` son las de una closure: `wherePath('country.code', '=', null)` se convierte en `IS NULL`.

- Un operador desconocido lanza una `Eyrie\Exception\InvalidArgumentException` cuando se llama a `wherePath()`. Respóndela con un error 400 cuando el operador viene de un cliente.
- Una ruta que no es una propiedad de la entidad, en `wherePath()` u `orderByPath()`, lanza una `Eyrie\Exception\MappingException` cuando se ejecuta la consulta o se llama a `toSql()`.

Comprueba las rutas que puede usar un cliente frente a una lista propia antes de pasarlas: si no, se puede leer cualquier propiedad mapeada.

## Soft delete y tenants

`#[SoftDelete]` oculta las filas eliminadas, y `#[Tenant]` limita cada consulta a las filas de un tenant. Ambos se aplican a las consultas de esta página sin ninguna llamada: las filas que ocultan quedan fuera de las consultas, los joins, las subconsultas y las colecciones. [Soft delete y tenants](soft-delete-and-tenants.md) describe sus reglas para las lecturas y las escrituras, con `withDeleted()`, `onlyDeleted()`, `forTenant()` y `allTenants()`.

## Filtros para todas las consultas

Para otras condiciones que debe tener cada consulta de una entidad, escribe un filtro: una clase que implementa `Eyrie\Filter`, cuyo `condition()` devuelve la closure de una entidad, o `null` para las entidades que no filtra.

```php
use App\Entity\Customer;
use App\Entity\Invoice;
use App\Entity\Region;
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

Las condiciones se añaden a las consultas de la entidad, sus agregados, páginas y grupos, los `update()` y `delete()` sobre el conjunto, y las colecciones cargadas por `include()`. No se añaden a:

- `insert()`, `update()`, `delete()` y `upsert()` de entidades, que escriben los objetos indicados;
- `reference()`, `call()` y el SQL directo.

Las condiciones también alcanzan a las entidades filtradas que una consulta lee a través de una relación o una subconsulta:

- **Una colección,** en `array_any()`, `array_all()` y `count()`, y una consulta sobre [otra entidad](#otras-entidades) en una closure: las filas ocultas ni se encuentran ni se cuentan.
- **Una relación que puede ser nula,** como `?Customer $customer`: un cliente oculto se lee como `null`, igual que uno que falta. Una proyección da `null`, `include()` da `null` a la propiedad, y una condición compara un `null`: `$i->customer?->name === 'Smith'` es falso, `$i->customer?->name !== 'Smith'` es verdadero.
- **Una relación que no puede ser nula,** como `Customer $customer`: la fila que la lee se excluye, como haría un join interno. `$db->from(Invoice::class)->select(fn(Invoice $i) => $i->customer->name)` no devuelve ningún nombre para las facturas de un cliente oculto, e `include(fn(Invoice $i) => $i->customer)` excluye esas facturas. `count()`, `any()` y los demás métodos de la misma consulta también las excluyen.

La clave foránea en sí es una columna de la factura, que no oculta nada: `$i->customer->id`, `$i->customer === $customer` y `$i->customer === null` la leen, también para un cliente oculto.

```php
$db = $db->filtered(new RegionFilter($region));
$db->from(Invoice::class)->where(fn(Invoice $i) => $i->customer->name === 'Smith')->toList();
// WHERE ("t0.customer"."name" = ?) AND (t0."region_id" = ?) AND ("t0.customer"."id" IS NULL OR ("t0.customer"."region_id" = ?))
```

Da el filtro a las dos entidades, como hace `RegionFilter`, para que ninguna fila haga referencia a una oculta. La condición de un filtro no se filtra a su vez: cuando lee otra entidad, como `fn(Customer $c) => $c->country->region === $this->region`, no se le añaden los filtros de `Country`.

- **Escribir una entidad con una relación oculta:** `update()` deja su clave foránea sin cambios. Una copia de la entidad necesita `track()`: consulta [más abajo](#actualizar-la-copia-de-una-entidad-con-una-relación-oculta).
- **Una consulta dentro de una closure** se ejecuta en el SQL de la que la rodea, con sus filtros: parte de la misma copia en las dos. Una consulta interior con un filtro, o un tenant, que la exterior no tiene lanza una `Eyrie\Exception\LogicException`.

En PostgreSQL, la [seguridad a nivel de fila](soft-delete-and-tenants.md#lo-que-no-se-filtra) comprueba una condición en la propia base de datos, también para el SQL directo y los demás clientes.

Una condición que no es una cuestión de seguridad también se puede escribir una vez y pasar a `where()`:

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

### Actualizar la copia de una entidad con una relación oculta

`include()` da `null` a una relación que puede ser nula cuya entidad oculta un filtro, o pertenece a otro tenant. La fila sigue teniendo su clave foránea: el `null` solo dice que no puedes ver la entidad. `update()` y `upsert()` lo saben, y dejan la clave foránea sin cambios:

```php
$db = $db->filtered(new RegionFilter($region));
$invoice = $db->from(Invoice::class)->include(fn(Invoice $i) => $i->customer)->first();
$invoice->customer;               // null: el cliente está en otra región

$invoice->total = 1200;
$db->update($invoice);            // la fila conserva su customer_id
```

**Una copia pierde esta información,** que Eyrie asocia al objeto devuelto por la consulta. Un `clone`, o una entidad recuperada de una sesión, una caché o una cola, contiene un `null` como cualquier otro, y `update()` lo escribe: **la clave foránea se borra, sin error**.

Llama a `track()` sobre la copia, antes de cambiarla. Su `save()` solo escribe las columnas que cambiaron:

```php
$copy = clone $invoice;           // o unserialize(...)
$tracker = $db->track($copy);
$copy->total = 1200;
$tracker->save();                 // UPDATE "invoices" SET "total" = ? WHERE "id" = ?
```

Las otras soluciones son volver a cargar la entidad antes del cambio, o no hacer `include()` de la relación: una relación no cargada no está inicializada, algo que una copia conserva, y nunca se escribe.

Para cambiar la relación, dale otra entidad. Para vaciarla, lee la entidad desde una base de datos que muestre la relación, con `unfiltered()` o `allTenants()`, y escribe `null`.

## Ejecutar una consulta

| Método | Devuelve |
|---|---|
| `toList()` | Todos los resultados en una `list`, como entidades o como la proyección |
| `first()` | El primer resultado, o `null`. Ejecuta la consulta con `LIMIT 1`: usa `orderBy()` para elegir cuál |
| `foreach ($query as $result)` | Los resultados uno a uno, leídos por lotes de 1000 |
| `page($size, $cursor)` | Una página, como un `Eyrie\Page`: consulta [Paginar](#paginar) |
| `count()`, `any()` | El número de filas, o si alguna coincide |
| `sum()`, `average()`, `min()`, `max()` | Un valor agregado: consulta [Contar y agregar](#contar-y-agregar) |
| `delete()` | Elimina las filas que coinciden en una sola sentencia, sin cargarlas. Devuelve el número de filas |
| `update(fn(User $u) => ['age' => $u->age + 1])` | Actualiza las filas que coinciden en una sola sentencia. Devuelve el número de filas |
| `softDelete()` | Marca como eliminadas las filas que coinciden: consulta [Soft delete](soft-delete-and-tenants.md#soft-delete) |
| `toSql()` | El SQL y sus parámetros, sin ejecutar la consulta |

`delete()` y `update()` se describen en [Modificar muchas filas a la vez](writes.md#modificar-muchas-filas-a-la-vez). Una consulta que falla en la base de datos lanza una `\PDOException`. [Errores](errors.md) enumera las excepciones de Eyrie.

### Leer muchas filas

`toList()` guarda todos los resultados en memoria. Un `foreach` sobre la consulta los lee por lotes de 1000, con sus relaciones:

```php
foreach ($db->from(User::class)->include(fn(User $u) => $u->orders) as $user) {
    fputcsv($file, [$user->email, count($user->orders)]);
}
```

Cómo llegan las filas a PHP depende de la base de datos:

- **PostgreSQL**, en una transacción: un cursor lee las filas por lotes, y el servidor las calcula a medida que se leen.
- **PostgreSQL**, fuera de una transacción: el cursor se declara `WITH HOLD`, así que el servidor calcula primero el resultado entero y lo conserva hasta que termina el bucle. Ejecuta el bucle en una [transacción](writes.md#transacciones) para evitarlo con un resultado grande.
- **MySQL, MariaDB y SQLite:** las filas se leen del driver una a una, y se agrupan por lotes para las relaciones. El driver de MySQL guarda el resultado entero en memoria: consulta [MySQL y MariaDB](mysql.md#lo-que-difiere-de-postgresql).

### Bloquear filas

`forUpdate()` bloquea las filas hasta el final de la transacción, para que ninguna otra las modifique mientras tanto. Con `skipLocked: true`, las filas que otra transacción ha bloqueado quedan fuera, lo que permite a varios workers compartir una cola:

```php
$db->transaction(function (Database $db) {
    $jobs = $db->from(Job::class)->where(fn(Job $j) => !$j->done)->take(10)->forUpdate(skipLocked: true)->toList();
    // ...
});
```

`forShare()` también bloquea las filas, pero comparte el bloqueo con los demás lectores: pueden seguir leyendo y bloqueando en modo compartido las filas, y solo una modificación o `forUpdate()` espera. Mantiene las filas sin cambios mientras la transacción depende de ellas, como el stock de los productos de un pedido.

- Una consulta con bloqueo que se ejecuta fuera de una transacción (`toList()`, `first()`, `foreach` o `page()`) lanza una `Eyrie\Exception\LogicException`: las filas se desbloquearían inmediatamente.
- `skipLocked: true` y `noWait: true` juntos lanzan una `Eyrie\Exception\LogicException`.
- Solo se bloquean las filas de la entidad consultada, no las filas de las relaciones leídas por `include()`. MariaDB es la excepción: también bloquea las filas de las tablas unidas.
- En SQLite, los bloqueos no tienen ningún efecto, y `skipLocked` o `noWait` lanzan una excepción: consulta [SQLite](sqlite.md#lo-que-difiere-de-postgresql).

Con `noWait: true`, una fila que otra transacción ha bloqueado lanza inmediatamente una `Eyrie\Exception\LockNotAvailableException`, en lugar de esperar. Esta excepción extiende `\PDOException`. PostgreSQL aborta entonces la transacción, MySQL y MariaDB no: ejecuta la consulta en una transacción anidada, cuyo savepoint se revierte, para continuar de la misma forma en todas ellas:

```php
use Eyrie\Database;
use Eyrie\Exception\LockNotAvailableException;

$db->transaction(function (Database $db) use ($id) {
    try {
        $account = $db->transaction(fn(Database $db) => $db->from(Account::class)->where(fn(Account $a) => $a->id === $id)->forUpdate(noWait: true)->first());
    } catch (LockNotAvailableException) {
        // another user is editing this account
    }
    // the transaction goes on
});
```
