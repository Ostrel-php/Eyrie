---
title: Relazioni
description: Mappa le relazioni tra entità, navigale nelle query e caricale.
source_blob: 7f1312b324c9
---

Eyrie mappa le relazioni many-to-one, one-to-many, one-to-one e many-to-many. Le query le navigano con semplice PHP, e `include()` le carica.

## Mappare le relazioni

```php
use Eyrie\Mapping\Entity;
use Eyrie\Mapping\ReferencedBy;

#[Entity(table: 'orders')]
final class Order
{
    public int $id;
    public int $amount;
    public User $user;
}

#[Entity(table: 'users')]
final class User
{
    public int $id;
    public string $email;
    public ?Country $country;

    /** @var list<Order> */
    #[ReferencedBy(Order::class, 'user')]
    public array $orders;
}
```

- **Many-to-one:** una proprietà tipizzata con un'entità. La sua colonna è il nome della proprietà in snake case seguito da `_id`: `user_id`, `country_id`. `#[ForeignKey('owner_id')]` imposta un'altra colonna. Un tipo nullable, come `?Country`, mappa una colonna nullable.
- **One-to-many:** una proprietà `array` con `#[ReferencedBy]`, che indica l'entità della collezione e la sua proprietà many-to-one che punta indietro.
- **Chiave primaria:** la proprietà `id`, o la proprietà marcata con `#[PrimaryKey]`.

Gli altri due tipi di relazioni:

```php
#[Entity(table: 'users')]
final class User
{
    // ...

    #[ReferencedBy(Profile::class, 'user')]
    public ?Profile $profile;

    /** @var list<Tag> */
    #[LinkedBy(Tag::class, table: 'user_tags')]
    public array $tags;
}
```

- **One-to-one:** l'entità che contiene la chiave esterna la mappa come una relazione many-to-one, qui `public User $user;` in `Profile`. L'altra ha una proprietà nullable con `#[ReferencedBy]`, che indica quella proprietà.
- **Many-to-many:** una proprietà `array` con `#[LinkedBy]`, che indica l'entità della collezione e la tabella di collegamento. Le colonne di questa tabella sono i nomi delle classi in snake case seguiti da `_id`: `user_id`, `tag_id`. `column:` e `targetColumn:` ne definiscono altre. Una tabella di collegamento che contiene più delle due chiavi viene mappata come entità.

Una sola chiave esterna basta per navigare una relazione in entrambe le direzioni: la proprietà tipizzata da un lato, `#[ReferencedBy]` dall'altro. Due entità possono anche avere ciascuna una chiave esterna verso l'altra, con una proprietà tipizzata in ognuna: sono allora due relazioni indipendenti, la cui coerenza non è garantita da nulla, e una delle due deve essere nullable per inserire la prima riga.

### Chiavi primarie composte

`#[PrimaryKey]` su più proprietà forma una chiave composta. Una proprietà tipizzata con un'entità può farne parte, o essere l'unica, il che è adatto a una tabella di collegamento con altre colonne:

```php
#[Entity(table: 'order_lines')]
final class OrderLine
{
    public function __construct(
        #[PrimaryKey]
        public private(set) Order $order,
        #[PrimaryKey]
        public private(set) Product $product,
        public int $quantity,
    ) {
    }
}

$line = $db->from(OrderLine::class)->first();
echo $line->product->id;   // known without include()
$db->delete($db->reference(OrderLine::class, ['order' => 42, 'product' => 7]));
```

Le relazioni della chiave vengono caricate come [riferimenti](writes.md): la loro chiave è nota, e `include()` carica il resto.

Una relazione verso un'entità di questo tipo ha una colonna per ognuna di quelle della sua chiave:

```php
#[Entity(table: 'shipments')]
final class Shipment
{
    public private(set) int $id;
    public OrderLine $line;           // line_order_id, line_product_id

    #[ForeignKey(['order' => 'old_order_id', 'product' => 'old_product_id'])]
    public ?OrderLine $replacement;
}
```

