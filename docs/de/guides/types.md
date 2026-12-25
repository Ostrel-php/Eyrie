---
title: Typen der Eigenschaften
description: "Was eine Eigenschaft enthalten kann: Skalare, Enums, Datumswerte, JSON und Wertobjekte."
source_blob: 680e22bfe191
---

Der Typ einer Eigenschaft bestimmt, wie sie gespeichert wird. Nichts wird registriert, und kein Typ wird zweimal genannt.

| Eigenschaft | Spalte |
|---|---|
| `int`, `float`, `bool`, `string` | `BIGINT`, `DOUBLE PRECISION`, `BOOLEAN`, `TEXT` |
| Backed Enum | der Typ seiner Werte |
| `\DateTimeImmutable`, `\DateTime` und die davon abgeleiteten Klassen, etwa `CarbonImmutable` | `TIMESTAMPTZ` |
| `array` | `JSONB` |
| eine Klasse mit `fromString()` und `__toString()`, etwa `Uuid` | `TEXT` |
| eine Klasse mit `#[ValueObject]` | der an ihre Factory übergebene Typ oder eine Spalte für jede Eigenschaft ([unten](#mehrere-spalten)) |

Die Spaltentypen dieser Tabelle sind die von PostgreSQL. [MySQL und MariaDB](mysql.md#die-tabellen-ändern) und [SQLite](sqlite.md#die-tabellen-ändern) haben ihre eigenen.

`#[Column(type: '...')]` wählt einen anderen Spaltentyp, etwa `uuid` für eine `Uuid`. Eine Eigenschaft mit einem anderen Typ löst eine `Eyrie\Exception\MappingException` aus, wenn ihre Entität zum ersten Mal verwendet wird, mit der Klasse und der Eigenschaft in der Meldung. Die [PHPStan-Regel und `eyrie:lint`](code-tools.md#phpstan) melden das früher, dort, wo eine Abfrage die Entität verwendet. Mit `#[NotMapped]` hat eine Eigenschaft keine Spalte: Sie wird weder gelesen noch geschrieben.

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

Die Beispiele dieses Abschnitts verwenden eine Entität `Product` mit einer Eigenschaft `public array $options`.

Eine `array`-Eigenschaft wird von Eyrie kodiert und dekodiert. Eine Änderung innerhalb des Arrays wird von `track()` erkannt. PostgreSQL behält die Reihenfolge der Schlüssel einer `JSONB`-Spalte nicht bei: Verwende `#[Column(type: 'json')]`, wenn es darauf ankommt. Ein leeres Array wird als `[]` gespeichert.

Um einen Schlüssel in einer Closure zu lesen, deklariere den Operator von PostgreSQL einmal als [Funktion](database.md#funktionen-in-closures):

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

Für viele Zeilen fügst du der Entität einen Index hinzu:

```php
use Eyrie\Mapping\Index;

#[Entity(table: 'products')]
#[Index(expression: "(options ->> 'color')")]
final class Product
{
    // ...
}
```

Unter MySQL und MariaDB wird der Ausdruck anders geschrieben: siehe [Was sich von PostgreSQL unterscheidet](mysql.md#was-sich-von-postgresql-unterscheidet).

## Wertobjekte

Eine Klasse mit einer statischen Methode `fromString()` und einem `__toString()` benötigt nichts: Das ist bei den Klassen `Uuid` und `Ulid` von Symfony der Fall. Für eine andere nennt `#[ValueObject]` die beiden Seiten der Umwandlung:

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

`from` ist eine statische Methode, `__construct` oder eine Methode einer anderen Klasse, geschrieben als `Class::method`. `to` ist eine Methode oder eine Eigenschaft. Für die Klasse einer Bibliothek wird das Attribut an der Eigenschaft gesetzt:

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

Hier stammt `BigDecimal` aus `brick/math`, `Ulid` aus `symfony/uid`, und `Email` steht für eine beliebige Klasse, deren Konstruktor den Text erhält und deren Eigenschaft `value` ihn zurückgibt.

Eine Klasse wird überall auf dieselbe Weise gespeichert, sodass ein in einer Closure verwendeter Wert ebenfalls umgewandelt wird. Hier ist `Product::$price` ein `Money` und `Product::$id` eine `Uuid`:

```php
$db->from(Product::class)->where(fn(Product $p) => $p->price > $limit)->toList();   // $limit is a Money
$db->from(Product::class)->where(fn(Product $p) => $p->id == $uuid)->first();
```

Die Datenbank vergleicht Werte, während `===` in PHP die Identität zweier Objekte vergleicht: Schreibe `==`, wenn die Closure auch im Speicher funktionieren muss.

### Mehrere Spalten

Ohne Argument speichert `#[ValueObject]` jede Eigenschaft der Klasse in einer eigenen Spalte:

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

Die Abfragen lesen seine Eigenschaften ohne Join und vergleichen, wählen oder aktualisieren das ganze Objekt:

```php
$db->from(Order::class)->where(fn(Order $o) => $o->total->amount > 100 && $o->shipping?->city === 'Paris');
$db->from(Order::class)->where(fn(Order $o) => $o->total == $price);
$db->from(Order::class)->select(fn(Order $o) => $o->total)->toList();   // a list of Price
$db->from(Order::class)->update(fn(Order $o) => ['total' => new Price($o->total->amount * 2, $o->total->currency)]);
```

- **Namen:** `#[Column(name: '...')]` innerhalb des Wertobjekts ändert das Ende des Spaltennamens. An der Eigenschaft der Entität ändert es den Anfang, und ein leerer Name entfernt ihn.
- **Null:** `?Address` ist null, wenn die Spalten seiner erforderlichen Eigenschaften es sind. Mindestens eine Eigenschaft muss erforderlich sein.
- **Inhalt:** Ein Wertobjekt kann andere enthalten, aber keine Entität: Speichere den Code eines Landes oder behalte die Relation in der Entität.
- **Vergleiche:** Das ganze Objekt wird mit `==` und `!=` verglichen. Um zu sortieren, zu gruppieren oder zu aggregieren, nenne eine Eigenschaft: `orderBy(fn(Order $o) => $o->total->amount)`. Für eine Liste schreibst du `array_any($prices, fn(Price $p) => $o->total == $p)`.
- **Indizes:** `#[Index]` an der Eigenschaft umfasst alle ihre Spalten, und `#[Index('shipping.city')]` an der Klasse umfasst eine davon.
- **Neue Werte:** In `update()` müssen die Parameter des Konstruktors die Namen der Eigenschaften tragen.
