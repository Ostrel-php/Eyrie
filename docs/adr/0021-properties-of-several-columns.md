# ADR 0021: Properties of several columns, and insertion order

- **Status:** Accepted
- **Date:** 2026-12-16
- **Version:** 0.9.0

## Context

A property is stored in one column. Two limits come from it:

- A value object holds in one column ([ADR 0018](0018-property-types-and-references.md)). An amount and its currency, or an address, must be flattened into the entity by hand, or kept in a JSON column that the queries read badly.
- No relation can refer to an entity with a composite primary key ([ADR 0009](0009-relations.md)): its foreign key needs several columns.

Both need the same change of the mapping, so they are made together.

Apart from it, `insert()` follows the order of its arguments ([ADR 0010](0010-writes.md)): giving an order before its new customer fails, although Eyrie knows that one refers to the other.

## Decision

### A value object of several columns

`#[ValueObject]` without argument stores each property of the class in its own column:

```php
#[ValueObject]
final readonly class Money
{
    public function __construct(public int $amount, public Currency $currency) {}
}

#[Entity(table: 'orders')]
final class Order
{
    public private(set) int $id;

    public function __construct(
        public Money $total,          // total_amount BIGINT, total_currency TEXT
        public Address $billing,      // billing_street, billing_city
        public ?Address $shipping,    // shipping_street, shipping_city, which can be null
    ) {}
}
```

1. **The same attribute** as for a single column: `from` and `to` say how to convert the object to one value, and without them there is nothing to convert, only properties to store. No second name has to be learnt.
2. **Columns:** the name of the property, then the one of the property of the value object. `#[Column]` inside the value object changes the second part, the type or the default value. On the property of the entity, its name replaces the first part, and an empty name removes it.
3. **Content:** everything that a property of one column can hold, and other value objects (`price_net_amount`). A relation, a `#[Generated]` property, a `#[Version]` or a part of the primary key is refused when the entity is mapped.
4. **Null:** the columns of a nullable value object can all be null. The object is null when its required columns are. At least one property must be required, otherwise a null object and an empty one could not be told apart: the entity is refused. A row where only some of the required columns are null is an error, with the name of the property.
5. **Reading** creates the object without its constructor, as for an entity: its values were checked when they were written.
6. `track()` writes the changed columns only, whether the object was replaced or changed.

### In the queries

| PHP | SQL |
|---|---|
| `$o->total->amount > 100` | `total_amount > 100`, without a join |
| `$o->shipping?->city` | `shipping_city` |
| `$o->total == $money` | `(total_amount = ? AND total_currency = ?)` |
| `$o->shipping === null` | `shipping_street IS NULL` |
| `select(fn(Order $o) => $o->total)` | both columns, returned as a `Money` |
| `update(fn(Order $o) => ['total' => $money])` | both columns |
| `update(fn(Order $o) => ['total' => new Money($o->total->amount * 2, $o->total->currency)])` | both columns, computed by the database |

`==` compares two objects property by property in PHP, which is what the SQL does. The last line needs a constructor whose parameters have the names of the properties.

`<`, `>`, `orderBy()` and the key of `groupBy()` on the whole object are refused: the order of two amounts in different currencies has no meaning. The closure names a property instead.

`#[Index]` and `#[Unique]` on the property take its columns in order, and a path on the class: `#[Index('shipping.city')]`. `wherePath('total.amount', ...)` and the filters of Ostrel use the same path.

### A relation to a composite key

```php
#[Entity(table: 'order_lines')]
final class OrderLine
{
    public function __construct(
        #[PrimaryKey] public private(set) Order $order,
        #[PrimaryKey] public private(set) Product $product,
        public int $quantity,
    ) {}
}

#[Entity(table: 'shipments')]
final class Shipment
{
    public private(set) int $id;
    public OrderLine $line;           // line_order_id, line_product_id
}
```

1. **Columns:** the name of the property, then the columns of the key. `#[ForeignKey(['order' => 'order_id', 'product' => 'product_id'])]` gives other names, by property of the key.
2. **A column can be shared** by two properties, as `tenant_id` when every key starts with the tenant. It is written once, and two different values are an error. A relation is then null when one of the columns that it does not share is null, which is how PostgreSQL reads such a foreign key.
3. **In the queries:**

| PHP | SQL |
|---|---|
| `$s->line === $line` | `(line_order_id = ? AND line_product_id = ?)` |
| `$s->line->order->id` | `line_order_id`, without a join |
| `$s->line->quantity` | a `LEFT JOIN` on both columns |
| `in_array($s->line, $lines, true)`, and the loading of `include()` | `(line_order_id, line_product_id) IN (SELECT * FROM unnest(?::BIGINT[], ?::BIGINT[]))` |

4. **Migrations:** a `FOREIGN KEY` of several columns, and an index on them.

The arrays have the type of the key: a special one, such as `uuid`, must be declared with `#[Column]`. The last form was checked on PostgreSQL 18: 1,000 keys among one million rows are read through the index in 13 ms. A condition for each key, joined with `OR`, takes 15 ms and 4 ms more to plan, and its statement changes with the number of keys.

### `insert()` sorts what it is given

```php
$db->insert($line, $order, $customer);    // the customer, the order, then the line
$db->insert($order, ...$order->lines);
```

1. An entity is inserted after the ones it refers to, among the arguments. The others keep their order in their class.
2. The entities of a class that do not depend on each other share a statement, even when they are not consecutive: two orders given each with its lines take two statements instead of four.
3. Two new entities that refer to each other cannot be sorted: an exception names them when the database must give their primary keys. One of them is then inserted with a null relation, and updated. With keys that are already known, such as UUIDs, they are inserted as given, and the constraint of the database decides.
4. `delete()` sorts in the other direction. The relations of an entity that was read are not loaded: the order comes from the ones that the classes declare, and from the entities only when two classes refer to each other.

**No cascade.** An entity that is not an argument is never written, even when an argument refers to it: the statements stay visible in the code ([ADR 0010](0010-writes.md)). The exception on a related entity without a primary key already names the problem.

## Consequences

- **Breaking:** `#[ValueObject]` without argument stored a class with `fromString()` and `__toString()` in one column. It was not documented, as such a class needs no attribute: remove it.
- **Breaking:** the ids given by `insert()` follow the new order.
- `#[ForeignKey]` accepts an array, and the meaning of `#[ValueObject]` enters the public API ([ADR 0014](0014-public-api-and-compatibility.md)).
- The fields of a value object are ordinary fields named by their path, such as `total.amount`, and a relation gives its columns by path in the key. A property of one column stays as fast: the benchmark gives the same times before and after.
- Moving existing columns into a value object needs no migration when the names match, which `#[Column(name: '')]` allows.

Not covered:

- A relation inside a value object, such as the country of an address: store its code, or keep the relation in the entity.
- `in_array()` with value objects of several columns: `array_any($prices, fn(Money $m) => $p->price == $m)` does it.
- A many-to-many relation to an entity with a composite key: its link table is an entity.
- PostgreSQL arrays.
