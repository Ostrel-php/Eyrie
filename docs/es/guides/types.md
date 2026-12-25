---
title: Tipos de propiedades
description: "Lo que puede contener una propiedad: escalares, enums, fechas, JSON y objetos de valor."
source_blob: 680e22bfe191
---

El tipo de una propiedad indica cómo se almacena. No se registra nada, y ningún tipo se nombra dos veces.

| Propiedad | Columna |
|---|---|
| `int`, `float`, `bool`, `string` | `BIGINT`, `DOUBLE PRECISION`, `BOOLEAN`, `TEXT` |
| backed enum | el tipo de sus valores |
| `\DateTimeImmutable`, `\DateTime`, y las clases que las extienden, como `CarbonImmutable` | `TIMESTAMPTZ` |
| `array` | `JSONB` |
| una clase con `fromString()` y `__toString()`, como `Uuid` | `TEXT` |
| una clase con `#[ValueObject]` | el tipo indicado a su factoría, o una columna por cada propiedad ([más abajo](#varias-columnas)) |

Los tipos de columna de esta tabla son los de PostgreSQL. [MySQL y MariaDB](mysql.md#cambiar-las-tablas) y [SQLite](sqlite.md#cambiar-las-tablas) tienen los suyos.

`#[Column(type: '...')]` elige otro tipo de columna, como `uuid` para un `Uuid`. Una propiedad con cualquier otro tipo lanza una `Eyrie\Exception\MappingException` cuando su entidad se usa por primera vez, con la clase y la propiedad en el mensaje. La [regla de PHPStan y `eyrie:lint`](code-tools.md#phpstan) la señalan antes, allí donde una consulta usa la entidad. Con `#[NotMapped]`, una propiedad no tiene columna: ni se lee ni se escribe.

```php
use Eyrie\Mapping\Column;
use Eyrie\Mapping\Entity;
use Eyrie\Mapping\NotMapped;
use Symfony\Component\Uid\Uuid;

#[Entity(table: 'articles')]
final class Article
{
    public private(set) int $id;

    #[Column(type: 'uuid')]
    public Uuid $reference;

    #[NotMapped]
    public ?string $preview = null;   // computed in PHP, never stored

    public function __construct(public string $title, public array $tags = [])
    {
    }
}
```

## JSON

Los ejemplos de esta sección usan una entidad `Product` con una propiedad `public array $options`.

Una propiedad `array` la codifica y la decodifica Eyrie. Un cambio dentro del array lo ve `track()`. PostgreSQL no conserva el orden de las claves de una columna `JSONB`: usa `#[Column(type: 'json')]` cuando importe. Un array vacío se guarda como `[]`.

Para leer una clave en una closure, declara una vez el operador de PostgreSQL como una [función](database.md#funciones-en-las-closures):

```php
use Eyrie\Mapping\SqlFunction;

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

Para muchas filas, añade un índice en la entidad:

```php
use Eyrie\Mapping\Index;

#[Entity(table: 'products')]
#[Index(expression: "(options ->> 'color')")]
final class Product
{
    // ...
}
```

En MySQL y MariaDB, la expresión se escribe de otra forma: consulta [Lo que difiere de PostgreSQL](mysql.md#lo-que-difiere-de-postgresql).

## Objetos de valor

Una clase con un `fromString()` estático y un `__toString()` no necesita nada: es el caso de las clases `Uuid` y `Ulid` de Symfony. Para cualquier otra, `#[ValueObject]` nombra los dos lados de la conversión:

```php
use Eyrie\Mapping\ValueObject;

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

`from` es un método estático, `__construct`, o un método de otra clase escrito `Class::method`. `to` es un método o una propiedad. Para la clase de una biblioteca, el atributo se pone en la propiedad:

```php
use Brick\Math\BigDecimal;
use Eyrie\Mapping\Column;
use Eyrie\Mapping\ValueObject;
use Symfony\Component\Uid\Ulid;

#[ValueObject(from: 'of')]
#[Column(type: 'NUMERIC(10, 2)')]
public BigDecimal $weight;

#[ValueObject(from: '__construct', to: 'value')]
public Email $contact;

#[ValueObject(to: 'toRfc4122')]
#[Column(type: 'uuid')]
public Ulid $code;
```

Aquí `BigDecimal` viene de `brick/math`, `Ulid` de `symfony/uid`, y `Email` representa cualquier clase cuyo constructor recibe el texto y cuya propiedad `value` lo devuelve.

Una clase se almacena de la misma forma en todas partes, para que un valor usado en una closure también se convierta. Aquí `Product::$price` es un `Money`, y `Product::$id` un `Uuid`:

```php
$db->from(Product::class)->where(fn(Product $p) => $p->price > $limit)->toList();   // $limit is a Money
$db->from(Product::class)->where(fn(Product $p) => $p->id == $uuid)->first();
```

La base de datos compara valores, mientras que `===` compara la identidad de dos objetos en PHP: escribe `==` cuando la closure también deba funcionar en memoria.

### Varias columnas

Sin argumento, `#[ValueObject]` almacena cada propiedad de la clase en su propia columna:

```php
use Eyrie\Mapping\Entity;
use Eyrie\Mapping\ValueObject;

enum Currency: string
{
    case Euro = 'EUR';
    case Dollar = 'USD';
}

#[ValueObject]
final readonly class Price
{
    public function __construct(public int $amount, public Currency $currency)
    {
    }
}

#[ValueObject]
final readonly class Address
{
    public function __construct(public string $street, public string $city)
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

Las consultas leen sus propiedades sin join, y comparan, seleccionan o actualizan el objeto entero:

```php
$db->from(Order::class)->where(fn(Order $o) => $o->total->amount > 100 && $o->shipping?->city === 'Paris');
$db->from(Order::class)->where(fn(Order $o) => $o->total == $price);
$db->from(Order::class)->select(fn(Order $o) => $o->total)->toList();   // a list of Price
$db->from(Order::class)->update(fn(Order $o) => ['total' => new Price($o->total->amount * 2, $o->total->currency)]);
```

- **Nombres:** `#[Column(name: '...')]` dentro del objeto de valor cambia el final del nombre de la columna. En la propiedad de la entidad, cambia el principio, y un nombre vacío lo elimina.
- **Null:** `?Address` es null cuando lo son las columnas de sus propiedades obligatorias. Al menos una propiedad debe ser obligatoria.
- **Contenido:** un objeto de valor puede contener otros, y ninguna entidad: almacena el código de un país, o conserva la relación en la entidad.
- **Comparaciones:** el objeto entero se compara con `==` y `!=`. Para ordenar, agrupar o agregar, nombra una propiedad: `orderBy(fn(Order $o) => $o->total->amount)`. Para una lista, escribe `array_any($prices, fn(Price $p) => $o->total == $p)`.
- **Índices:** `#[Index]` en la propiedad abarca todas sus columnas, y `#[Index('shipping.city')]` en la clase abarca una de ellas.
- **Nuevos valores:** en `update()`, los parámetros del constructor deben tener los nombres de las propiedades.
