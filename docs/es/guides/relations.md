---
title: Relaciones
description: Mapea relaciones entre entidades, navégalas en las consultas y cárgalas.
source_blob: f653966c217a
---

Eyrie mapea relaciones many-to-one, one-to-many, one-to-one y many-to-many. Las consultas las navegan con PHP simple, e `include()` las carga.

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

`Country` es otra entidad, con un `id` y un `code`.

- **Many-to-one:** una propiedad tipada con una entidad. Su columna es el nombre de la propiedad en snake case seguido de `_id`: `user_id`, `country_id`. `#[ForeignKey('owner_id')]` define otra columna. Un tipo nullable, como `?Country`, mapea una columna que acepta `null`.
- **One-to-many:** una propiedad `array` con `#[ReferencedBy]`, que nombra la entidad de la colección y su propiedad many-to-one que apunta de vuelta.
- **Clave primaria:** la propiedad `id`, o la propiedad marcada con `#[PrimaryKey]`. Una entidad sin ninguna de las dos lanza una `Eyrie\Exception\MappingException` (`User has no primary key: add an $id property or mark one with #[PrimaryKey]`).

El mapeo de una clase se lee y se comprueba la primera vez que Eyrie la usa, en una consulta o una escritura: una relación incorrecta lanza una `Eyrie\Exception\MappingException` en ese momento. La [regla de PHPStan](code-tools.md#phpstan) y `eyrie:lint` la señalan antes, allí donde una consulta usa la entidad. Los atributos se describen en la [referencia del mapeo](../api/mapping.md).

Los otros dos tipos de relaciones:

```php
use Eyrie\Mapping\Entity;
use Eyrie\Mapping\LinkedBy;
use Eyrie\Mapping\ReferencedBy;

#[Entity(table: 'profiles')]
final class Profile
{
    public int $id;
    public User $user;
}

#[Entity(table: 'tags')]
final class Tag
{
    public int $id;
    public string $name;

    /** @var list<User> */
    #[LinkedBy(User::class, table: 'user_tags')]
    public array $users;
}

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

- **One-to-one:** la entidad que tiene la clave foránea la mapea como una relación many-to-one, aquí `public User $user;` en `Profile`. La otra tiene una propiedad nullable con `#[ReferencedBy]`, que nombra esa propiedad. La migración generada hace único el índice de la clave foránea, para que un usuario tenga un solo perfil: consulta [Migraciones](migrations.md#describir-las-tablas).
- **Many-to-many:** una propiedad `array` con `#[LinkedBy]`, que nombra la entidad de la colección y la tabla de enlace. Las columnas de esta tabla son los nombres de las clases en snake case seguidos de `_id`: `user_id`, `tag_id`. `column:` y `targetColumn:` definen otras. Una tabla de enlace que contiene algo más que las dos claves se mapea como una entidad. La misma tabla se puede mapear desde ambos lados, como `$users` en `Tag` más arriba.

Una sola clave foránea basta para navegar una relación en ambos sentidos: la propiedad tipada en un lado, `#[ReferencedBy]` en el otro. Dos entidades también pueden tener una clave foránea la una hacia la otra, con una propiedad tipada en cada una: son dos relaciones independientes, que nada mantiene coherentes, y una de ellas debe aceptar `null` para insertar la primera fila.

### Claves primarias compuestas

`#[PrimaryKey]` en varias propiedades crea una clave compuesta. Una propiedad tipada con una entidad puede ser una de ellas, o la única, lo que conviene a una tabla de enlace con más columnas:

```php
use Eyrie\Mapping\Entity;
use Eyrie\Mapping\PrimaryKey;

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

Las relaciones de la clave se cargan como [referencias](writes.md#hacer-referencia-a-una-entidad-sin-cargarla): se conoce su propia clave, e `include()` carga el resto.

Una relación hacia una entidad así tiene una columna por cada una de las de su clave:

```php
use Eyrie\Mapping\Entity;
use Eyrie\Mapping\ForeignKey;

#[Entity(table: 'shipments')]
final class Shipment
{
    public private(set) int $id;
    public OrderLine $line;           // line_order_id, line_product_id

    #[ForeignKey(['order' => 'old_order_id', 'product' => 'old_product_id'])]
    public ?OrderLine $replacement;
}
```

`#[ForeignKey]` da otros nombres, por propiedad de la clave. Dos relaciones pueden compartir una columna, como un `tenant_id` con el que empieza cada clave: se escribe una vez, y dos valores distintos se rechazan. Una clave almacenada en un tipo especial, como `uuid`, lo declara con `#[Column(type: 'uuid')]`.

## Navegar en las consultas

Una closure sigue una relación hacia una entidad con `->` o `?->`. Eyrie añade un `LEFT JOIN` por cada relación de la ruta:

```php
$db->from(Order::class)->where(fn(Order $o) => $o->user->country?->code === 'GB');
```

Varias closures que navegan la misma relación comparten un join. `$u->country === null` compara la columna `country_id`.

`->` y `?->` dan el mismo `LEFT JOIN`. Cuando falta la fila relacionada, sus propiedades son `NULL` en SQL, igual que `?->` da `null` en PHP. Escribe `?->` sobre una relación nullable, como `$u->country?->code`, para que la closure conserve su significado en PHP y el análisis estático la acepte. Las reglas de `null` están en [Reglas de traducción](translation.md#valores-nulos).

Una colección se lee con las funciones de arrays de PHP:

| PHP | Significado | SQL |
|---|---|---|
| `array_any($u->orders, fn(Order $o) => $o->amount > 100)` | Al menos un pedido coincide | `EXISTS (...)` |
| `array_all($u->orders, fn(Order $o) => $o->amount < 100)` | Todos los pedidos coinciden, o no hay ninguno | `NOT EXISTS (...)` |
| `count($u->orders)` | Número de pedidos | `(SELECT COUNT(*) ...)` |

La closure pasada a `array_any()` y `array_all()` puede leer las entidades que la rodean:

```php
$db->from(User::class)->where(fn(User $u) => array_any($u->orders, fn(Order $o) => $o->amount > $u->age));
```

Las relaciones también se pueden usar en `orderBy()` y `select()`:

```php
$db->from(User::class)->select(fn(User $u) => ['email' => $u->email, 'orders' => count($u->orders)]);
```

Una relación se compara con una entidad, o una referencia, por clave primaria:

```php
$db->from(Order::class)->where(fn(Order $o) => $o->user === $user);
$db->from(Order::class)->where(fn(Order $o) => in_array($o->user, $users, true));
```

## Cargar relaciones

Eyrie nunca carga una relación por sí mismo. Una relación que no se ha cargado queda sin inicializar, aunque tenga un valor por defecto o sea nullable. Leerla lanza un `Error` de PHP, `Typed property User::$country must not be accessed before initialization`: no puede producirse una consulta oculta por entidad (el problema "N+1").

`include()` carga relaciones con las entidades:

```php
// One query: the user and the country are joined
$orders = $db->from(Order::class)->include(fn(Order $o) => $o->user->country)->toList();

// Two queries: the users, then all their orders at once
$users = $db->from(User::class)->include(fn(User $u) => $u->orders)->toList();

// Several relations
$users = $db->from(User::class)->include(fn(User $u) => [$u->orders, $u->country])->toList();
```

Una colección se carga con una segunda consulta, `WHERE user_id = ANY(?)` en PostgreSQL y `WHERE user_id IN (...)` en las demás bases de datos, sea cual sea el número de usuarios. Se ordena por clave primaria, salvo que tenga un [orden](#colecciones-ordenadas-e-indexadas). Una relación many-to-one que falta es `null`.

`include()` se ignora con `select()`, que solo lee las columnas que necesita.

Para recorrer una colección, pasa una segunda closure: parte de las entidades alcanzadas por la primera, y así sucesivamente.

```php
// Three queries: the tags, their users, and the orders of these users
$tags = $db->from(Tag::class)->include(fn(Tag $t) => $t->users, fn(User $u) => $u->orders)->toList();
```

Cada colección cuesta una consulta más, sea cual sea el número de entidades. Para cargar varias relaciones desde la misma colección, devuelve un array, o llama a `include()` varias veces: la colección se carga una sola vez.

Para cargar una parte de una colección, fíltrala con `array_filter()`. La condición puede usar las relaciones de sus entidades, y no el propietario de la colección:

```php
$users = $db->from(User::class)->include(fn(User $u) => array_filter($u->orders, fn(Order $o) => $o->amount > 100))->toList();
```

## Colecciones ordenadas e indexadas

`orderBy:` da el orden de una colección, e `indexBy:` sus claves, en `#[ReferencedBy]` y `#[LinkedBy]`:

```php
use Eyrie\Mapping\Entity;
use Eyrie\Mapping\LinkedBy;
use Eyrie\Mapping\ReferencedBy;

#[Entity(table: 'products')]
final class Product
{
    public int $id;

    /** @var list<Picture> */
    #[ReferencedBy(Picture::class, 'product', orderBy: ['position' => \SortDirection::Ascending])]
    public array $pictures;

    /** @var array<string, Translation> por locale */
    #[ReferencedBy(Translation::class, 'product', indexBy: 'locale')]
    public array $translations;

    /** @var array<string, Category> por nombre */
    #[LinkedBy(Category::class, table: 'product_categories', orderBy: ['name' => \SortDirection::Ascending], indexBy: 'name')]
    public array $categories;
}

$product = $db->from(Product::class)->include(fn(Product $p) => [$p->pictures, $p->translations])->first();
$product->translations['fr']->title;
```

- **`orderBy`:** propiedades de la entidad de la colección, cada una con un `\SortDirection`, el enum de PHP 8.6 (disponible en PHP 8.4 y 8.5 mediante `symfony/polyfill-php86`). Una propiedad de un objeto de valor se nombra por su ruta, como `'price.amount'`. Le sigue la clave primaria, para que dos cargas den el mismo orden. Los valores `null` van al final en orden ascendente, como en [`orderBy()`](queries.md#ordenar).
- **`indexBy`:** una propiedad de la entidad de la colección, o la ruta de una dentro de un objeto de valor: un `int`, un `string` o un enum con valor, que no puede ser nula. Sus valores son las claves del array; para un enum, la clave es su valor. Dos entidades de una colección con la misma clave lanzan una `Eyrie\Exception\LogicException`: añade un `#[Unique]` sobre la propiedad y la clave foránea, para que la base de datos las rechace antes.

Los dos se aplican a las colecciones cargadas por `include()`, también con `array_filter()`. Una propiedad desconocida, una relación o una clave que puede ser nula lanza una `Eyrie\Exception\MappingException` cuando una consulta incluye la colección, y la señalan antes la [regla de PHPStan, `eyrie:lint`](code-tools.md#phpstan) y `eyrie:schema:check`. En una consulta, `array_any()`, `array_all()` y `count()` leen una colección indexada como cualquier otra.

## Límites actuales

- Una relación many-to-many no puede enlazar una entidad cuya clave primaria es compuesta, o es en sí misma una relación: mapea su tabla de enlace con una entidad.
- Una entidad relacionada compartida por varias filas, o por varias colecciones, es un objeto distinto en cada una de ellas.
