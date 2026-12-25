---
title: Tipi delle proprietà
description: "Che cosa può contenere una proprietà: scalari, enum, date, JSON e oggetti valore."
source_blob: 680e22bfe191
---

Il tipo di una proprietà indica come viene memorizzata. Non c'è nulla da registrare, e nessun tipo viene nominato due volte.

| Proprietà | Colonna |
|---|---|
| `int`, `float`, `bool`, `string` | `BIGINT`, `DOUBLE PRECISION`, `BOOLEAN`, `TEXT` |
| backed enum | il tipo dei suoi valori |
| `\DateTimeImmutable`, `\DateTime`, e le classi che le estendono, come `CarbonImmutable` | `TIMESTAMPTZ` |
| `array` | `JSONB` |
| una classe con `fromString()` e `__toString()`, come `Uuid` | `TEXT` |
| una classe con `#[ValueObject]` | il tipo ricevuto dalla sua factory, o una colonna per ogni proprietà ([più sotto](#più-colonne)) |

I tipi di colonna di questa tabella sono quelli di PostgreSQL. [MySQL e MariaDB](mysql.md#modificare-le-tabelle) e [SQLite](sqlite.md#modificare-le-tabelle) hanno i propri.

`#[Column(type: '...')]` sceglie un altro tipo di colonna, come `uuid` per un `Uuid`. Una proprietà di qualsiasi altro tipo lancia una `Eyrie\Exception\MappingException` quando la sua entità viene usata per la prima volta, con la classe e la proprietà nel messaggio. La [regola PHPStan ed `eyrie:lint`](code-tools.md#phpstan) la segnalano prima, dove una query usa l'entità. Con `#[NotMapped]`, una proprietà non ha colonna: non viene né letta né scritta.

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

Gli esempi di questa sezione usano un'entità `Product` con una proprietà `public array $options`.

Una proprietà `array` viene codificata e decodificata da Eyrie. Una modifica all'interno dell'array viene vista da `track()`. PostgreSQL non conserva l'ordine delle chiavi di una colonna `JSONB`: usa `#[Column(type: 'json')]` quando è importante. Un array vuoto viene salvato come `[]`.

Per leggere una chiave in una closure, dichiara una volta l'operatore di PostgreSQL come una [funzione](database.md#funzioni-nelle-closure):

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

Per molte righe, aggiungi un indice sull'entità:

```php
use Eyrie\Mapping\Index;

#[Entity(table: 'products')]
#[Index(expression: "(options ->> 'color')")]
final class Product
{
    // ...
}
```

Su MySQL e MariaDB, l'espressione si scrive in un altro modo: vedi [Cosa cambia rispetto a PostgreSQL](mysql.md#cosa-cambia-rispetto-a-postgresql).

## Oggetti valore

Una classe con un metodo statico `fromString()` e un `__toString()` non richiede nulla: è il caso delle classi `Uuid` e `Ulid` di Symfony. Per un'altra, `#[ValueObject]` nomina i due versi della conversione:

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

`from` è un metodo statico, `__construct`, o un metodo di un'altra classe scritto `Class::method`. `to` è un metodo o una proprietà. Per la classe di una libreria, l'attributo si imposta sulla proprietà:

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

Qui `BigDecimal` proviene da `brick/math`, `Ulid` da `symfony/uid`, ed `Email` rappresenta una classe qualsiasi il cui costruttore riceve il testo e la cui proprietà `value` lo restituisce.

Una classe viene salvata nello stesso modo ovunque, in modo che anche un valore usato in una closure venga convertito. Qui `Product::$price` è un `Money`, e `Product::$id` un `Uuid`:

```php
$db->from(Product::class)->where(fn(Product $p) => $p->price > $limit)->toList();   // $limit is a Money
$db->from(Product::class)->where(fn(Product $p) => $p->id == $uuid)->first();
```

Il database confronta valori, mentre `===` confronta l'identità di due oggetti in PHP: scrivi `==` quando la closure deve funzionare anche in memoria.

### Più colonne

Senza argomenti, `#[ValueObject]` salva ogni proprietà della classe nella propria colonna:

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

Le query leggono le sue proprietà senza join, e confrontano, selezionano o aggiornano l'intero oggetto:

```php
$db->from(Order::class)->where(fn(Order $o) => $o->total->amount > 100 && $o->shipping?->city === 'Paris');
$db->from(Order::class)->where(fn(Order $o) => $o->total == $price);
$db->from(Order::class)->select(fn(Order $o) => $o->total)->toList();   // a list of Price
$db->from(Order::class)->update(fn(Order $o) => ['total' => new Price($o->total->amount * 2, $o->total->currency)]);
```

- **Nomi:** `#[Column(name: '...')]` all'interno dell'oggetto valore cambia la fine del nome della colonna. Sulla proprietà dell'entità, ne cambia l'inizio, e un nome vuoto lo rimuove.
- **Null:** `?Address` è null quando lo sono le colonne delle sue proprietà obbligatorie. Almeno una proprietà deve essere obbligatoria.
- **Contenuto:** un oggetto valore può contenerne altri, e nessuna entità: salva il codice di un paese, o mantieni la relazione nell'entità.
- **Confronti:** l'intero oggetto viene confrontato con `==` e `!=`. Per ordinare, raggruppare o aggregare, indica una proprietà: `orderBy(fn(Order $o) => $o->total->amount)`. Per una lista, scrivi `array_any($prices, fn(Price $p) => $o->total == $p)`.
- **Indici:** `#[Index]` sulla proprietà prende tutte le sue colonne, e `#[Index('shipping.city')]` sulla classe ne prende una.
- **Nuovi valori:** in `update()`, i parametri del costruttore devono avere i nomi delle proprietà.
