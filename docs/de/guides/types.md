---
title: Typen der Eigenschaften
description: "Was eine Eigenschaft enthalten kann: Skalare, Enums, Datumswerte, JSON und Wertobjekte."
source_blob: 5b5fc8073ca4
---

Der Typ einer Eigenschaft sagt, wie sie gespeichert wird. Nichts muss registriert werden, und kein Typ wird zweimal genannt.

| Eigenschaft | Spalte |
|---|---|
| `int`, `float`, `bool`, `string` | `BIGINT`, `DOUBLE PRECISION`, `BOOLEAN`, `TEXT` |
| Enum mit Werten (Backed Enum) | der Typ seiner Werte |
| `\DateTimeImmutable`, `\DateTime` und die davon abgeleiteten Klassen wie `CarbonImmutable` | `TIMESTAMPTZ` |
| `array` | `JSONB` |
| eine Klasse mit `fromString()` und `__toString()` wie `Uuid` | `TEXT` |
| eine Klasse mit `#[ValueObject]` | der Typ, den ihre Fabrikmethode erhält |

`#[Column(type: '...')]` wählt einen anderen Spaltentyp, etwa `uuid` für eine `Uuid`. Eine Eigenschaft mit einem anderen Typ wird bei der ersten Verwendung ihrer Entität abgelehnt.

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

Die Datenbank vergleicht Werte, während `===` in PHP die Identität zweier Objekte vergleicht: Schreibe `==`, wenn die Closure auch im Speicher funktionieren soll. Ein auf mehrere Spalten verteilter Wert, etwa ein Betrag und seine Währung, wird nicht unterstützt.
