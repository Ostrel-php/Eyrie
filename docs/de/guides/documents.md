---
title: Dokumente in MongoDB
description: "Klassen als Dokumente von MongoDB speichern und mit denselben Closures wie die Entitäten abfragen: eingebettete Objekte, Listen, Referenzen, Indizes."
source_blob: 08a1f56a68ad
---

Eyrie speichert Klassen auch in MongoDB: Eingebettete Objekte und Listen bleiben in einem einzigen Dokument und werden mit den Closures abgefragt, die du bereits von den Entitäten kennst.

:::caution[Experimentell]
Der Dokumenten-Mapper ist in Eyrie 1.3 erschienen. Anders als beim Rest von Eyrie kann sich seine API in einer Minor-Version ändern. Das Changelog führt jede Änderung auf.
:::

Er benötigt MongoDB 8.0 oder neuer und die [Erweiterung `mongodb`][extension] von PHP. Die Bibliothek `mongodb/mongodb` ist nicht nötig.

## Verbinden

```php
use Eyrie\Document\DocumentStore;
use MongoDB\Driver\Manager;

$store = new DocumentStore(
    new Manager('mongodb://localhost:27017/?replicaSet=rs0'),
    database: 'shop',
    cacheDir: __DIR__.'/var/eyrie',
);
```

