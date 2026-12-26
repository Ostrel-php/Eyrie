---
title: Relazioni
description: Mappare le relazioni tra entità, navigarle nelle query e caricarle.
source_blob: f653966c217a
---

Eyrie mappa relazioni many-to-one, one-to-many, one-to-one e many-to-many. Le query le navigano con semplice PHP, e `include()` le carica.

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

`Country` è un'altra entità, con un `id` e un `code`.

- **Many-to-one:** una proprietà tipizzata con un'entità. La sua colonna è il nome della proprietà in snake case seguito da `_id`: `user_id`, `country_id`. `#[ForeignKey('owner_id')]` imposta un'altra colonna. Un tipo nullable, come `?Country`, mappa una colonna nullable.
- **One-to-many:** una proprietà `array` con `#[ReferencedBy]`, che nomina l'entità della collezione e la sua proprietà many-to-one che punta all'indietro.
- **Chiave primaria:** la proprietà `id`, o la proprietà marcata con `#[PrimaryKey]`. Un'entità priva di entrambe lancia una `Eyrie\Exception\MappingException` (`User has no primary key: add an $id property or mark one with #[PrimaryKey]`).

Il mapping di una classe viene letto e verificato la prima volta che Eyrie la usa, in una query o in una scrittura: una relazione errata lancia una `Eyrie\Exception\MappingException` in quel momento. La [regola PHPStan](code-tools.md#phpstan) ed `eyrie:lint` la segnalano prima, dove una query usa l'entità. Gli attributi sono descritti nel [riferimento del mapping](../api/mapping.md).

Gli altri due tipi di relazioni:

```php
use Eyrie\Mapping\Entity;
use Eyrie\Mapping\LinkedBy;
use Eyrie\Mapping\ReferencedBy;

#[Entity(table: 'profiles')]
final class Profile
{
    public int $id;
    public User $user;
}

#[Entity(table: 'tags')]
final class Tag
{
    public int $id;
    public string $name;

    /** @var list<User> */
    #[LinkedBy(User::class, table: 'user_tags')]
    public array $users;
}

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

- **One-to-one:** l'entità che contiene la chiave esterna la mappa come una relazione many-to-one, qui `public User $user;` in `Profile`. L'altra ha una proprietà nullable con `#[ReferencedBy]`, che nomina quella proprietà. La migrazione generata rende univoco l'indice della chiave esterna, in modo che un utente abbia un solo profilo: vedi [Migrazioni](migrations.md#descrivere-le-tabelle).
- **Many-to-many:** una proprietà `array` con `#[LinkedBy]`, che nomina l'entità della collezione e la tabella di collegamento. Le colonne di questa tabella sono i nomi delle classi in snake case seguiti da `_id`: `user_id`, `tag_id`. `column:` e `targetColumn:` ne impostano altre. Una tabella di collegamento che contiene più delle due chiavi viene mappata come entità. La stessa tabella può essere mappata da entrambi i lati, come `$users` in `Tag` sopra.

Una sola chiave esterna basta per navigare una relazione in entrambe le direzioni: la proprietà tipizzata da un lato, `#[ReferencedBy]` dall'altro. Due entità possono anche contenere una chiave esterna l'una verso l'altra, con una proprietà tipizzata in ciascuna: sono due relazioni indipendenti, che nulla mantiene coerenti, e una di esse deve essere nullable per inserire la prima riga.

### Chiavi primarie composte

`#[PrimaryKey]` su più proprietà crea una chiave composta. Una proprietà tipizzata con un'entità può esserne una, o l'unica, il che si adatta a una tabella di collegamento con più colonne:

```php
use Eyrie\Mapping\Entity;
use Eyrie\Mapping\PrimaryKey;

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

Le relazioni della chiave vengono caricate come [riferimenti](writes.md#fare-riferimento-a-unentità-senza-caricarla): la loro chiave è nota, e `include()` carica il resto.

Una relazione verso un'entità di questo tipo ha una colonna per ciascuna delle sue chiavi:

```php
use Eyrie\Mapping\Entity;
use Eyrie\Mapping\ForeignKey;

#[Entity(table: 'shipments')]
final class Shipment
{
    public private(set) int $id;
    public OrderLine $line;           // line_order_id, line_product_id

    #[ForeignKey(['order' => 'old_order_id', 'product' => 'old_product_id'])]
    public ?OrderLine $replacement;
}
```

`#[ForeignKey]` fornisce altri nomi, per proprietà della chiave. Due relazioni possono condividere una colonna, come un `tenant_id` che apre ogni chiave: viene scritta una sola volta, e due valori diversi vengono rifiutati. Una chiave salvata in un tipo speciale, come `uuid`, lo dichiara con `#[Column(type: 'uuid')]`.

## Navigare nelle query

Una closure segue una relazione verso un'entità con `->` o `?->`. Eyrie aggiunge un `LEFT JOIN` per ogni relazione del percorso:

```php
$db->from(Order::class)->where(fn(Order $o) => $o->user->country?->code === 'GB');
```

Più closure che navigano la stessa relazione condividono un solo join. `$u->country === null` confronta la colonna `country_id`.

`->` e `?->` producono lo stesso `LEFT JOIN`. Quando la riga correlata manca, le sue proprietà sono `NULL` in SQL, così come `?->` restituisce `null` in PHP. Scrivi `?->` su una relazione nullable, come `$u->country?->code`, in modo che la closure mantenga il suo significato in PHP e l'analisi statica la accetti. Le regole di `null` sono in [Regole di traduzione](translation.md#valori-null).

Una collezione si legge con le funzioni sugli array di PHP:

| PHP | Significato | SQL |
|---|---|---|
| `array_any($u->orders, fn(Order $o) => $o->amount > 100)` | Almeno un ordine corrisponde | `EXISTS (...)` |
| `array_all($u->orders, fn(Order $o) => $o->amount < 100)` | Ogni ordine corrisponde, o non ce n'è nessuno | `NOT EXISTS (...)` |
| `count($u->orders)` | Numero di ordini | `(SELECT COUNT(*) ...)` |

La closure passata ad `array_any()` e `array_all()` può leggere le entità che la circondano:

```php
$db->from(User::class)->where(fn(User $u) => array_any($u->orders, fn(Order $o) => $o->amount > $u->age));
```

Le relazioni possono essere usate anche in `orderBy()` e `select()`:

```php
$db->from(User::class)->select(fn(User $u) => ['email' => $u->email, 'orders' => count($u->orders)]);
```

Una relazione viene confrontata con un'entità, o un riferimento, per chiave primaria:

```php
$db->from(Order::class)->where(fn(Order $o) => $o->user === $user);
$db->from(Order::class)->where(fn(Order $o) => in_array($o->user, $users, true));
```

## Caricare le relazioni

Eyrie non carica mai una relazione di sua iniziativa. Una relazione che non viene caricata resta non inizializzata, anche quando ha un valore predefinito o è nullable. Leggerla lancia un `Error` di PHP, `Typed property User::$country must not be accessed before initialization`: una query nascosta per ogni entità (il problema "N+1") non può verificarsi.

`include()` carica le relazioni insieme alle entità:

```php
// One query: the user and the country are joined
$orders = $db->from(Order::class)->include(fn(Order $o) => $o->user->country)->toList();

// Two queries: the users, then all their orders at once
$users = $db->from(User::class)->include(fn(User $u) => $u->orders)->toList();

// Several relations
$users = $db->from(User::class)->include(fn(User $u) => [$u->orders, $u->country])->toList();
```

Una collezione viene caricata da una seconda query, `WHERE user_id = ANY(?)` su PostgreSQL e `WHERE user_id IN (...)` sugli altri database, qualunque sia il numero di utenti. È ordinata per chiave primaria, a meno che abbia un [ordine](#collezioni-ordinate-e-indicizzate). Una relazione many-to-one mancante è `null`.

`include()` viene ignorato da `select()`, che legge solo le colonne di cui ha bisogno.

Per attraversare una collezione, fornisci una seconda closure: parte dalle entità raggiunte dalla prima, e così via.

```php
// Three queries: the tags, their users, and the orders of these users
$tags = $db->from(Tag::class)->include(fn(Tag $t) => $t->users, fn(User $u) => $u->orders)->toList();
```

Ogni collezione richiede una query in più, qualunque sia il numero di entità. Per caricare più relazioni dalla stessa collezione, restituisci un array, o chiama `include()` più volte: la collezione viene caricata una sola volta.

Per caricare una parte di una collezione, filtrala con `array_filter()`. La condizione può usare le relazioni delle sue entità, e non il proprietario della collezione:

```php
$users = $db->from(User::class)->include(fn(User $u) => array_filter($u->orders, fn(Order $o) => $o->amount > 100))->toList();
```

## Collezioni ordinate e indicizzate

`orderBy:` dà l'ordine di una collezione, e `indexBy:` le sue chiavi, su `#[ReferencedBy]` e `#[LinkedBy]`:

```php
use Eyrie\Mapping\Entity;
use Eyrie\Mapping\LinkedBy;
use Eyrie\Mapping\ReferencedBy;

#[Entity(table: 'products')]
final class Product
{
    public int $id;

    /** @var list<Picture> */
    #[ReferencedBy(Picture::class, 'product', orderBy: ['position' => \SortDirection::Ascending])]
    public array $pictures;

    /** @var array<string, Translation> per locale */
    #[ReferencedBy(Translation::class, 'product', indexBy: 'locale')]
    public array $translations;

    /** @var array<string, Category> per nome */
    #[LinkedBy(Category::class, table: 'product_categories', orderBy: ['name' => \SortDirection::Ascending], indexBy: 'name')]
    public array $categories;
}

$product = $db->from(Product::class)->include(fn(Product $p) => [$p->pictures, $p->translations])->first();
$product->translations['fr']->title;
```

- **`orderBy`:** proprietà dell'entità della collezione, ciascuna con un `\SortDirection`, l'enum di PHP 8.6 (disponibile su PHP 8.4 e 8.5 tramite `symfony/polyfill-php86`). Una proprietà di un oggetto valore è indicata dal suo percorso, come `'price.amount'`. Segue la chiave primaria, così che due caricamenti diano lo stesso ordine. I valori `null` vengono per ultimi in ordine crescente, come in [`orderBy()`](queries.md#ordinare).
- **`indexBy`:** una proprietà dell'entità della collezione, o il percorso di una in un oggetto valore: un `int`, una `string` o un enum con valore, che non può essere nulla. I suoi valori sono le chiavi dell'array; per un enum, la chiave è il suo valore. Due entità di una collezione con la stessa chiave lanciano una `Eyrie\Exception\LogicException`: aggiungi un `#[Unique]` sulla proprietà e sulla chiave esterna, così che il database le rifiuti prima.

Entrambi si applicano alle collezioni caricate da `include()`, anche con `array_filter()`. Una proprietà sconosciuta, una relazione, o una chiave che può essere nulla lancia una `Eyrie\Exception\MappingException` quando una query include la collezione, e viene segnalata prima dalla [regola di PHPStan, `eyrie:lint`](code-tools.md#phpstan) e `eyrie:schema:check`. In una query, `array_any()`, `array_all()` e `count()` leggono una collezione indicizzata come qualsiasi altra.

## Limiti attuali

- Una relazione many-to-many non può collegare un'entità la cui chiave primaria è composta, o è essa stessa una relazione: mappa la sua tabella di collegamento con un'entità.
- Un'entità correlata condivisa da più righe, o da più collezioni, è un oggetto diverso in ciascuna di esse.
