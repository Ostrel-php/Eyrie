---
title: Relaciones
description: Mapea las relaciones entre entidades, navega por ellas en las consultas y cárgalas.
source_blob: 7f1312b324c9
---

Eyrie mapea las relaciones many-to-one, one-to-many, one-to-one y many-to-many. Las consultas navegan por ellas con PHP simple, e `include()` las carga.

## Mapear relaciones

```php
use Eyrie\Mapping\Entity;
use Eyrie\Mapping\ReferencedBy;

#[Entity(table: 'orders')]
final class Order
{
    public int $id;
    public int $amount;
    public User $user;
}

#[Entity(table: 'users')]
final class User
{
    public int $id;
    public string $email;
    public ?Country $country;

    /** @var list<Order> */
    #[ReferencedBy(Order::class, 'user')]
    public array $orders;
}
```

- **Many-to-one:** una propiedad tipada con una entidad. Su columna es el nombre de la propiedad en snake case seguido de `_id`: `user_id`, `country_id`. `#[ForeignKey('owner_id')]` define otra columna. Un tipo nullable, como `?Country`, se mapea a una columna que admite `NULL`.
- **One-to-many:** una propiedad `array` con `#[ReferencedBy]`, que indica la entidad de la colección y la propiedad many-to-one de esa entidad que apunta de vuelta.
- **Clave primaria:** la propiedad `id`, o la propiedad marcada con `#[PrimaryKey]`.

Los otros dos tipos de relaciones:

```php
#[Entity(table: 'users')]
final class User
{
    // ...

    #[ReferencedBy(Profile::class, 'user')]
    public ?Profile $profile;

    /** @var list<Tag> */
    #[LinkedBy(Tag::class, table: 'user_tags')]
    public array $tags;
}
```

- **One-to-one:** la entidad que contiene la clave foránea la mapea como una relación many-to-one, aquí `public User $user;` en `Profile`. La otra tiene una propiedad nullable con `#[ReferencedBy]`, que indica esa propiedad.
- **Many-to-many:** una propiedad `array` con `#[LinkedBy]`, que indica la entidad de la colección y la tabla de enlace. Las columnas de esta tabla son los nombres de las clases en snake case seguidos de `_id`: `user_id`, `tag_id`. `column:` y `targetColumn:` definen otras. Una tabla de enlace que contiene algo más que las dos claves se mapea como una entidad.

Una sola clave foránea basta para navegar una relación en ambos sentidos: la propiedad tipada en un lado, `#[ReferencedBy]` en el otro. Dos entidades también pueden tener cada una una clave foránea hacia la otra, con una propiedad tipada en cada una: son entonces dos relaciones independientes, cuya coherencia nada garantiza, y una de ellas debe ser nullable para insertar la primera fila.

### Claves primarias compuestas

`#[PrimaryKey]` en varias propiedades forma una clave compuesta. Una propiedad tipada con una entidad puede ser una de ellas, o la única, lo que conviene a una tabla de enlace con más columnas:

```php
#[Entity(table: 'order_lines')]
final class OrderLine
{
    public function __construct(
        #[PrimaryKey]
        public private(set) Order $order,
        #[PrimaryKey]
        public private(set) Product $product,
        public int $quantity,
    ) {
    }
}

$line = $db->from(OrderLine::class)->first();
echo $line->product->id;   // known without include()
$db->delete($db->reference(OrderLine::class, ['order' => 42, 'product' => 7]));
```

Las relaciones de la clave se cargan como [referencias](writes.md): se conoce su propia clave, e `include()` carga el resto.

Una relación hacia una entidad así tiene una columna por cada una de las de su clave:

```php
#[Entity(table: 'shipments')]
final class Shipment
{
    public private(set) int $id;
    public OrderLine $line;           // line_order_id, line_product_id

    #[ForeignKey(['order' => 'old_order_id', 'product' => 'old_product_id'])]
    public ?OrderLine $replacement;
}
```

