---
title: Documenti di MongoDB
description: "Salvare classi come documenti di MongoDB e interrogarle con le stesse closure delle entità: oggetti incorporati, liste, riferimenti, indici."
source_blob: 08a1f56a68ad
---

Eyrie salva le classi anche in MongoDB: gli oggetti incorporati e le liste restano in un solo documento, e si interrogano con le closure che conosci già dalle entità.

:::caution[Sperimentale]
Il mapper di documenti è apparso in Eyrie 1.3. La sua API può cambiare in una versione minore, a differenza del resto di Eyrie. Il changelog elenca ogni modifica.
:::

Richiede MongoDB 8.0 o successivo e l'[estensione `mongodb`][extension] di PHP. La libreria `mongodb/mongodb` non è necessaria.

## Connettersi

```php
use Eyrie\Document\DocumentStore;
use MongoDB\Driver\Manager;

$store = new DocumentStore(
    new Manager('mongodb://localhost:27017/?replicaSet=rs0'),
    database: 'shop',
    cacheDir: __DIR__.'/var/eyrie',
);
```

- Un `DocumentStore` è per i documenti ciò che un `Database` è per le entità. Un'applicazione può avere entrambi, con lo stesso `cacheDir`.
- In produzione, passa `autoReload: false`, come per un [`Database`](configuration.md#loggetto-database).
- Un'applicazione che usa `mongodb/mongodb` fornisce la sua connessione: `$client->getManager()`.
- **Le transazioni richiedono un replica set,** anche di un solo server (`mongod --replSet rs0`): MongoDB le offre solo lì. Scrivere più documenti in una chiamata ne usa una. MongoDB Atlas ha sempre un replica set.

In un framework, lo store è un servizio: vedi [Symfony](symfony.md#documenti-di-mongodb) e [Laravel](laravel.md#documenti-di-mongodb).

## Descrivere i documenti

Gli esempi di questa pagina usano queste classi:

```php
use Eyrie\Document\Mapping\Document;
use Eyrie\Document\Mapping\ListOf;
use Eyrie\Document\Mapping\StoredAs;
use Eyrie\Mapping\Index;
use Eyrie\Mapping\ReferencedBy;
use Eyrie\Mapping\Unique;
use Eyrie\Mapping\ValueObject;
use MongoDB\BSON\ObjectId;

#[Document(collection: 'customers')]
final class Customer
{
    public private(set) ObjectId $id;                // _id, dato da insert()

    /** @var list<Order> */
    #[ReferencedBy(Order::class, 'customer')]
    public private(set) array $orders;               // non salvato: caricato da include()

    public function __construct(
        #[Unique]
        public string $email,
        public string $country,
    ) {
    }
}

#[ValueObject]
final readonly class Address
{
    public function __construct(public string $city, public string $country)
    {
    }
}

#[ValueObject]
final readonly class Line
{
    public function __construct(public string $sku, public int $quantity, public int $price)
    {
    }
}

#[Document(collection: 'orders')]
#[Index('createdAt', 'id')]
final class Order
{
    public private(set) ObjectId $id;

    /**
     * @param list<Line>   $lines
     * @param list<string> $tags
     */
    public function __construct(
        #[Index]
        public Customer $customer,                   // un altro documento: viene salvata la sua chiave
        public Address $shipping,                    // incorporato
        #[ListOf(Line::class)]
        public array $lines,                         // una lista di oggetti incorporati
        #[ListOf('string')]
        public array $tags = [],
        public int $total = 0,
        public ?string $note = null,
        #[StoredAs('created')]
        public DateTimeImmutable $createdAt = new DateTimeImmutable(),
    ) {
    }
}
```

Il tipo di una proprietà indica che cosa viene salvato:

| Proprietà | Salvata come |
|---|---|
| `int`, `float`, `string`, `bool`, `ObjectId`, enum con valore, data | un valore |
| una classe con `#[ValueObject]` | un oggetto incorporato, o un solo valore quando l'attributo ha `from:` e `to:` |
| una classe con `#[Document]` | la chiave del documento |
| `array` con `#[ListOf]` | una lista, i cui elementi seguono le stesse regole |
| `array` senza `#[ListOf]` | dati liberi: salvati così come sono, e le query non ci guardano dentro |

- **La chiave** è la proprietà `$id`, o quella con `#[PrimaryKey]`. Un `ObjectId` viene dato da `insert()`. Qualsiasi altro tipo, come `int` o un `Uuid`, lo fornisci tu.
- **Un campo ha il nome della sua proprietà.** `#[StoredAs]` gliene dà un altro.
- **`null` non viene scritto,** e un campo assente viene letto come `null`. Un campo assente per una proprietà che non può essere `null` lancia una `MappingException` che nomina il documento: lascia che la proprietà accetti `null` finché un [`update()`](#scrivere) non ha riempito i vecchi documenti.
- **Le date** vengono salvate in UTC, con i millisecondi: MongoDB non conserva i microsecondi.
- `#[Version]`, `#[NotMapped]`, [`#[Tenant]` e `#[SoftDelete]`](#tenant-soft-delete-e-filtri) hanno lo stesso significato che su un'entità. Gli attributi propri di SQL, come `#[Column]` o `#[ForeignKey]`, vengono rifiutati.

## Scrivere

```php
$ada = new Customer('ada@example.com', 'FR');
$order = new Order($ada, new Address('Paris', 'FR'), [new Line('LAMP', 2, 3000), new Line('CABLE', 1, 500)], ['new'], 6500);
$store->insert($ada, $order);             // entrambi, o nessuno

$order->note = 'Fragile';
$store->update($order);                   // scrive tutte le proprietà

$tracker = $store->track($order);
$order->total = 7000;
$tracker->save();                         // scrive solo il totale

$store->upsert(fn(Customer $c) => $c->email, new Customer('ada@example.com', 'BE'));
```

`update()` non sostituisce mai un documento: i campi che la classe non conosce vengono conservati. Un oggetto incorporato viene scritto per intero.

Senza caricare i documenti, `update()` e `delete()` di una query modificano tutti quelli corrispondenti con un solo comando:

```php
$store->from(Order::class)
    ->where(fn(Order $o) => $o->total > 5000)
    ->update(fn(Order $o) => ['total' => $o->total - 500]);
```

### Modificare una lista

Due richieste che caricano lo stesso documento, aggiungono un elemento alla sua lista e lo salvano perdono uno degli elementi: la seconda scrive la lista come l'ha letta. `update()` lascia che sia il server a modificare la lista, quindi entrambi gli elementi ci sono:

```php
$orders = $store->from(Order::class)->where(fn(Order $o) => $o->customer === $ada);

$orders->update(fn(Order $o) => ['tags' => [...$o->tags, 'gift']]);
$orders->update(fn(Order $o) => ['tags' => array_values(array_filter($o->tags, fn(string $t) => $t !== 'new'))]);
```

Usalo per una lista che più richieste modificano. Altrimenti, un `#[Version]` sul documento fa sì che la seconda richiesta lanci una `StaleEntityException`.

### Transazioni

```php
$store->transaction(function (DocumentStore $store) use ($order): void {
    $store->delete($order);
    $store->from(Customer::class)->where(fn(Customer $c) => $c->country === 'BE')->update(fn(Customer $c) => ['country' => 'FR']);
});
```

- Quando la closure lancia un'eccezione, tutto viene annullato. MongoDB non ha savepoint: un errore in una transazione annidata annulla anche quella esterna.
- Due transazioni che modificano lo stesso documento non si aspettano: la seconda lancia una `Eyrie\Exception\WriteConflictException`. Eseguila di nuovo dall'inizio, con i documenti ricaricati.

## Interrogare

Gli operatori sono quelli di una query sulle entità: `where()`, `orderBy()`, `select()`, `groupBy()`, `take()`, `page()`, `count()`, gli aggregati. Vedi [Scrivere query](queries.md).

```php
$store->insert(
    $alan = new Customer('alan@example.com', 'UK'),
    new Order($alan, new Address('London', 'UK'), [new Line('LAMP', 4, 3000), new Line('DESK', 1, 20000)], ['gift'], 32000),
    new Order($alan, new Address('Lyon', 'FR'), [new Line('CABLE', 8, 500)], total: 4000),
);

$found = $store->from(Order::class)
    ->where(fn(Order $o) => $o->shipping->country === 'FR')
    ->where(fn(Order $o) => array_any($o->lines, fn(Line $l) => $l->sku === 'CABLE' && $l->quantity > 3))
    ->orderByDescending(fn(Order $o) => $o->createdAt)
    ->toList();

$summaries = $store->from(Order::class)
    ->select(fn(Order $o) => ['city' => $o->shipping->city, 'lines' => count($o->lines), 'gift' => in_array('gift', $o->tags, true)])
    ->toList();
```

Una lista si legge con `array_any()`, `array_all()`, `in_array()`, `count()`, e si calcola con `array_filter()`, `array_map()` e `array_sum()`:

```php
$totals = $store->from(Order::class)
    ->select(fn(Order $o) => array_sum(array_map(fn(Line $l) => $l->price * $l->quantity, $o->lines)))
    ->toList();
```

`toCommand()` fornisce il comando senza eseguirlo, come fa `toSql()`. Un valore viene sempre confrontato come un valore: un form che invia `['$ne' => '']` non può cambiare la query.

### Gli elementi di una lista

`elements()` interroga gli elementi stessi, invece dei documenti che li contengono. Le closure che seguono possono ricevere il documento come secondo parametro:

```php
$lamps = $store->from(Order::class)
    ->elements(fn(Order $o) => $o->lines)
    ->where(fn(Line $l, Order $o) => $l->sku === 'LAMP' && $o->total > 10000)
    ->select(fn(Line $l, Order $o) => ['city' => $o->shipping->city, 'quantity' => $l->quantity])
    ->toList();

$best = $store->from(Order::class)
    ->elements(fn(Order $o) => $o->lines)
    ->groupBy(
        fn(Line $l) => $l->sku,
        fn(string $sku, array $lines) => ['sku' => $sku, 'sold' => array_sum(array_column($lines, 'quantity'))],
    )
    ->orderByDescending(fn(array $group) => $group['sold'])
    ->take(10)
    ->toList();
```

### Che cosa cambia rispetto alle entità

| | Entità | Documenti |
|---|---|---|
| Ordine di `null` | per ultimo | per primo, come negli indici di MongoDB |
| `mb_strtolower()` | ovunque | solo confrontato con un testo, o in `str_contains()`, `str_starts_with()` e `str_ends_with()`: MongoDB cambia maiuscole e minuscole solo delle lettere ASCII |
| Una proprietà di un altro oggetto | con un join | rifiutata per un altro documento: vedi [sotto](#riferimenti) |
| Ciò che non ha una closure | `fromSql()` | `fromPipeline()` |
| `forUpdate()`, `link()`, `call()`, `#[Check]`, `#[Trigger]` | sì | no |

Valgono le altre [regole di traduzione](translation.md), compresi i [valori null](translation.md#valori-null). Una closure che non può essere tradotta lancia un'eccezione, e la [regola PHPStan](code-tools.md#phpstan) la segnala.

## Riferimenti

Un documento fa riferimento a un altro tramite la sua chiave. `include()` lo carica, con una query in più per ogni riferimento, qualunque sia il numero di documenti:

```php
$withCustomers = $store->from(Order::class)
    ->include(fn(Order $o) => $o->customer)
    ->toList();

$customers = $store->from(Customer::class)
    ->include(fn(Customer $c) => array_filter($c->orders, fn(Order $o) => $o->total > 10000))
    ->toList();
```

Un riferimento che non è incluso contiene solo la sua chiave: leggere un'altra proprietà lancia un'eccezione. `$store->reference(Customer::class, $id)` ne crea uno senza query.

Una condizione legge la chiave di un riferimento (`$o->customer->id`, `$o->customer === $ada`), e nient'altro: MongoDB unirebbe tutti i documenti prima di filtrarli. Interroga prima l'altra collezione, le cui chiavi vengono poi inviate:

```php
$french = $store->from(Customer::class)->where(fn(Customer $c) => $c->country === 'FR');

$theirOrders = $store->from(Order::class)
    ->where(fn(Order $o) => in_array($o->customer, $french->toList(), true))
    ->toList();
```

Quando la maggior parte delle query ne ha bisogno, incorpora il valore nel documento, oppure usa le entità. MongoDB non ha chiavi esterne: un riferimento a un documento eliminato viene caricato come `null`, o lancia un'eccezione quando la proprietà non può essere `null`.

## Indici

Non ci sono migrazioni. `#[Index]` e `#[Unique]` descrivono gli indici, su una proprietà, o sulla classe per più proprietà. Possono attraversare gli oggetti incorporati e le liste: `#[Index('lines.sku')]`. Due comandi li confrontano con il database:

| Comando | Che cosa fa |
|---|---|
| `eyrie:indexes:check` | Elenca gli indici mancanti o diversi, e fallisce quando ce ne sono: eseguilo in CI. Quelli che nessun documento dichiara, come un indice di testo, vengono elencati senza farlo fallire. |
| `eyrie:indexes:create` | Crea quelli mancanti: eseguilo al deploy. |

Eyrie non elimina né sostituisce mai un indice: il comando mostra che cosa eseguire. Un indice univoco su una proprietà che può essere `null` lascia fuori i documenti senza valore, quindi più documenti possono non averlo.

Senza framework, restituiscili da [`eyrie.php`](migrations.md#senza-framework), da soli o in un array con le migrazioni, poi esegui `vendor/bin/eyrie indexes:check`:

```php
use Eyrie\Document\Indexes;

return new Indexes($store, [__DIR__.'/src']);
```

- **`page()`** ha bisogno di un indice sulle proprietà dell'ordinamento seguite dalla chiave, come `#[Index('createdAt', 'id')]` qui sopra: l'ultima pagina è allora veloce quanto la prima.
- **Un indice di una lista** serve anche a `array_any()`, `in_array()` ed `elements()`.
- **Una condizione calcolata non può usare un indice,** come `$o->total * 2 > 100`, e nemmeno il confronto di due campi. In una condizione che ha entrambe, la parte semplice lo usa comunque.

## Tenant, soft delete e filtri

`#[Tenant]`, `#[SoftDelete]` e i filtri funzionano [come per le entità](soft-delete-and-tenants.md), con gli stessi metodi: `forTenant()`, `allTenants()`, `softDelete()`, `restore()`, `withDeleted()`, `filtered()`. Una differenza: l'indice di un `#[Unique]` non ha `where:`, e contiene anche i documenti eliminati.

## Stadi di un'aggregazione

`fromPipeline()` parte dagli stadi di un'[aggregazione][aggregation], per ciò che non ha una closure, come una ricerca o un grafo. Tutti gli operatori si applicano ai documenti che restituiscono:

```php
$sample = $store->fromPipeline(Order::class, [['$sample' => ['size' => 100]]])
    ->where(fn(Order $o) => $o->total > 1000)
    ->toList();
```

Non scrivere mai un valore ricevuto da una richiesta come chiave di uno stadio: MongoDB lo eseguirebbe come un operatore. In un valore, racchiudilo: `['$literal' => $value]`.

## Preriscaldare la cache

Le closure vengono tradotte una sola volta, come quelle delle entità. `cache:warmup` (Symfony) e `eyrie:warm` (Laravel) traducono entrambe. Senza framework, chiama `$store->warm([__DIR__.'/src'])` al deploy: vedi [Cache e runtime](runtimes.md#senza-framework).

## Che cosa non è disponibile

I join (`$lookup`), `Decimal128`, la validazione da parte del server, i change stream, i campi cifrati e gli indici di testo, vettoriali, geografici e a scadenza. I database che imitano MongoDB, come Amazon DocumentDB, non sono testati.

Vedi il [riferimento dell'API](../api/documents.md), e l'[ADR 0025][adr-0025] per le misure alla base di queste scelte.

[extension]: https://www.php.net/manual/en/mongodb.installation.php
[aggregation]: https://www.mongodb.com/docs/manual/aggregation/
[adr-0025]: https://github.com/Ostrel-php/Eyrie/blob/main/docs/adr/0025-document-mapper.md