`#[ForeignKey]` dà altri nomi, per proprietà della chiave. Due relazioni possono condividere una colonna, come un `tenant_id` che inizia ogni chiave: viene scritta una volta, e due valori diversi vengono rifiutati. Una chiave memorizzata in un tipo particolare, come `uuid`, lo dichiara con `#[Column(type: 'uuid')]`.

## Navigare nelle query

Una closure segue una relazione verso una sola entità con `->` o `?->`. Eyrie aggiunge un `LEFT JOIN` per ogni relazione del percorso:

```php
$db->from(Order::class)->where(fn(Order $o) => $o->user->country?->code === 'GB');
```

Più closure che navigano la stessa relazione condividono un solo join. `$u->country === null` confronta la colonna `country_id`.

Una collezione si legge con le funzioni sugli array di PHP:

| PHP | Significato | SQL |
|---|---|---|
| `array_any($u->orders, fn(Order $o) => $o->amount > 100)` | Almeno un ordine soddisfa la condizione | `EXISTS (...)` |
| `array_all($u->orders, fn(Order $o) => $o->amount < 100)` | Ogni ordine soddisfa la condizione, oppure non ce n'è nessuno | `NOT EXISTS (...)` |
| `count($u->orders)` | Numero di ordini | `(SELECT COUNT(*) ...)` |

La closure passata ad `array_any()` e `array_all()` può leggere le entità che la circondano:

```php
$db->from(User::class)->where(fn(User $u) => array_any($u->orders, fn(Order $o) => $o->amount > $u->age));
```

Le relazioni possono essere usate anche in `orderBy()` e `select()`:

```php
$db->from(User::class)->select(fn(User $u) => ['email' => $u->email, 'orders' => count($u->orders)]);
```

Una relazione si confronta con un'entità, o con un riferimento, tramite la chiave primaria:

```php
$db->from(Order::class)->where(fn(Order $o) => $o->user === $user);
$db->from(Order::class)->where(fn(Order $o) => in_array($o->user, $users, true));
```

## Caricare le relazioni

Eyrie non carica mai una relazione di sua iniziativa. Una relazione non caricata resta non inizializzata, anche con un valore predefinito, e leggerla solleva un `Error`: una query nascosta per ogni entità (il problema "N+1") non può verificarsi.

`include()` carica le relazioni insieme alle entità:

```php
// One query: the user and the country are joined
$orders = $db->from(Order::class)->include(fn(Order $o) => $o->user->country)->toList();

// Two queries: the users, then all their orders at once
$users = $db->from(User::class)->include(fn(User $u) => $u->orders)->toList();

// Several relations
$users = $db->from(User::class)->include(fn(User $u) => [$u->orders, $u->country])->toList();
```

Una collezione viene caricata da una seconda query, `WHERE user_id = ANY(...)`, ordinata per chiave primaria, qualunque sia il numero di utenti. Una relazione many-to-one mancante vale `null`.

`include()` viene ignorato da `select()`, che legge solo le colonne che le servono.

Per attraversare una collezione, passa una seconda closure: parte dalle entità raggiunte dalla prima, e così via.

```php
// Three queries: the tags, their users, and the orders of these users
$tags = $db->from(Tag::class)->include(fn(Tag $t) => $t->users, fn(User $u) => $u->orders)->toList();
```

Ogni collezione richiede una query in più, qualunque sia il numero di entità. Per caricare più relazioni dalla stessa collezione, restituisci un array o chiama `include()` più volte: la collezione viene caricata una sola volta.

Per caricare una parte di una collezione, filtrala con `array_filter()`. La condizione può usare le relazioni delle sue entità, ma non il proprietario della collezione:

```php
$users = $db->from(User::class)->include(fn(User $u) => array_filter($u->orders, fn(Order $o) => $o->amount > 100))->toList();
```

## Limiti attuali

- Una relazione many-to-many non può collegare un'entità la cui chiave primaria è composta, o è a sua volta una relazione: dichiara la sua tabella di collegamento come un'entità.
- Un'entità correlata condivisa da più righe, o da più collezioni, è un oggetto diverso in ciascuna di esse.
