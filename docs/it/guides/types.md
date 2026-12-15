---
title: Tipi delle proprietà
description: "Che cosa può contenere una proprietà: scalari, enum, date, JSON e oggetti valore."
source_blob: 5b5fc8073ca4
---

Il tipo di una proprietà indica come viene memorizzata. Non c'è nulla da registrare, e nessun tipo viene nominato due volte.

| Proprietà | Colonna |
|---|---|
| `int`, `float`, `bool`, `string` | `BIGINT`, `DOUBLE PRECISION`, `BOOLEAN`, `TEXT` |
| enum con valori (backed enum) | il tipo dei suoi valori |
| `\DateTimeImmutable`, `\DateTime`, e le classi che le estendono, come `CarbonImmutable` | `TIMESTAMPTZ` |
| `array` | `JSONB` |
| una classe con `fromString()` e `__toString()`, come `Uuid` | `TEXT` |
| una classe con `#[ValueObject]` | il tipo ricevuto dal suo metodo di creazione |

`#[Column(type: '...')]` sceglie un altro tipo di colonna, come `uuid` per un `Uuid`. Una proprietà di qualsiasi altro tipo viene rifiutata al primo uso della sua entità.

## JSON

Una proprietà `array` viene codificata e decodificata da Eyrie. Una modifica all'interno dell'array viene vista da `track()`. PostgreSQL non conserva l'ordine delle chiavi di una colonna `JSONB`: usa `#[Column(type: 'json')]` quando è importante. Un array vuoto viene salvato come `[]`.

Per leggere una chiave in una closure, dichiara una volta l'operatore di PostgreSQL come una [funzione](database.md):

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

Per molte righe, aggiungi un indice: `#[Index(expression: "(options ->> 'color')")]`.

## Oggetti valore

Una classe con un metodo statico `fromString()` e un `__toString()` non richiede nulla: è il caso delle classi `Uuid` e `Ulid` di Symfony. Per un'altra, `#[ValueObject]` nomina i due versi della conversione:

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

`from` è un metodo statico, `__construct`, o un metodo di un'altra classe scritto `Class::method`. `to` è un metodo o una proprietà. Per la classe di una libreria, l'attributo si mette sulla proprietà:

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

Una classe viene memorizzata ovunque nello stesso modo, così viene convertito anche un valore usato in una closure:

```php
$db->from(Product::class)->where(fn(Product $p) => $p->price > $limit)->toList();   // $limit is a Money
$db->from(Product::class)->where(fn(Product $p) => $p->id == $uuid)->first();
```

Il database confronta valori, mentre in PHP `===` confronta l'identità di due oggetti: scrivi `==` quando la closure deve funzionare anche in memoria. Un valore distribuito su più colonne, come un importo e la sua valuta, non è supportato.
