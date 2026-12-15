---
title: Tipos de las propiedades
description: "Lo que puede contener una propiedad: escalares, enums, fechas, JSON y objetos de valor."
source_blob: 5b5fc8073ca4
---

El tipo de una propiedad indica cómo se almacena. No hay nada que registrar, y ningún tipo se nombra dos veces.

| Propiedad | Columna |
|---|---|
| `int`, `float`, `bool`, `string` | `BIGINT`, `DOUBLE PRECISION`, `BOOLEAN`, `TEXT` |
| enum con valores (backed enum) | el tipo de sus valores |
| `\DateTimeImmutable`, `\DateTime`, y las clases que las extienden, como `CarbonImmutable` | `TIMESTAMPTZ` |
| `array` | `JSONB` |
| una clase con `fromString()` y `__toString()`, como `Uuid` | `TEXT` |
| una clase con `#[ValueObject]` | el tipo que recibe su método de creación |

`#[Column(type: '...')]` elige otro tipo de columna, como `uuid` para un `Uuid`. Una propiedad de cualquier otro tipo se rechaza la primera vez que se usa su entidad.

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

La base de datos compara valores, mientras que en PHP `===` compara la identidad de dos objetos: escribe `==` cuando la closure también deba funcionar en memoria. Un valor repartido en varias columnas, como un importe y su divisa, no se admite.
