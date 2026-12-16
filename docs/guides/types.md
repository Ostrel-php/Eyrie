---
title: Property types
description: "What a property can hold: scalars, enums, dates, JSON and value objects."
---

The type of a property tells how it is stored. Nothing is registered, and no type is named twice.

| Property | Column |
|---|---|
| `int`, `float`, `bool`, `string` | `BIGINT`, `DOUBLE PRECISION`, `BOOLEAN`, `TEXT` |
| backed enum | the type of its values |
| `\DateTimeImmutable`, `\DateTime`, and the classes extending them, such as `CarbonImmutable` | `TIMESTAMPTZ` |
| `array` | `JSONB` |
| a class with `fromString()` and `__toString()`, such as `Uuid` | `TEXT` |
| a class with `#[ValueObject]` | the type given to its factory, or one column for each property ([below](#several-columns)) |

`#[Column(type: '...')]` chooses another column type, such as `uuid` for a `Uuid`. A property with any other type is refused when its entity is first used. With `#[NotMapped]`, a property has no column: it is neither read nor written.

## JSON

An `array` property is encoded and decoded by Eyrie. A change inside the array is seen by `track()`. PostgreSQL does not keep the order of the keys of a `JSONB` column: use `#[Column(type: 'json')]` when it matters. An empty array is saved as `[]`.

To read a key in a closure, declare the operator of PostgreSQL once as a [function](database.md):

```php
final class Json
{
    #[SqlFunction(expression: '{0} ->> {1}')]
    public static function text(array $json, string $key): ?string
    {
        return isset($json[$key]) ? (string) $json[$key] : null;
    }
}

$db->from(Product::class)->where(fn(Product $p) => Json::text($p->options, 'color') === 'red');
```

For many rows, add an index: `#[Index(expression: "(options ->> 'color')")]`.

## Value objects

A class with a static `fromString()` and a `__toString()` needs nothing: it is the case of the `Uuid` and `Ulid` classes of Symfony. For another one, `#[ValueObject]` names the two sides of the conversion:

```php
#[ValueObject(from: 'fromCents', to: 'cents')]
final readonly class Money
{
    private function __construct(private int $cents)
    {
    }

    public static function fromCents(int $cents): self
    {
        return new self($cents);
    }

    public function cents(): int
    {
        return $this->cents;
    }
}
```

`from` is a static method, `__construct`, or a method of another class written `Class::method`. `to` is a method or a property. For the class of a library, the attribute is set on the property:

```php
#[ValueObject(from: 'of')]
#[Column(type: 'NUMERIC(10, 2)')]
public BigDecimal $weight;

#[ValueObject(from: '__construct', to: 'value')]
public Email $contact;

#[ValueObject(to: 'toRfc4122')]
#[Column(type: 'uuid')]
public Ulid $code;
```

A class is stored in the same way everywhere, so that a value used in a closure is converted too:

```php
$db->from(Product::class)->where(fn(Product $p) => $p->price > $limit)->toList();   // $limit is a Money
$db->from(Product::class)->where(fn(Product $p) => $p->id == $uuid)->first();
```

The database compares values, where `===` compares the identity of two objects in PHP: write `==` when the closure must also work in memory.

### Several columns

Without argument, `#[ValueObject]` stores each property of the class in its own column:

```php
#[ValueObject]
final readonly class Price
{
    public function __construct(public int $amount, public Currency $currency)
    {
    }
}

#[Entity(table: 'orders')]
final class Order
{
    public private(set) int $id;

    public function __construct(
        public Price $total,         // total_amount, total_currency
        public Address $billing,     // billing_street, billing_city
        public ?Address $shipping,   // shipping_street, shipping_city
    ) {
    }
}
```

The queries read its properties without a join, and compare, select or update the whole object:

```php
$db->from(Order::class)->where(fn(Order $o) => $o->total->amount > 100 && $o->shipping?->city === 'Paris');
$db->from(Order::class)->where(fn(Order $o) => $o->total == $price);
$db->from(Order::class)->select(fn(Order $o) => $o->total)->toList();   // a list of Price
$db->from(Order::class)->update(fn(Order $o) => ['total' => new Price($o->total->amount * 2, $o->total->currency)]);
```

- **Names:** `#[Column(name: '...')]` inside the value object changes the end of the name of the column. On the property of the entity, it changes the start, and an empty name removes it.
- **Null:** `?Address` is null when the columns of its required properties are. At least one property must be required.
- **Content:** a value object can hold other ones, and no entity: store the code of a country, or keep the relation in the entity.
- **Comparisons:** the whole object is compared with `==` and `!=`. To sort, group or aggregate, name a property: `orderBy(fn(Order $o) => $o->total->amount)`. For a list, write `array_any($prices, fn(Price $p) => $o->total == $p)`.
- **Indexes:** `#[Index]` on the property takes all its columns, and `#[Index('shipping.city')]` on the class takes one of them.
- **New values:** in `update()`, the parameters of the constructor must have the names of the properties.
