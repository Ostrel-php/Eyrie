---
title: Relations
description: Map relations between entities, navigate them in queries and load them.
---

Eyrie maps many-to-one, one-to-many, one-to-one and many-to-many relations. Queries navigate them with plain PHP, and `include()` loads them.

## Mapping relations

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

`Country` is another entity, with an `id` and a `code`.

- **Many-to-one:** a property typed with an entity. Its column is the property name in snake case followed by `_id`: `user_id`, `country_id`. `#[ForeignKey('owner_id')]` sets another column. A nullable type, such as `?Country`, maps a nullable column.
- **One-to-many:** an `array` property with `#[ReferencedBy]`, which names the entity of the collection and its many-to-one property pointing back.
- **Primary key:** the `id` property, or the property marked with `#[PrimaryKey]`. An entity with neither throws an `Eyrie\Exception\MappingException` (`User has no primary key: add an $id property or mark one with #[PrimaryKey]`).

The mapping of a class is read and checked the first time Eyrie uses it, in a query or a write: a wrong relation throws an `Eyrie\Exception\MappingException` at that moment. The [PHPStan rule](code-tools.md#phpstan) and `eyrie:lint` report it earlier, where a query uses the entity. The attributes are described in the [mapping reference](../api/mapping.md).

The two other kinds of relations:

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

- **One-to-one:** the entity holding the foreign key maps it as a many-to-one relation, here `public User $user;` in `Profile`. The other one has a nullable property with `#[ReferencedBy]`, which names that property. The generated migration makes the index of the foreign key unique, so that a user has a single profile: see [Migrations](migrations.md#describing-the-tables).
- **Many-to-many:** an `array` property with `#[LinkedBy]`, which names the entity of the collection and the link table. The columns of this table are the class names in snake case followed by `_id`: `user_id`, `tag_id`. `column:` and `targetColumn:` set other ones. A link table holding more than the two keys is mapped as an entity. The same table can be mapped from both sides, as `$users` in `Tag` above.

One foreign key is enough to navigate a relation in both directions: the typed property on one side, `#[ReferencedBy]` on the other. Two entities can also hold a foreign key to each other, with a typed property in each: these are two independent relations, which nothing keeps consistent, and one of them must be nullable to insert the first row.

### Composite primary keys

`#[PrimaryKey]` on several properties makes a composite key. A property typed with an entity can be one of them, or the only one, which suits a link table with more columns:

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

The relations of the key are loaded as [references](writes.md#referring-to-an-entity-without-loading-it): their own key is known, and `include()` loads the rest.

A relation to such an entity has a column for each one of its key:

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

`#[ForeignKey]` gives other names, by property of the key. Two relations can share a column, such as a `tenant_id` that starts every key: it is written once, and two different values are refused. A key stored in a special type, such as `uuid`, declares it with `#[Column(type: 'uuid')]`.

## Navigating in queries

A closure follows a relation to one entity with `->` or `?->`. Eyrie adds a `LEFT JOIN` for each relation of the path:

```php
$db->from(Order::class)->where(fn(Order $o) => $o->user->country?->code === 'GB');
```

Several closures navigating the same relation share one join. `$u->country === null` compares the column `country_id`.

`->` and `?->` give the same `LEFT JOIN`. When the related row is missing, its properties are `NULL` in SQL, as `?->` gives `null` in PHP. Write `?->` on a nullable relation, such as `$u->country?->code`, so that the closure keeps its meaning in PHP and static analysis accepts it. The rules of `null` are in [Translation rules](translation.md#null-values).

A collection is read with the array functions of PHP:

| PHP | Meaning | SQL |
|---|---|---|
| `array_any($u->orders, fn(Order $o) => $o->amount > 100)` | At least one order matches | `EXISTS (...)` |
| `array_all($u->orders, fn(Order $o) => $o->amount < 100)` | Every order matches, or there is none | `NOT EXISTS (...)` |
| `count($u->orders)` | Number of orders | `(SELECT COUNT(*) ...)` |

The closure given to `array_any()` and `array_all()` can read the entities around it:

```php
$db->from(User::class)->where(fn(User $u) => array_any($u->orders, fn(Order $o) => $o->amount > $u->age));
```

Relations can be used in `orderBy()` and `select()` too:

```php
$db->from(User::class)->select(fn(User $u) => ['email' => $u->email, 'orders' => count($u->orders)]);
```

A relation is compared with an entity, or a reference, by primary key:

```php
$db->from(Order::class)->where(fn(Order $o) => $o->user === $user);
$db->from(Order::class)->where(fn(Order $o) => in_array($o->user, $users, true));
```

## Loading relations

Eyrie never loads a relation by itself. A relation that is not loaded stays uninitialized, even when it has a default value or is nullable. Reading it throws an `Error` of PHP, `Typed property User::$country must not be accessed before initialization`: a hidden query per entity (the "N+1" problem) cannot happen.

`include()` loads relations with the entities:

```php
// One query: the user and the country are joined
$orders = $db->from(Order::class)->include(fn(Order $o) => $o->user->country)->toList();

// Two queries: the users, then all their orders at once
$users = $db->from(User::class)->include(fn(User $u) => $u->orders)->toList();

// Several relations
$users = $db->from(User::class)->include(fn(User $u) => [$u->orders, $u->country])->toList();
```

A collection is loaded by a second query, `WHERE user_id = ANY(?)` on PostgreSQL and `WHERE user_id IN (...)` on the other databases, whatever the number of users. It is ordered by primary key, unless it has an [order](#ordered-and-indexed-collections). A missing many-to-one relation is `null`.

`include()` is ignored by `select()`, which only reads the columns it needs.

To go through a collection, give a second closure: it starts from the entities reached by the first one, and so on.

```php
// Three queries: the tags, their users, and the orders of these users
$tags = $db->from(Tag::class)->include(fn(Tag $t) => $t->users, fn(User $u) => $u->orders)->toList();
```

Each collection takes one more query, whatever the number of entities. To load several relations from the same collection, return an array, or call `include()` several times: the collection is loaded once.

To load a part of a collection, filter it with `array_filter()`. The condition can use the relations of its entities, and not the owner of the collection:

```php
$users = $db->from(User::class)->include(fn(User $u) => array_filter($u->orders, fn(Order $o) => $o->amount > 100))->toList();
```

## Ordered and indexed collections

`orderBy:` gives the order of a collection, and `indexBy:` its keys, on `#[ReferencedBy]` and `#[LinkedBy]`:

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

    /** @var array<string, Translation> by locale */
    #[ReferencedBy(Translation::class, 'product', indexBy: 'locale')]
    public array $translations;

    /** @var array<string, Category> by name */
    #[LinkedBy(Category::class, table: 'product_categories', orderBy: ['name' => \SortDirection::Ascending], indexBy: 'name')]
    public array $categories;
}

$product = $db->from(Product::class)->include(fn(Product $p) => [$p->pictures, $p->translations])->first();
$product->translations['fr']->title;
```

- **`orderBy`:** properties of the entity of the collection, each with a `\SortDirection`, the enum of PHP 8.6 (available on PHP 8.4 and 8.5 through `symfony/polyfill-php86`). A property of a value object is named by its path, such as `'price.amount'`. The primary key follows, so that two loads give the same order. `null` values come last in ascending order, as in [`orderBy()`](queries.md#sorting).
- **`indexBy`:** a property of the entity of the collection, or the path of one in a value object: an `int`, a `string` or a backed enum, which cannot be null. Its values are the keys of the array; the value of an enum is the key. Two entities of one collection with the same key throw an `Eyrie\Exception\LogicException`: add a `#[Unique]` on the property and the foreign key, so that the database refuses them first.

Both apply to the collections loaded by `include()`, also with `array_filter()`. An unknown property, a relation, or a key that can be null throws an `Eyrie\Exception\MappingException` when a query includes the collection, and is reported before by the [PHPStan rule, `eyrie:lint`](code-tools.md#phpstan) and `eyrie:schema:check`. In a query, `array_any()`, `array_all()` and `count()` read an indexed collection as any other.

## Current limits

- A many-to-many relation cannot link an entity whose primary key is composite, or is itself a relation: map its link table with an entity.
- A related entity shared by several rows, or by several collections, is a different object in each of them.