`#[ForeignKey]` da otros nombres, por propiedad de la clave. Dos relaciones pueden compartir una columna, como un `tenant_id` que empieza cada clave: se escribe una vez, y se rechazan dos valores diferentes. Una clave almacenada en un tipo especial, como `uuid`, lo declara con `#[Column(type: 'uuid')]`.

## Navegar en las consultas

Una closure sigue una relación hacia una sola entidad con `->` o `?->`. Eyrie añade un `LEFT JOIN` por cada relación de la ruta:

```php
$db->from(Order::class)->where(fn(Order $o) => $o->user->country?->code === 'GB');
```

Varias closures que navegan por la misma relación comparten un único join. `$u->country === null` compara la columna `country_id`.

Una colección se lee con las funciones de array de PHP:

| PHP | Significado | SQL |
|---|---|---|
| `array_any($u->orders, fn(Order $o) => $o->amount > 100)` | Al menos un pedido coincide | `EXISTS (...)` |
| `array_all($u->orders, fn(Order $o) => $o->amount < 100)` | Todos los pedidos coinciden, o no hay ninguno | `NOT EXISTS (...)` |
| `count($u->orders)` | Número de pedidos | `(SELECT COUNT(*) ...)` |

La closure que se pasa a `array_any()` y `array_all()` puede leer las entidades que la rodean:

```php
$db->from(User::class)->where(fn(User $u) => array_any($u->orders, fn(Order $o) => $o->amount > $u->age));
```

Las relaciones también se pueden usar en `orderBy()` y `select()`:

```php
$db->from(User::class)->select(fn(User $u) => ['email' => $u->email, 'orders' => count($u->orders)]);
```

Una relación se compara con una entidad, o con una referencia, por clave primaria:

```php
$db->from(Order::class)->where(fn(Order $o) => $o->user === $user);
$db->from(Order::class)->where(fn(Order $o) => in_array($o->user, $users, true));
```

## Cargar relaciones

Eyrie nunca carga una relación por sí solo. Una relación que no está cargada permanece sin inicializar, incluso con un valor por defecto, y leerla lanza un `Error`: no puede producirse una consulta oculta por entidad (el problema "N+1").

`include()` carga las relaciones junto con las entidades:

```php
// One query: the user and the country are joined
$orders = $db->from(Order::class)->include(fn(Order $o) => $o->user->country)->toList();

// Two queries: the users, then all their orders at once
$users = $db->from(User::class)->include(fn(User $u) => $u->orders)->toList();

// Several relations
$users = $db->from(User::class)->include(fn(User $u) => [$u->orders, $u->country])->toList();
```

Una colección se carga mediante una segunda consulta, `WHERE user_id = ANY(...)`, ordenada por clave primaria, sea cual sea el número de usuarios. Una relación many-to-one ausente vale `null`.

`select()` ignora `include()`, ya que solo lee las columnas que necesita.

Para atravesar una colección, pasa una segunda closure: parte de las entidades alcanzadas por la primera, y así sucesivamente.

```php
// Three queries: the tags, their users, and the orders of these users
$tags = $db->from(Tag::class)->include(fn(Tag $t) => $t->users, fn(User $u) => $u->orders)->toList();
```

Cada colección requiere una consulta más, sea cual sea el número de entidades. Para cargar varias relaciones desde la misma colección, devuelve un array o llama a `include()` varias veces: la colección se carga una sola vez.

Para cargar una parte de una colección, fíltrala con `array_filter()`. La condición puede usar las relaciones de sus entidades, pero no el propietario de la colección:

```php
$users = $db->from(User::class)->include(fn(User $u) => array_filter($u->orders, fn(Order $o) => $o->amount > 100))->toList();
```

## Límites actuales

- Una relación many-to-many no puede enlazar una entidad cuya clave primaria es compuesta, o es a su vez una relación: declara su tabla de enlace como una entidad.
- Una entidad relacionada compartida por varias filas, o por varias colecciones, es un objeto diferente en cada una de ellas.
