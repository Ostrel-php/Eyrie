---
title: Documentos de MongoDB
description: "Guarda clases como documentos de MongoDB y consúltalas con las mismas closures que las entidades: objetos embebidos, listas, referencias, índices."
source_blob: 08a1f56a68ad
---

Eyrie también guarda clases en MongoDB: los objetos embebidos y las listas se conservan en un solo documento, y se consultan con las closures que ya conoces de las entidades.

:::caution[Experimental]
El mapper de documentos apareció en Eyrie 1.3. Su API puede cambiar en una versión menor, a diferencia del resto de Eyrie. El changelog recoge cada cambio.
:::

Necesita MongoDB 8.0 o posterior y la [extensión `mongodb`][extension] de PHP. La biblioteca `mongodb/mongodb` no es necesaria.

## Conectarse

```php
use Eyrie\Document\DocumentStore;
use MongoDB\Driver\Manager;

$store = new DocumentStore(
    new Manager('mongodb://localhost:27017/?replicaSet=rs0'),
    database: 'shop',
    cacheDir: __DIR__.'/var/eyrie',
);
```

- Un `DocumentStore` es para los documentos lo que un `Database` es para las entidades. Una aplicación puede tener ambos, con el mismo `cacheDir`.
- En producción, pasa `autoReload: false`, como para un [`Database`](configuration.md#el-objeto-database).
- Una aplicación que usa `mongodb/mongodb` da su conexión: `$client->getManager()`.
- **Las transacciones necesitan un replica set,** aunque sea de un solo servidor (`mongod --replSet rs0`): MongoDB solo las ofrece ahí. Escribir varios documentos en una llamada usa una. MongoDB Atlas siempre tiene un replica set.

En un framework, el store es un servicio: consulta [Symfony](symfony.md#documentos-de-mongodb) y [Laravel](laravel.md#documentos-de-mongodb).

## Describir los documentos

Los ejemplos de esta página usan estas clases:

```php
use Eyrie\Document\Mapping\Document;
use Eyrie\Document\Mapping\ListOf;
use Eyrie\Document\Mapping\StoredAs;
use Eyrie\Mapping\Index;
use Eyrie\Mapping\ReferencedBy;
use Eyrie\Mapping\Unique;
use Eyrie\Mapping\ValueObject;
use MongoDB\BSON\ObjectId;

#[Document(collection: 'customers')]
final class Customer
{
    public private(set) ObjectId $id;                // _id, lo da insert()

    /** @var list<Order> */
    #[ReferencedBy(Order::class, 'customer')]
    public private(set) array $orders;               // no se guarda: lo carga include()

    public function __construct(
        #[Unique]
        public string $email,
        public string $country,
    ) {
    }
}

#[ValueObject]
final readonly class Address
{
    public function __construct(public string $city, public string $country)
    {
    }
}

#[ValueObject]
final readonly class Line
{
    public function __construct(public string $sku, public int $quantity, public int $price)
    {
    }
}

#[Document(collection: 'orders')]
#[Index('createdAt', 'id')]
final class Order
{
    public private(set) ObjectId $id;

    /**
     * @param list<Line>   $lines
     * @param list<string> $tags
     */
    public function __construct(
        #[Index]
        public Customer $customer,                   // otro documento: se guarda su clave
        public Address $shipping,                    // embebido
        #[ListOf(Line::class)]
        public array $lines,                         // una lista de objetos embebidos
        #[ListOf('string')]
        public array $tags = [],
        public int $total = 0,
        public ?string $note = null,
        #[StoredAs('created')]
        public DateTimeImmutable $createdAt = new DateTimeImmutable(),
    ) {
    }
}
```

El tipo de una propiedad indica lo que se guarda:

| Propiedad | Se guarda como |
|---|---|
| `int`, `float`, `string`, `bool`, `ObjectId`, enum con valor, fecha | un valor |
| una clase con `#[ValueObject]` | un objeto embebido, o un solo valor cuando el atributo tiene `from:` y `to:` |
| una clase con `#[Document]` | la clave del documento |
| `array` con `#[ListOf]` | una lista, cuyos elementos siguen las mismas reglas |
| `array` sin `#[ListOf]` | datos libres: se guardan tal cual, y las consultas no miran dentro |

- **La clave** es la propiedad `$id`, o la que lleva `#[PrimaryKey]`. Un `ObjectId` lo da `insert()`. Cualquier otro tipo, como `int` o un `Uuid`, lo das tú.
- **Un campo tiene el nombre de su propiedad.** `#[StoredAs]` le da otro.
- **`null` no se escribe,** y un campo ausente se lee como `null`. Un campo ausente para una propiedad que no puede ser `null` lanza una `MappingException` que nombra el documento: deja que la propiedad acepte `null` hasta que un [`update()`](#escribir) haya rellenado los documentos antiguos.
- **Las fechas** se guardan en UTC, con milisegundos: MongoDB no conserva los microsegundos.
- `#[Version]`, `#[NotMapped]`, [`#[Tenant]` y `#[SoftDelete]`](#tenants-soft-delete-y-filtros) significan lo mismo que en una entidad. Los atributos propios de SQL, como `#[Column]` o `#[ForeignKey]`, se rechazan.

## Escribir

```php
$ada = new Customer('ada@example.com', 'FR');
$order = new Order($ada, new Address('Paris', 'FR'), [new Line('LAMP', 2, 3000), new Line('CABLE', 1, 500)], ['new'], 6500);
$store->insert($ada, $order);             // los dos, o ninguno

$order->note = 'Fragile';
$store->update($order);                   // escribe todas las propiedades

$tracker = $store->track($order);
$order->total = 7000;
$tracker->save();                         // escribe solo el total

$store->upsert(fn(Customer $c) => $c->email, new Customer('ada@example.com', 'BE'));
```

`update()` nunca reemplaza un documento: los campos que la clase no conoce se conservan. Un objeto embebido se escribe entero.

Sin cargar los documentos, `update()` y `delete()` de una consulta cambian todos los que coinciden con un solo comando:

```php
$store->from(Order::class)
    ->where(fn(Order $o) => $o->total > 5000)
    ->update(fn(Order $o) => ['total' => $o->total - 500]);
```

### Cambiar una lista

Dos peticiones que cargan el mismo documento, añaden un elemento a su lista y lo guardan pierden uno de los elementos: la segunda escribe la lista tal como la leyó. `update()` deja que el servidor cambie la lista, y los dos elementos están ahí:

```php
$orders = $store->from(Order::class)->where(fn(Order $o) => $o->customer === $ada);

$orders->update(fn(Order $o) => ['tags' => [...$o->tags, 'gift']]);
$orders->update(fn(Order $o) => ['tags' => array_values(array_filter($o->tags, fn(string $t) => $t !== 'new'))]);
```

Úsalo para una lista que cambian varias peticiones. Si no, un `#[Version]` en el documento hace que la segunda petición lance una `StaleEntityException`.

### Transacciones

```php
$store->transaction(function (DocumentStore $store) use ($order): void {
    $store->delete($order);
    $store->from(Customer::class)->where(fn(Customer $c) => $c->country === 'BE')->update(fn(Customer $c) => ['country' => 'FR']);
});
```

- Cuando la closure lanza una excepción, todo se cancela. MongoDB no tiene savepoints: un error en una transacción anidada también cancela la exterior.
- Dos transacciones que cambian el mismo documento no se esperan: la segunda lanza una `Eyrie\Exception\WriteConflictException`. Ejecútala de nuevo desde el principio, con los documentos cargados otra vez.

## Consultar

Los operadores son los de una consulta sobre entidades: `where()`, `orderBy()`, `select()`, `groupBy()`, `take()`, `page()`, `count()`, los agregados. Consulta [Escribir consultas](queries.md).

```php
$store->insert(
    $alan = new Customer('alan@example.com', 'UK'),
    new Order($alan, new Address('London', 'UK'), [new Line('LAMP', 4, 3000), new Line('DESK', 1, 20000)], ['gift'], 32000),
    new Order($alan, new Address('Lyon', 'FR'), [new Line('CABLE', 8, 500)], total: 4000),
);

$found = $store->from(Order::class)
    ->where(fn(Order $o) => $o->shipping->country === 'FR')
    ->where(fn(Order $o) => array_any($o->lines, fn(Line $l) => $l->sku === 'CABLE' && $l->quantity > 3))
    ->orderByDescending(fn(Order $o) => $o->createdAt)
    ->toList();

$summaries = $store->from(Order::class)
    ->select(fn(Order $o) => ['city' => $o->shipping->city, 'lines' => count($o->lines), 'gift' => in_array('gift', $o->tags, true)])
    ->toList();
```

Una lista se lee con `array_any()`, `array_all()`, `in_array()`, `count()`, y se calcula con `array_filter()`, `array_map()` y `array_sum()`:

```php
$totals = $store->from(Order::class)
    ->select(fn(Order $o) => array_sum(array_map(fn(Line $l) => $l->price * $l->quantity, $o->lines)))
    ->toList();
```

`toCommand()` da el comando sin ejecutarlo, como hace `toSql()`. Un valor siempre se compara como un valor: un formulario que envía `['$ne' => '']` no puede cambiar la consulta.

### Los elementos de una lista

`elements()` consulta los propios elementos, en lugar de los documentos que los contienen. Las closures que siguen pueden recibir el documento como segundo parámetro:

```php
$lamps = $store->from(Order::class)
    ->elements(fn(Order $o) => $o->lines)
    ->where(fn(Line $l, Order $o) => $l->sku === 'LAMP' && $o->total > 10000)
    ->select(fn(Line $l, Order $o) => ['city' => $o->shipping->city, 'quantity' => $l->quantity])
    ->toList();

$best = $store->from(Order::class)
    ->elements(fn(Order $o) => $o->lines)
    ->groupBy(
        fn(Line $l) => $l->sku,
        fn(string $sku, array $lines) => ['sku' => $sku, 'sold' => array_sum(array_column($lines, 'quantity'))],
    )
    ->orderByDescending(fn(array $group) => $group['sold'])
    ->take(10)
    ->toList();
```

### Lo que difiere de las entidades

| | Entidades | Documentos |
|---|---|---|
| Orden de `null` | al final | al principio, como en los índices de MongoDB |
| `mb_strtolower()` | en cualquier lugar | solo comparado con un texto, o en `str_contains()`, `str_starts_with()` y `str_ends_with()`: MongoDB solo cambia mayúsculas y minúsculas de las letras ASCII |
| Una propiedad de otro objeto | con un join | rechazada para otro documento: consulta [más abajo](#referencias) |
| Lo que no tiene closure | `fromSql()` | `fromPipeline()` |
| `forUpdate()`, `link()`, `call()`, `#[Check]`, `#[Trigger]` | sí | no |

Se aplican las demás [reglas de traducción](translation.md), incluidos los [valores nulos](translation.md#valores-nulos). Una closure que no se puede traducir lanza una excepción, y la [regla de PHPStan](code-tools.md#phpstan) la señala.

## Referencias

Un documento hace referencia a otro por su clave. `include()` lo carga, con una consulta más por cada referencia, sea cual sea el número de documentos:

```php
$withCustomers = $store->from(Order::class)
    ->include(fn(Order $o) => $o->customer)
    ->toList();

$customers = $store->from(Customer::class)
    ->include(fn(Customer $c) => array_filter($c->orders, fn(Order $o) => $o->total > 10000))
    ->toList();
```

Una referencia que no se incluye solo contiene su clave: leer otra propiedad lanza una excepción. `$store->reference(Customer::class, $id)` crea una sin consulta.

Una condición lee la clave de una referencia (`$o->customer->id`, `$o->customer === $ada`), y nada más: MongoDB uniría todos los documentos antes de filtrarlos. Consulta primero la otra colección, cuyas claves se envían después:

```php
$french = $store->from(Customer::class)->where(fn(Customer $c) => $c->country === 'FR');

$theirOrders = $store->from(Order::class)
    ->where(fn(Order $o) => in_array($o->customer, $french->toList(), true))
    ->toList();
```

Cuando la mayoría de las consultas lo necesita, embebe el valor en el documento o usa las entidades. MongoDB no tiene claves foráneas: una referencia a un documento eliminado se carga como `null`, o lanza una excepción cuando la propiedad no puede ser `null`.

## Índices

No hay migraciones. `#[Index]` y `#[Unique]` describen los índices, en una propiedad, o en la clase para varias propiedades. Pueden atravesar los objetos embebidos y las listas: `#[Index('lines.sku')]`. Dos comandos los comparan con la base de datos:

| Comando | Qué hace |
|---|---|
| `eyrie:indexes:check` | Lista los índices que faltan o son diferentes, y falla cuando hay alguno: ejecútalo en la CI. Los que ningún documento declara, como un índice de texto, se listan sin que falle. |
| `eyrie:indexes:create` | Crea los que faltan: ejecútalo en el despliegue. |

Eyrie nunca elimina ni reemplaza un índice: el comando muestra lo que hay que ejecutar. Un índice único en una propiedad que puede ser `null` deja fuera los documentos sin valor, de modo que varios pueden no tenerlo.

Sin framework, devuélvelos desde [`eyrie.php`](migrations.md#sin-framework), solos o en un array con las migraciones, y ejecuta `vendor/bin/eyrie indexes:check`:

```php
use Eyrie\Document\Indexes;

return new Indexes($store, [__DIR__.'/src']);
```

- **`page()`** necesita un índice en las propiedades de la ordenación seguidas de la clave, como `#[Index('createdAt', 'id')]` más arriba: la última página es entonces tan rápida como la primera.
- **Un índice de una lista** también sirve para `array_any()`, `in_array()` y `elements()`.
- **Una condición calculada no puede usar un índice,** como `$o->total * 2 > 100`, ni tampoco la comparación de dos campos. En una condición que tiene ambas, la parte simple sí lo usa.

## Tenants, soft delete y filtros

`#[Tenant]`, `#[SoftDelete]` y los filtros funcionan [como en las entidades](soft-delete-and-tenants.md), con los mismos métodos: `forTenant()`, `allTenants()`, `softDelete()`, `restore()`, `withDeleted()`, `filtered()`. Una diferencia: el índice de un `#[Unique]` no tiene `where:`, y también contiene los documentos eliminados.

## Etapas de una agregación

`fromPipeline()` parte de las etapas de una [agregación][aggregation], para lo que no tiene closure, como una búsqueda o un grafo. Todos los operadores se aplican a los documentos que devuelven:

```php
$sample = $store->fromPipeline(Order::class, [['$sample' => ['size' => 100]]])
    ->where(fn(Order $o) => $o->total > 1000)
    ->toList();
```

Nunca escribas un valor recibido de una petición como clave de una etapa: MongoDB lo ejecutaría como un operador. En un valor, envuélvelo: `['$literal' => $value]`.

## Precalentar la caché

Las closures se traducen una sola vez, como las de las entidades. `cache:warmup` (Symfony) y `eyrie:warm` (Laravel) traducen ambas. Sin framework, llama a `$store->warm([__DIR__.'/src'])` en el despliegue: consulta [Caché y runtimes](runtimes.md#sin-framework).

## Lo que no está disponible

Los joins (`$lookup`), `Decimal128`, la validación por el servidor, los change streams, los campos cifrados y los índices de texto, vectoriales, geográficos y con caducidad. Las bases de datos que imitan a MongoDB, como Amazon DocumentDB, no se prueban.

Consulta la [referencia de la API](../api/documents.md), y el [ADR 0025][adr-0025] para las medidas que justifican estas decisiones.

[extension]: https://www.php.net/manual/en/mongodb.installation.php
[aggregation]: https://www.mongodb.com/docs/manual/aggregation/
[adr-0025]: https://github.com/Ostrel-php/Eyrie/blob/main/docs/adr/0025-document-mapper.md