- Ein `DocumentStore` ist für die Dokumente, was ein `Database` für die Entitäten ist. Eine Anwendung kann beide haben, mit demselben `cacheDir`.
- Übergib in Produktion `autoReload: false`, wie bei einem [`Database`](configuration.md#das-database-objekt).
- Eine Anwendung, die `mongodb/mongodb` verwendet, übergibt ihre Verbindung: `$client->getManager()`.
- **Transaktionen benötigen ein Replica Set,** auch aus nur einem Server (`mongod --replSet rs0`): MongoDB bietet sie nur dort. Mehrere Dokumente in einem Aufruf zu schreiben verwendet eine. MongoDB Atlas hat immer ein Replica Set.

In einem Framework ist der Store ein Service: siehe [Symfony](symfony.md#dokumente-in-mongodb) und [Laravel](laravel.md#dokumente-in-mongodb).

## Die Dokumente beschreiben

Die Beispiele dieser Seite verwenden diese Klassen:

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
    public private(set) ObjectId $id;                // _id, von insert() vergeben

    /** @var list<Order> */
    #[ReferencedBy(Order::class, 'customer')]
    public private(set) array $orders;               // nicht gespeichert: von include() geladen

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
        public Customer $customer,                   // ein anderes Dokument: sein Schlüssel wird gespeichert
        public Address $shipping,                    // eingebettet
        #[ListOf(Line::class)]
        public array $lines,                         // eine Liste eingebetteter Objekte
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

Der Typ einer Eigenschaft bestimmt, was gespeichert wird:

| Eigenschaft | Gespeichert als |
|---|---|
| `int`, `float`, `string`, `bool`, `ObjectId`, Enum mit Wert, Datum | ein Wert |
| eine Klasse mit `#[ValueObject]` | ein eingebettetes Objekt, oder ein einzelner Wert, wenn das Attribut `from:` und `to:` hat |
| eine Klasse mit `#[Document]` | der Schlüssel des Dokuments |
| `array` mit `#[ListOf]` | eine Liste, deren Elemente denselben Regeln folgen |
| `array` ohne `#[ListOf]` | freie Daten: unverändert gespeichert, und die Abfragen sehen nicht hinein |

- **Der Schlüssel** ist die Eigenschaft `$id` oder diejenige mit `#[PrimaryKey]`. Eine `ObjectId` wird von `insert()` vergeben. Jeden anderen Typ, wie `int` oder eine `Uuid`, vergibst du selbst.
- **Ein Feld heißt wie seine Eigenschaft.** `#[StoredAs]` gibt ihm einen anderen Namen.
- **`null` wird nicht geschrieben,** und ein fehlendes Feld wird als `null` gelesen. Fehlt das Feld einer Eigenschaft, die nicht `null` sein kann, wird eine `MappingException` geworfen, die das Dokument nennt: Lass die Eigenschaft `null` akzeptieren, bis ein [`update()`](#schreiben) die alten Dokumente gefüllt hat.
- **Datumswerte** werden in UTC mit Millisekunden gespeichert: MongoDB behält keine Mikrosekunden.
- `#[Version]`, `#[NotMapped]`, [`#[Tenant]` und `#[SoftDelete]`](#tenants-soft-delete-und-filter) bedeuten dasselbe wie bei einer Entität. Die Attribute, die SQL betreffen, wie `#[Column]` oder `#[ForeignKey]`, werden abgelehnt.

## Schreiben

```php
$ada = new Customer('ada@example.com', 'FR');
$order = new Order($ada, new Address('Paris', 'FR'), [new Line('LAMP', 2, 3000), new Line('CABLE', 1, 500)], ['new'], 6500);
$store->insert($ada, $order);             // beide oder keines

$order->note = 'Fragile';
$store->update($order);                   // schreibt jede Eigenschaft

$tracker = $store->track($order);
$order->total = 7000;
$tracker->save();                         // schreibt nur die Summe

$store->upsert(fn(Customer $c) => $c->email, new Customer('ada@example.com', 'BE'));
```

`update()` ersetzt nie ein Dokument: Die Felder, die die Klasse nicht kennt, bleiben erhalten. Ein eingebettetes Objekt wird als Ganzes geschrieben.

Ohne die Dokumente zu laden, ändern `update()` und `delete()` einer Abfrage alle passenden mit einem einzigen Befehl:

```php
$store->from(Order::class)
    ->where(fn(Order $o) => $o->total > 5000)
    ->update(fn(Order $o) => ['total' => $o->total - 500]);
```

### Eine Liste ändern

Zwei Requests, die dasselbe Dokument laden, seiner Liste ein Element hinzufügen und es speichern, verlieren eines der Elemente: Der zweite schreibt die Liste so, wie er sie gelesen hat. Mit `update()` ändert der Server die Liste, und beide Elemente sind da:

```php
$orders = $store->from(Order::class)->where(fn(Order $o) => $o->customer === $ada);

$orders->update(fn(Order $o) => ['tags' => [...$o->tags, 'gift']]);
$orders->update(fn(Order $o) => ['tags' => array_values(array_filter($o->tags, fn(string $t) => $t !== 'new'))]);
```

Verwende es für eine Liste, die mehrere Requests ändern. Andernfalls sorgt ein `#[Version]` am Dokument dafür, dass der zweite Request eine `StaleEntityException` wirft.

### Transaktionen

```php
$store->transaction(function (DocumentStore $store) use ($order): void {
    $store->delete($order);
    $store->from(Customer::class)->where(fn(Customer $c) => $c->country === 'BE')->update(fn(Customer $c) => ['country' => 'FR']);
});
```

- Wirft die Closure eine Exception, wird alles abgebrochen. MongoDB hat keine Savepoints: Ein Fehler in einer verschachtelten Transaktion bricht auch die äußere ab.
- Zwei Transaktionen, die dasselbe Dokument ändern, warten nicht aufeinander: Die zweite wirft eine `Eyrie\Exception\WriteConflictException`. Führe sie von Anfang an erneut aus, mit neu geladenen Dokumenten.

## Abfragen

Die Operatoren sind die einer Abfrage auf Entitäten: `where()`, `orderBy()`, `select()`, `groupBy()`, `take()`, `page()`, `count()`, die Aggregate. Siehe [Abfragen schreiben](queries.md).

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

Eine Liste wird mit `array_any()`, `array_all()`, `in_array()` und `count()` gelesen und mit `array_filter()`, `array_map()` und `array_sum()` berechnet:

```php
$totals = $store->from(Order::class)
    ->select(fn(Order $o) => array_sum(array_map(fn(Line $l) => $l->price * $l->quantity, $o->lines)))
    ->toList();
```

`toCommand()` liefert den Befehl, ohne ihn auszuführen, wie es `toSql()` tut. Ein Wert wird immer als Wert verglichen: Ein Formular, das `['$ne' => '']` sendet, kann die Abfrage nicht verändern.

### Die Elemente einer Liste

`elements()` fragt die Elemente selbst ab, statt der Dokumente, die sie enthalten. Die folgenden Closures können das Dokument als zweiten Parameter erhalten:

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

### Was sich von den Entitäten unterscheidet

| | Entitäten | Dokumente |
|---|---|---|
| Reihenfolge von `null` | zuletzt | zuerst, wie in den Indizes von MongoDB |
| `mb_strtolower()` | überall | nur im Vergleich mit einem Text oder in `str_contains()`, `str_starts_with()` und `str_ends_with()`: MongoDB ändert die Groß- und Kleinschreibung nur bei ASCII-Buchstaben |
| Eine Eigenschaft eines anderen Objekts | per Join | bei einem anderen Dokument abgelehnt: siehe [unten](#referenzen) |
| Was keine Closure hat | `fromSql()` | `fromPipeline()` |
| `forUpdate()`, `link()`, `call()`, `#[Check]`, `#[Trigger]` | ja | nein |

Die übrigen [Übersetzungsregeln](translation.md) gelten, auch die für [Null-Werte](translation.md#null-werte). Eine Closure, die nicht übersetzt werden kann, wirft eine Exception, und die [PHPStan-Regel](code-tools.md#phpstan) meldet sie.

## Referenzen

Ein Dokument verweist mit dessen Schlüssel auf ein anderes. `include()` lädt es, mit einer weiteren Abfrage je Referenz, unabhängig von der Anzahl der Dokumente:

```php
$withCustomers = $store->from(Order::class)
    ->include(fn(Order $o) => $o->customer)
    ->toList();

$customers = $store->from(Customer::class)
    ->include(fn(Customer $c) => array_filter($c->orders, fn(Order $o) => $o->total > 10000))
    ->toList();
```

Eine Referenz, die nicht eingeschlossen ist, enthält nur ihren Schlüssel: Das Lesen einer anderen Eigenschaft wirft eine Exception. `$store->reference(Customer::class, $id)` erzeugt eine ohne Abfrage.

Eine Bedingung liest den Schlüssel einer Referenz (`$o->customer->id`, `$o->customer === $ada`) und sonst nichts: MongoDB würde jedes Dokument verknüpfen, bevor es filtert. Frage zuerst die andere Collection ab, deren Schlüssel dann gesendet werden:

```php
$french = $store->from(Customer::class)->where(fn(Customer $c) => $c->country === 'FR');

$theirOrders = $store->from(Order::class)
    ->where(fn(Order $o) => in_array($o->customer, $french->toList(), true))
    ->toList();
```

Wenn die meisten Abfragen ihn brauchen, bette den Wert in das Dokument ein oder verwende die Entitäten. MongoDB hat keine Fremdschlüssel: Eine Referenz auf ein gelöschtes Dokument wird als `null` geladen oder wirft eine Exception, wenn die Eigenschaft nicht `null` sein kann.

## Indizes

Es gibt keine Migrationen. `#[Index]` und `#[Unique]` beschreiben die Indizes, an einer Eigenschaft oder an der Klasse für mehrere Eigenschaften. Sie können durch eingebettete Objekte und Listen gehen: `#[Index('lines.sku')]`. Zwei Befehle vergleichen sie mit der Datenbank:

| Befehl | Was er tut |
|---|---|
| `eyrie:indexes:check` | Listet die fehlenden oder abweichenden Indizes auf und schlägt fehl, wenn es welche gibt: Führe ihn in der CI aus. Diejenigen, die kein Dokument deklariert, etwa ein Textindex, werden aufgelistet, ohne dass er fehlschlägt. |
| `eyrie:indexes:create` | Erstellt die fehlenden: Führe ihn beim Deployment aus. |

Eyrie entfernt oder ersetzt nie einen Index: Der Befehl gibt aus, was auszuführen ist. Ein eindeutiger Index auf einer Eigenschaft, die `null` sein kann, lässt die Dokumente ohne Wert aus, sodass mehrere keinen haben können.

Ohne Framework gibst du sie aus [`eyrie.php`](migrations.md#ohne-framework) zurück, allein oder in einem Array mit den Migrationen, und führst dann `vendor/bin/eyrie indexes:check` aus:

```php
use Eyrie\Document\Indexes;

return new Indexes($store, [__DIR__.'/src']);
```

- **`page()`** benötigt einen Index auf den sortierten Eigenschaften, gefolgt vom Schlüssel, wie `#[Index('createdAt', 'id')]` oben: Die letzte Seite ist dann so schnell wie die erste.
- **Ein Index einer Liste** dient auch `array_any()`, `in_array()` und `elements()`.
- **Eine berechnete Bedingung kann keinen Index verwenden,** wie `$o->total * 2 > 100`, und der Vergleich zweier Felder ebenso wenig. In einer Bedingung mit beidem verwendet ihn der einfache Teil weiterhin.

## Tenants, Soft Delete und Filter

`#[Tenant]`, `#[SoftDelete]` und die Filter funktionieren [wie bei den Entitäten](soft-delete-and-tenants.md), mit denselben Methoden: `forTenant()`, `allTenants()`, `softDelete()`, `restore()`, `withDeleted()`, `filtered()`. Ein Unterschied: Der Index eines `#[Unique]` hat kein `where:` und enthält auch die gelöschten Dokumente.

## Stufen einer Aggregation

`fromPipeline()` geht von den Stufen einer [Aggregation][aggregation] aus, für alles, was keine Closure hat, wie eine Suche oder ein Graph. Alle Operatoren gelten für die Dokumente, die sie zurückgeben:

```php
$sample = $store->fromPipeline(Order::class, [['$sample' => ['size' => 100]]])
    ->where(fn(Order $o) => $o->total > 1000)
    ->toList();
```

Schreibe nie einen Wert aus einem Request als Schlüssel einer Stufe: MongoDB würde ihn als Operator ausführen. Umschließe ihn in einem Wert: `['$literal' => $value]`.

## Den Cache vorwärmen

Die Closures werden einmal übersetzt, wie die der Entitäten. `cache:warmup` (Symfony) und `eyrie:warm` (Laravel) übersetzen beide. Ohne Framework rufst du beim Deployment `$store->warm([__DIR__.'/src'])` auf: siehe [Cache und Runtimes](runtimes.md#ohne-framework).

## Nicht verfügbar

Joins (`$lookup`), `Decimal128`, die Validierung durch den Server, Change Streams, verschlüsselte Felder sowie Text-, Vektor-, Geo- und ablaufende Indizes. Die Datenbanken, die MongoDB nachahmen, wie Amazon DocumentDB, werden nicht getestet.

Siehe die [API-Referenz](../api/documents.md) und [ADR 0025][adr-0025] für die Messungen hinter diesen Entscheidungen.

[extension]: https://www.php.net/manual/en/mongodb.installation.php
[aggregation]: https://www.mongodb.com/docs/manual/aggregation/
[adr-0025]: https://github.com/Ostrel-php/Eyrie/blob/main/docs/adr/0025-document-mapper.md
