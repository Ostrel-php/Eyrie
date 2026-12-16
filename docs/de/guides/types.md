---
title: Typen der Eigenschaften
description: "Was eine Eigenschaft enthalten kann: Skalare, Enums, Datumswerte, JSON und Wertobjekte."
source_blob: 2aa7061be07b
---

Der Typ einer Eigenschaft sagt, wie sie gespeichert wird. Nichts muss registriert werden, und kein Typ wird zweimal genannt.

| Eigenschaft | Spalte |
|---|---|
| `int`, `float`, `bool`, `string` | `BIGINT`, `DOUBLE PRECISION`, `BOOLEAN`, `TEXT` |
| Enum mit Werten (Backed Enum) | der Typ seiner Werte |
| `\DateTimeImmutable`, `\DateTime` und die davon abgeleiteten Klassen wie `CarbonImmutable` | `TIMESTAMPTZ` |
| `array` | `JSONB` |
| eine Klasse mit `fromString()` und `__toString()` wie `Uuid` | `TEXT` |
| eine Klasse mit `#[ValueObject]` | der Typ, den ihre Factory erhält, oder eine Spalte pro Eigenschaft ([weiter unten](#mehrere-spalten)) |

`#[Column(type: '...')]` wählt einen anderen Spaltentyp, etwa `uuid` für eine `Uuid`. Eine Eigenschaft mit einem anderen Typ wird bei der ersten Verwendung ihrer Entität abgelehnt. Mit `#[NotMapped]` hat eine Eigenschaft keine Spalte: Sie wird weder gelesen noch geschrieben.

## JSON

Eine `array`-Eigenschaft wird von Eyrie kodiert und dekodiert. `track()` erkennt eine Änderung innerhalb des Arrays. PostgreSQL behält die Reihenfolge der Schlüssel einer `JSONB`-Spalte nicht bei: Verwende `#[Column(type: 'json')]`, wenn sie wichtig ist. Ein leeres Array wird als `[]` gespeichert.

Um einen Schlüssel in einer Closure zu lesen, deklariere den Operator von PostgreSQL einmal als [Funktion](database.md):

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

Füge bei vielen Zeilen einen Index hinzu: `#[Index(expression: "(options ->> 'color')")]`.

## Wertobjekte

Eine Klasse mit einer statischen Methode `fromString()` und einem `__toString()` braucht nichts weiter: Das gilt für die Klassen `Uuid` und `Ulid` von Symfony. Für eine andere benennt `#[ValueObject]` die beiden Richtungen der Umwandlung:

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

`from` ist eine statische Methode, `__construct` oder eine Methode einer anderen Klasse in der Form `Class::method`. `to` ist eine Methode oder eine Eigenschaft. Bei der Klasse einer Bibliothek steht das Attribut an der Eigenschaft:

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

Eine Klasse wird überall gleich gespeichert, sodass auch ein in einer Closure verwendeter Wert umgewandelt wird:

```php
$db->from(Product::class)->where(fn(Product $p) => $p->price > $limit)->toList();   // $limit is a Money
$db->from(Product::class)->where(fn(Product $p) => $p->id == $uuid)->first();
```

Die Datenbank vergleicht Werte, während `===` in PHP die Identität zweier Objekte vergleicht: Schreibe `==`, wenn die Closure auch im Speicher funktionieren soll.

### Mehrere Spalten

Ohne Argument speichert `#[ValueObject]` jede Eigenschaft der Klasse in ihrer eigenen Spalte:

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

Die Abfragen lesen seine Eigenschaften ohne Join und vergleichen, selektieren oder ändern das ganze Objekt:

```php
$db->from(Order::class)->where(fn(Order $o) => $o->total->amount > 100 && $o->shipping?->city === 'Paris');
$db->from(Order::class)->where(fn(Order $o) => $o->total == $price);
$db->from(Order::class)->select(fn(Order $o) => $o->total)->toList();   // a list of Price
$db->from(Order::class)->update(fn(Order $o) => ['total' => new Price($o->total->amount * 2, $o->total->currency)]);
```

- **Namen:** `#[Column(name: '...')]` im Wertobjekt ändert das Ende des Spaltennamens. An der Eigenschaft der Entität ändert es den Anfang, und ein leerer Name entfernt ihn.
- **Null:** `?Address` ist null, wenn die Spalten seiner Pflichteigenschaften es sind. Mindestens eine Eigenschaft muss eine Pflichteigenschaft sein.
- **Inhalt:** Ein Wertobjekt kann andere enthalten, aber keine Entität: Speichere den Code eines Landes oder behalte die Relation in der Entität.
- **Vergleiche:** Das ganze Objekt wird mit `==` und `!=` verglichen. Zum Sortieren, Gruppieren oder Aggregieren nenne eine Eigenschaft: `orderBy(fn(Order $o) => $o->total->amount)`. Für eine Liste schreibe `array_any($prices, fn(Price $p) => $o->total == $p)`.
- **Indizes:** `#[Index]` an der Eigenschaft umfasst alle ihre Spalten, `#[Index('shipping.city')]` an der Klasse eine davon.
- **Neue Werte:** In `update()` müssen die Parameter des Konstruktors die Namen der Eigenschaften tragen.
