---
title: Tipos de las propiedades
description: "Lo que puede contener una propiedad: escalares, enums, fechas, JSON y objetos de valor."
source_blob: 2aa7061be07b
---

El tipo de una propiedad indica cómo se almacena. No hay nada que registrar, y ningún tipo se nombra dos veces.

| Propiedad | Columna |
|---|---|
| `int`, `float`, `bool`, `string` | `BIGINT`, `DOUBLE PRECISION`, `BOOLEAN`, `TEXT` |
| enum con valores (backed enum) | el tipo de sus valores |
| `\DateTimeImmutable`, `\DateTime`, y las clases que las extienden, como `CarbonImmutable` | `TIMESTAMPTZ` |
| `array` | `JSONB` |
| una clase con `fromString()` y `__toString()`, como `Uuid` | `TEXT` |
| una clase con `#[ValueObject]` | el tipo que recibe su fábrica, o una columna por propiedad ([más abajo](#varias-columnas)) |

`#[Column(type: '...')]` elige otro tipo de columna, como `uuid` para un `Uuid`. Una propiedad de cualquier otro tipo se rechaza la primera vez que se usa su entidad. Con `#[NotMapped]`, una propiedad no tiene columna: no se lee ni se escribe.

## JSON

Eyrie codifica y decodifica una propiedad `array`. `track()` detecta un cambio dentro del array. PostgreSQL no conserva el orden de las claves de una columna `JSONB`: usa `#[Column(type: 'json')]` cuando importe. Un array vacío se guarda como `[]`.

Para leer una clave en una closure, declara una vez el operador de PostgreSQL como una [función](database.md):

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

Para muchas filas, añade un índice: `#[Index(expression: "(options ->> 'color')")]`.

## Objetos de valor

Una clase con un método estático `fromString()` y un `__toString()` no necesita nada: es el caso de las clases `Uuid` y `Ulid` de Symfony. Para otra, `#[ValueObject]` nombra los dos sentidos de la conversión:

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

`from` es un método estático, `__construct`, o un método de otra clase escrito `Class::method`. `to` es un método o una propiedad. Para la clase de una biblioteca, el atributo se coloca en la propiedad:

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

Una clase se almacena igual en todas partes, de modo que también se convierte un valor usado en una closure:

```php
$db->from(Product::class)->where(fn(Product $p) => $p->price > $limit)->toList();   // $limit is a Money
$db->from(Product::class)->where(fn(Product $p) => $p->id == $uuid)->first();
```

La base de datos compara valores, mientras que en PHP `===` compara la identidad de dos objetos: escribe `==` cuando la closure también deba funcionar en memoria.

### Varias columnas

Sin argumento, `#[ValueObject]` almacena cada propiedad de la clase en su propia columna:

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

Las consultas leen sus propiedades sin join, y comparan, seleccionan o modifican el objeto entero:

```php
$db->from(Order::class)->where(fn(Order $o) => $o->total->amount > 100 && $o->shipping?->city === 'Paris');
$db->from(Order::class)->where(fn(Order $o) => $o->total == $price);
$db->from(Order::class)->select(fn(Order $o) => $o->total)->toList();   // a list of Price
$db->from(Order::class)->update(fn(Order $o) => ['total' => new Price($o->total->amount * 2, $o->total->currency)]);
```

- **Nombres:** `#[Column(name: '...')]` dentro del objeto de valor cambia el final del nombre de la columna. En la propiedad de la entidad, cambia el principio, y un nombre vacío lo elimina.
- **Null:** `?Address` es null cuando lo son las columnas de sus propiedades obligatorias. Al menos una propiedad debe ser obligatoria.
- **Contenido:** un objeto de valor puede contener otros, pero ninguna entidad: guarda el código de un país, o deja la relación en la entidad.
- **Comparaciones:** el objeto entero se compara con `==` y `!=`. Para ordenar, agrupar o agregar, nombra una propiedad: `orderBy(fn(Order $o) => $o->total->amount)`. Para una lista, escribe `array_any($prices, fn(Price $p) => $o->total == $p)`.
- **Índices:** `#[Index]` en la propiedad toma todas sus columnas, y `#[Index('shipping.city')]` en la clase toma una de ellas.
- **Nuevos valores:** en `update()`, los parámetros del constructor deben llevar los nombres de las propiedades.
