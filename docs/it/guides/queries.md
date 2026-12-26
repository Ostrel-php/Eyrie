---
title: Scrivere query
description: Filtrare, ordinare, paginare, proiettare, raggruppare e bloccare righe con Eyrie.
source_blob: f2ef157e84c5
---

Una query inizia con `$db->from(Entity::class)` e concatena operatori. Ogni operatore restituisce una nuova query, e lascia invariata quella su cui è stato chiamato: una query può essere conservata e riutilizzata come base.

```php
use App\Entity\User;
use App\Entity\UserStatus;
use Eyrie\Database;

$active = $db->from(User::class)->where(fn(User $u) => $u->status === UserStatus::Active);

$recent = $active->orderByDescending(fn(User $u) => $u->createdAt)->take(10);
$adults = $active->where(fn(User $u) => $u->age >= 18);
```

`$db` è l'`Eyrie\Database` creato in [Per iniziare](../getting-started.md#creare-loggetto-database). `$query->entity()` restituisce la classe che una query legge, come `User::class`. Ogni metodo è elencato nel [riferimento dell'API](../api/query.md).

## Le entità di questa pagina

Gli esempi usano queste entità. Le altre, come `Product` o `Job`, sono semplici entità con le proprietà che l'esempio legge.

```php
namespace App\Entity;

use Eyrie\Mapping\Entity;
use Eyrie\Mapping\ReferencedBy;

enum UserStatus: string
{
    case Active = 'active';
    case Disabled = 'disabled';
}

#[Entity(table: 'countries')]
final class Country
{
    public int $id;
    public string $code;
}

#[Entity(table: 'users')]
final class User
{
    public int $id;
    public string $email;
    public string $firstName;
    public string $lastName;
    public int $age;
    public UserStatus $status;
    public ?Country $country;
    public \DateTimeImmutable $createdAt;

    /** @var list<Order> */
    #[ReferencedBy(Order::class, 'user')]
    public array $orders;
}

#[Entity(table: 'orders')]
final class Order
{
    public int $id;
    public int $amount;
    public User $user;
    public \DateTimeImmutable $placedAt;
}
```

[Relazioni](relations.md) spiega come vengono mappate `$country`, `$user` e `$orders`.

## Quando viene eseguita la query

Costruire una query non esegue alcun SQL. Gli operatori (`where()`, `orderBy()`, `select()`, `include()`...) registrano soltanto ciò che la query deve fare. L'SQL viene eseguito quando viene chiamato un metodo terminale:

| Metodo terminale | Esegue |
|---|---|
| `toList()`, `first()` | Una `SELECT` dei risultati |
| `foreach ($query as $result)` | Una `SELECT` letta a blocchi |
| `page()` | Una `SELECT` di una pagina |
| `count()`, `any()`, `sum()`, `average()`, `min()`, `max()` | Una `SELECT` di un solo valore |
| `delete()`, `update()`, `softDelete()` | Una `DELETE` o un `UPDATE` delle righe corrispondenti |

Anche le closure vengono tradotte in SQL in quel momento: una closure che non può essere tradotta lancia una `Eyrie\Exception\UntranslatableExpression` quando la query viene eseguita per la prima volta, non quando viene chiamato `where()`. `toSql()` traduce senza eseguire, e PHPStan o `eyrie:lint` segnalano l'errore prima che il codice venga eseguito (vedi [Regole di traduzione](translation.md#errori)). [Concetti](concepts.md) spiega questo ciclo di vita.

## Filtrare

`where()` riceve una closure con un parametro, l'entità, che restituisce una condizione. Più `where()` vengono combinati con `AND`:

```php
$db->from(User::class)
    ->where(fn(User $u) => $u->age >= $min)
    ->where(fn(User $u) => str_ends_with($u->email, '@example.com'));
```

Per `OR`, scrivi `||` in una sola closure. Ciò che non dipende dall'entità viene deciso da PHP, il che rende un filtro facoltativo: senza ricerca, la seconda riga non filtra nulla.

```php
->where(fn(User $u) => $u->age < 18 || $u->status === UserStatus::Disabled)
->where(fn(User $u) => $search === null || str_contains($u->email, $search))
```

Quando il numero di condizioni è noto solo a runtime, `array_any()` ripete una condizione per ogni elemento di una lista con `OR`, e `array_all()` con `AND`:

```php
->where(fn(Product $p) => array_any($words, fn(string $w) => str_contains($p->name, $w)))
// WHERE (name LIKE ? OR name LIKE ?)
```

Le variabili usate dalla closure vengono lette quando la query viene eseguita, e inviate come parametri SQL: non vengono mai concatenate nell'SQL.

Ciò che una closure può contenere, e l'SQL in cui si trasforma, è elencato in [Regole di traduzione](translation.md).

## Ordinare

`orderBy()` ordina in ordine crescente, `orderByDescending()` in ordine decrescente. Ogni chiamata aggiunge una chiave di ordinamento:

```php
$db->from(User::class)
    ->orderByDescending(fn(User $u) => $u->createdAt)
    ->orderBy(fn(User $u) => strtolower($u->email));
```

I valori `null` vengono per ultimi in ordine crescente e per primi in ordine decrescente, su ogni database, come su PostgreSQL.

`orderBy()` accetta anche un `SortDirection`, l'enum di PHP 8.6, disponibile su PHP 8.4 e 8.5 tramite `symfony/polyfill-php86`:

```php
->orderBy(fn(User $u) => $u->age, \SortDirection::Descending)
```

Senza `orderBy()`, il database restituisce le righe in un ordine qualsiasi, che può cambiare da un'esecuzione all'altra.

## Paginare

`skip()` e `take()` si traducono in `OFFSET` e `LIMIT`:

```php
$page = $db->from(User::class)->orderBy(fn(User $u) => $u->id)->skip(40)->take(20)->toList();
```

`page()` legge una pagina tramite cursore: inizia dopo l'ultima riga della pagina precedente, che il database trova in un indice. Una pagina in fondo alla lista è veloce quanto la prima, mentre `OFFSET` legge ogni riga che la precede.

```php
$page = $db->from(User::class)
    ->orderByDescending(fn(User $u) => $u->createdAt)
    ->page(20, $cursor);

$page->items;    // the users of the page
$page->next;     // cursor of the next page, null on the last one
$page->previous; // cursor of the previous page, null on the first one
```

`page()` restituisce un [`Eyrie\Page`](../api/page.md). La prima pagina non riceve alcun cursore, o `null`. La chiave primaria chiude l'ordinamento: due utenti creati nello stesso momento non sono mai su due pagine. Un indice sulle colonne ordinate, poi sulla chiave primaria, serve la query.

`page()` lancia:

- una `Eyrie\Exception\InvalidCursorException` quando il cursore è malformato, o è stato costruito per una query con un altro ordinamento: rispondi con un errore 400;
- una `Eyrie\Exception\InvalidArgumentException` quando la dimensione è inferiore a 1;
- una `Eyrie\Exception\LogicException` quando la query ha `take()`, `skip()` o `distinct()`.

Il cursore contiene i valori ordinati di una riga, in base64, che chiunque può leggere: non ordinare una pagina con cursore su un valore che deve restare privato.

## Proiezioni

`select()` legge solo le colonne che ti servono, e costruisce direttamente il risultato, senza creare entità.

In una classe, con argomenti posizionali o con nome:

```php
final readonly class UserSummary
{
    public function __construct(public int $id, public string $label)
    {
    }
}

$summaries = $db->from(User::class)
    ->select(fn(User $u) => new UserSummary($u->id, label: $u->firstName . ' ' . $u->lastName))
    ->toList();
```

In un array, o un solo valore:

```php
$rows = $db->from(User::class)->select(fn(User $u) => ['id' => $u->id, 'email' => $u->email])->toList();
$emails = $db->from(User::class)->select(fn(User $u) => $u->email)->toList();
```

Una proprietà selezionata così com'è mantiene il suo tipo PHP: una data è un `DateTimeImmutable`, una enum è un caso dell'enum. Un valore che non dipende dall'entità, come una variabile, viene passato al risultato senza passare dal database. `include()` viene ignorato con `select()`.

`distinct()` mantiene uno solo dei risultati uguali:

```php
$codes = $db->from(User::class)->select(fn(User $u) => $u->country?->code)->distinct()->toList();
```

## Contare e aggregare

Questi metodi eseguono la query e restituiscono un solo valore. Tengono conto di `where()`, `take()` e `skip()`:

| Metodo | Restituisce |
|---|---|
| `count()` | Il numero di righe. Dopo `distinct()`, il numero di risultati distinti |
| `any()`, `any(fn(Order $o) => ...)` | Se una riga corrisponde. La closure è una condizione aggiuntiva, come in `where()` |
| `sum(fn(Order $o) => $o->amount)` | La somma, `0` senza righe, come `array_sum([])` |
| `average(fn(Order $o) => $o->amount)` | La media come `float`, o `null` senza righe |
| `min(...)`, `max(...)` | Il valore più piccolo o più grande, o `null` senza righe. Una proprietà mantiene il suo tipo PHP, come una data |

La closure di `sum()`, `average()`, `min()` e `max()` deve restituire un solo valore. Un array o un oggetto lancia una `Eyrie\Exception\LogicException`.

## Raggruppare

`groupBy()` riceve la chiave dei gruppi, poi una closure che trasforma ogni gruppo in un risultato. Questa closure riceve la chiave e le righe del gruppo, e le aggrega con le funzioni di PHP:

```php
$totals = $db->from(Order::class)->groupBy(
    fn(Order $o) => $o->user->country?->code,
    fn(?string $country, array $orders) => [
        'country' => $country,
        'orders' => count($orders),
        'total' => array_sum(array_column($orders, 'amount')),
        'largest' => max(array_map(fn(Order $o) => $o->amount, $orders)),
    ],
)->toList();
// SELECT "t0.user.country"."code", COUNT(*), SUM(t0."amount"), MAX(t0."amount") FROM "orders" t0 ... GROUP BY 1 ORDER BY 1
```

| PHP | SQL |
|---|---|
| `count($rows)` | `COUNT(*)` |
| `array_sum(array_column($rows, 'amount'))` | `SUM(amount)` |
| `array_sum(array_map(fn($o) => ..., $rows))` | `SUM(...)` |
| `min(...)`, `max(...)` di `array_column()` o `array_map()` | `MIN(...)`, `MAX(...)` |

La closure del risultato mantiene il suo significato in PHP: dati gli stessi gruppi in memoria, restituisce gli stessi risultati.

`groupBy()` lancia una `Eyrie\Exception\LogicException` quando `orderBy()`, `take()` o `skip()` vengono prima di esso (si applicano ai gruppi: chiamali dopo), o quando la query ha `distinct()`, `forUpdate()` o `forShare()`.

### Più valori in una chiave

La closure della chiave può restituire un array. La closure del risultato legge i suoi valori dalla chiave:

```php
$byStatusAndCountry = $db->from(Order::class)->groupBy(
    fn(Order $o) => ['status' => $o->status, 'country' => $o->user->country?->code],
    fn(array $key, array $orders) => [
        'status' => $key['status'],
        'country' => $key['country'],
        'total' => array_sum(array_column($orders, 'amount')),
    ],
)->toList();
// ... GROUP BY 1, 2 ORDER BY 1, 2
```

I nomi sono facoltativi: con `[$o->status, $o->amount]`, lo stato è `$key[0]`. Il risultato restituisce i valori uno per uno, e non l'intera `$key`.

### Filtrare e ordinare i gruppi

`groupBy()` restituisce un [`Eyrie\Groups`](../api/groups.md). I suoi metodi si applicano ai gruppi, e le loro closure ricevono il risultato di ogni gruppo:

| Metodo | Fa |
|---|---|
| `where()` | Mantiene i gruppi il cui risultato corrisponde (`HAVING` in SQL) |
| `orderBy()`, `orderByDescending()` | Ordina i gruppi in base al loro risultato |
| `take()`, `skip()` | Mantiene i primi gruppi, o li esclude |
| `count()` | Esegue la query e restituisce il numero di gruppi |
| `toList()`, `first()` | Esegue la query e restituisce i risultati, o il primo o `null` |
| `toSql()` | Restituisce l'SQL e i suoi parametri, senza eseguire la query |

Un `where()` prima di `groupBy()` filtra le righe, un `where()` dopo filtra i gruppi:

```php
final readonly class Sales
{
    public function __construct(public string $product, public int $quantity)
    {
    }
}

$bestSellers = $db->from(OrderLine::class)
    ->where(fn(OrderLine $l) => $l->order->placedAt >= $start)
    ->groupBy(
        fn(OrderLine $l) => $l->product->name,
        fn(string $product, array $lines) => new Sales($product, array_sum(array_column($lines, 'quantity'))),
    )
    ->where(fn(Sales $s) => $s->quantity > 100)
    ->orderByDescending(fn(Sales $s) => $s->quantity)
    ->take(10)
    ->toList();
```

Una closure legge le chiavi di un array, i parametri promossi di un costruttore, o il parametro stesso per un solo valore. Senza `orderBy()`, e per risultati uguali, i gruppi sono ordinati per chiave.

Le date vengono raggruppate in base al testo di `format()`, nel fuso orario di PHP:

```php
$byMonth = $db->from(Order::class)->groupBy(
    fn(Order $o) => $o->placedAt->format('Y-m'),
    fn(string $month, array $orders) => ['month' => $month, 'total' => array_sum(array_column($orders, 'amount'))],
)->toList();
```

## Altre entità

Una closure può interrogare un'entità che nessuna relazione collega, con `where()`, poi `any()`, `count()`, `sum()`, `average()`, `min()` o `max()`. Anche la lista di un'altra query viene letta nella stessa istruzione:

```php
$db->from(User::class)->where(fn(User $u) => $db->from(Ban::class)->any(fn(Ban $b) => $b->email === $u->email));
// WHERE EXISTS (SELECT 1 FROM "bans" s1 WHERE (s1."email" = t0."email"))

$db->from(Product::class)->where(fn(Product $p) => $p->price > $db->from(Offer::class)->where(fn(Offer $o) => $o->sku === $p->sku)->max(fn(Offer $o) => $o->price));

$big = $db->from(Order::class)->where(fn(Order $o) => $o->amount > 1000)->select(fn(Order $o) => $o->user->id);
$db->from(User::class)->where(fn(User $u) => in_array($u->id, $big->toList(), true));
// WHERE t0."id" IN (SELECT ...)
```

Queste query interne vengono eseguite all'interno dell'SQL di quella esterna: `$big->toList()` non viene chiamato da solo. In memoria, queste closure eseguirebbero una query per ogni elemento, con lo stesso risultato.

## Entità da SQL grezzo

Alcune query non hanno una closure: una query ricorsiva su un albero, un `UNION`, una funzione finestra. `fromSql()` riceve il `SELECT`, e avvia una query sulle sue righe:

```php
$tree = $db->fromSql(Category::class, <<<'SQL'
    WITH RECURSIVE tree AS (
        SELECT * FROM categories WHERE id = ?
        UNION ALL
        SELECT c.* FROM categories c JOIN tree t ON c.parent_id = t.id
    )
    SELECT * FROM tree
    SQL, [$root->id]);

$tree->where(fn(Category $c) => $c->isPublished)->orderBy(fn(Category $c) => $c->name)->toList();
$tree->count();
```

Si applicano tutti gli operatori, compresi `include()`, `page()` e gli `update()` e `delete()` su insiemi di righe. Lo stesso vale per il [tenant, la cancellazione logica](soft-delete-and-tenants.md) e i [filtri](#filtri-per-ogni-query), che `fetchAll()` non conosce.

- **Le colonne:** il `SELECT` restituisce quelle della tabella dell'entità, con i loro nomi, come fa `SELECT *`. Le altre vengono ignorate.
- **I parametri** si scrivono `?`, e vengono convertiti come per [`fetchAll()`](database.md#sql-grezzo).
- **L'ordine** dell'SQL non viene mantenuto: usa `orderBy()`.
- **Il tenant e i filtri si applicano alle righe che l'SQL restituisce,** non alle tabelle che legge: una somma calcolata nell'SQL somma le righe di tutti i tenant, a meno che l'SQL contenga la condizione.
- **`forUpdate()` e `forShare()`** lanciano una `Eyrie\Exception\LogicException`: blocca le righe nell'SQL.
- Il preriscaldamento e PHPStan non verificano l'SQL.

## Filtrare e ordinare a runtime

Un filtro o un ordinamento scelto da un client, come un nome di campo in una query string, non è una closure scritta nel codice. `wherePath()` e `orderByPath()` ricevono invece il percorso di una proprietà:

```php
$query = $db->from(User::class)
    ->wherePath('age', '>=', 18)
    ->wherePath('email', 'startsWith', $search, ignoreCase: true)
    ->wherePath('country.code', 'in', ['FR', 'GB'])
    ->orderByPath('createdAt', \SortDirection::Descending);
```

Il percorso è un nome di proprietà, o più nomi separati da punti per seguire relazioni many-to-one. Viene verificato rispetto al mapping. Il valore viene sempre inviato come parametro.

| Operatore | Trova le righe in cui la proprietà |
|---|---|
| `=`, `<>` | È uguale, o diversa, dal valore |
| `<`, `<=`, `>`, `>=` | Si confronta con il valore |
| `in` | È uno dei valori di una lista |
| `startsWith`, `endsWith`, `contains` | Inizia con, termina con o contiene il testo |

`ignoreCase: true` confronta in minuscolo, e si applica solo a `startsWith`, `endsWith` e `contains`: viene ignorato con gli altri operatori. Le regole di `null` sono quelle di una closure: `wherePath('country.code', '=', null)` diventa `IS NULL`.

- Un operatore sconosciuto lancia una `Eyrie\Exception\InvalidArgumentException` quando viene chiamato `wherePath()`. Rispondi con un errore 400 quando l'operatore proviene da un client.
- Un percorso che non è una proprietà dell'entità, in `wherePath()` o `orderByPath()`, lancia una `Eyrie\Exception\MappingException` quando la query viene eseguita o viene chiamato `toSql()`.

Verifica i percorsi che un client può usare rispetto a una tua lista prima di passarli: altrimenti qualsiasi proprietà mappata può essere letta.

## Soft delete e tenant

`#[SoftDelete]` nasconde le righe eliminate, e `#[Tenant]` limita ogni query alle righe di un tenant. Entrambi si applicano alle query di questa pagina senza alcuna chiamata: le righe che nascondono vengono escluse dalle query, dai join, dalle sottoquery e dalle collezioni. [Soft delete e tenant](soft-delete-and-tenants.md) descrive le loro regole per letture e scritture, con `withDeleted()`, `onlyDeleted()`, `forTenant()` e `allTenants()`.

## Filtri per ogni query

Per altre condizioni che ogni query di un'entità deve avere, scrivi un filtro: una classe che implementa `Eyrie\Filter`, il cui `condition()` restituisce la closure di un'entità, o `null` per le entità che non filtra.

```php
use App\Entity\Customer;
use App\Entity\Invoice;
use App\Entity\Region;
use Eyrie\Filter;

final readonly class RegionFilter implements Filter
{
    public function __construct(private Region $region)
    {
    }

    public function condition(string $class): ?\Closure
    {
        return match ($class) {
            Invoice::class => fn(Invoice $i) => $i->region === $this->region,
            Customer::class => fn(Customer $c) => $c->region === $this->region,
            default => null,
        };
    }
}

$db = $db->filtered(new RegionFilter($region));
$db->from(Invoice::class)->toList();                         // WHERE t0."region_id" = ?
$db->unfiltered(RegionFilter::class)->from(Invoice::class);  // without it
```

`filtered()` restituisce una copia del database: quello fornito resta invariato, e la copia ne condivide la connessione e la transazione. Creala per ogni richiesta, a partire dall'utente corrente: un filtro conservato in un servizio condiviso passerebbe alla richiesta successiva in modalità worker. Le guide [Symfony](symfony.md#filtrare-in-base-allutente-corrente) e [Laravel](laravel.md#filtrare-in-base-allutente-corrente) mostrano dove.

Le condizioni vengono aggiunte alle query dell'entità, alle loro aggregazioni, pagine e gruppi, agli `update()` e `delete()` su insiemi di righe, e alle collezioni caricate da `include()`. Non vengono aggiunte a:

- `insert()`, `update()`, `delete()` e `upsert()` di entità, che scrivono gli oggetti forniti;
- `reference()`, `call()` e l'SQL grezzo.

Le condizioni raggiungono anche le entità filtrate che una query legge attraverso una relazione o una sottoquery:

- **Una collezione,** in `array_any()`, `array_all()` e `count()`, e una query su [un'altra entità](#altre-entità) in una closure: le righe nascoste non vengono né trovate né contate.
- **Una relazione che può essere nulla,** come `?Customer $customer`: un cliente nascosto viene letto come `null`, come lo sarebbe uno mancante. Una proiezione dà `null`, `include()` dà `null` alla proprietà, e una condizione confronta un `null`: `$i->customer?->name === 'Smith'` è falso, `$i->customer?->name !== 'Smith'` è vero.
- **Una relazione che non può essere nulla,** come `Customer $customer`: la riga che la legge viene esclusa, come farebbe un join interno. `$db->from(Invoice::class)->select(fn(Invoice $i) => $i->customer->name)` non restituisce alcun nome per le fatture di un cliente nascosto, e `include(fn(Invoice $i) => $i->customer)` esclude queste fatture. Anche `count()`, `any()` e gli altri metodi della stessa query le escludono.

La chiave esterna in sé è una colonna della fattura, che non nasconde nulla: `$i->customer->id`, `$i->customer === $customer` e `$i->customer === null` la leggono, anche per un cliente nascosto.

```php
$db = $db->filtered(new RegionFilter($region));
$db->from(Invoice::class)->where(fn(Invoice $i) => $i->customer->name === 'Smith')->toList();
// WHERE ("t0.customer"."name" = ?) AND (t0."region_id" = ?) AND ("t0.customer"."id" IS NULL OR ("t0.customer"."region_id" = ?))
```

Assegna il filtro a entrambe le entità, come fa `RegionFilter`, così che nessuna riga faccia riferimento a una nascosta. La condizione di un filtro non viene filtrata a sua volta: quando legge un'altra entità, come `fn(Customer $c) => $c->country->region === $this->region`, i filtri di `Country` non le vengono aggiunti.

- **Scrivere un'entità con una relazione nascosta:** `update()` lascia invariata la sua chiave esterna. Una copia dell'entità richiede `track()`: vedi [sotto](#aggiornare-la-copia-di-unentità-con-una-relazione-nascosta).
- **Una query dentro una closure** viene eseguita nell'SQL di quella che la contiene, con i suoi filtri: parti dalla stessa copia per entrambe. Una query interna con un filtro, o un tenant, che quella esterna non ha lancia una `Eyrie\Exception\LogicException`.

Su PostgreSQL, la [row-level security](soft-delete-and-tenants.md#cosa-non-viene-filtrato) verifica una condizione nel database stesso, anche per l'SQL grezzo e gli altri client.

Una condizione che non è una questione di sicurezza può anche essere scritta una volta e passata a `where()`:

```php
final class Invoices
{
    public static function unpaid(): \Closure
    {
        return static fn(Invoice $i) => null === $i->paidAt;
    }
}

$db->from(Invoice::class)->where(Invoices::unpaid())->toList();
```

### Aggiornare la copia di un'entità con una relazione nascosta

`include()` dà `null` a una relazione che può essere nulla la cui entità è nascosta da un filtro, o appartiene a un altro tenant. La riga ha ancora la sua chiave esterna: il `null` dice solo che non puoi vedere l'entità. `update()` e `upsert()` lo sanno, e lasciano invariata la chiave esterna:

```php
$db = $db->filtered(new RegionFilter($region));
$invoice = $db->from(Invoice::class)->include(fn(Invoice $i) => $i->customer)->first();
$invoice->customer;               // null: il cliente è in un'altra regione

$invoice->total = 1200;
$db->update($invoice);            // la riga mantiene il suo customer_id
```

**Una copia perde questa informazione,** che Eyrie associa all'oggetto restituito dalla query. Un `clone`, o un'entità ripresa da una sessione, una cache o una coda, contiene un `null` come un altro, e `update()` lo scrive: **la chiave esterna viene cancellata, senza errore**.

Chiama `track()` sulla copia, prima di modificarla. Il suo `save()` scrive solo le colonne modificate:

```php
$copy = clone $invoice;           // o unserialize(...)
$tracker = $db->track($copy);
$copy->total = 1200;
$tracker->save();                 // UPDATE "invoices" SET "total" = ? WHERE "id" = ?
```

Le altre soluzioni sono ricaricare l'entità prima della modifica, o non fare l'`include()` della relazione: una relazione non caricata non è inizializzata, cosa che una copia conserva, e non viene mai scritta.

Per cambiare la relazione, assegnale un'altra entità. Per svuotarla, leggi l'entità da un database che mostra la relazione, con `unfiltered()` o `allTenants()`, poi scrivi `null`.

## Eseguire una query

| Metodo | Restituisce |
|---|---|
| `toList()` | Tutti i risultati in una `list`, come entità o come la proiezione |
| `first()` | Il primo risultato, o `null`. Esegue la query con `LIMIT 1`: usa `orderBy()` per scegliere quale |
| `foreach ($query as $result)` | I risultati uno per uno, letti a blocchi di 1.000 |
| `page($size, $cursor)` | Una pagina, come `Eyrie\Page`: vedi [Paginare](#paginare) |
| `count()`, `any()` | Il numero di righe, o se una corrisponde |
| `sum()`, `average()`, `min()`, `max()` | Un valore aggregato: vedi [Contare e aggregare](#contare-e-aggregare) |
| `delete()` | Elimina le righe corrispondenti con una sola istruzione, senza caricarle. Restituisce il numero di righe |
| `update(fn(User $u) => ['age' => $u->age + 1])` | Aggiorna le righe corrispondenti con una sola istruzione. Restituisce il numero di righe |
| `softDelete()` | Marca come eliminate le righe corrispondenti: vedi [Soft delete](soft-delete-and-tenants.md#soft-delete) |
| `toSql()` | L'SQL e i suoi parametri, senza eseguire la query |

`delete()` e `update()` sono descritti in [Modificare molte righe in una volta](writes.md#modificare-molte-righe-in-una-volta). Una query che fallisce nel database lancia una `\PDOException`. [Errori](errors.md) elenca le eccezioni di Eyrie.

### Leggere molte righe

`toList()` mantiene ogni risultato in memoria. Un `foreach` sulla query li legge a blocchi di 1.000, con le loro relazioni:

```php
foreach ($db->from(User::class)->include(fn(User $u) => $u->orders) as $user) {
    fputcsv($file, [$user->email, count($user->orders)]);
}
```

Il modo in cui le righe arrivano a PHP dipende dal database:

- **PostgreSQL**, in una transazione: un cursore legge le righe a blocchi, e il server le calcola man mano che vengono recuperate.
- **PostgreSQL**, al di fuori di una transazione: il cursore è dichiarato `WITH HOLD`, quindi il server calcola prima l'intero risultato e lo conserva fino alla fine del ciclo. Esegui il ciclo in una [transazione](writes.md#transazioni) per evitarlo su un risultato di grandi dimensioni.
- **MySQL, MariaDB e SQLite:** le righe vengono lette dal driver una per una, e raggruppate a blocchi per le relazioni. Il driver MySQL mantiene l'intero risultato in memoria: vedi [MySQL e MariaDB](mysql.md#cosa-cambia-rispetto-a-postgresql).

### Bloccare le righe

`forUpdate()` blocca le righe fino alla fine della transazione, in modo che nessun'altra le modifichi nel frattempo. Con `skipLocked: true`, le righe bloccate da un'altra transazione vengono escluse, il che permette a più worker di condividere una coda:

```php
$db->transaction(function (Database $db) {
    $jobs = $db->from(Job::class)->where(fn(Job $j) => !$j->done)->take(10)->forUpdate(skipLocked: true)->toList();
    // ...
});
```

Anche `forShare()` blocca le righe, ma condivide il lock con gli altri lettori: possono ancora leggere le righe e bloccarle in modo condiviso, e solo una modifica o `forUpdate()` attende. Mantiene invariate le righe finché la transazione si basa su di esse, come le scorte dei prodotti di un ordine.

- Una query con lock eseguita al di fuori di una transazione (`toList()`, `first()`, `foreach` o `page()`) lancia una `Eyrie\Exception\LogicException`: le righe verrebbero sbloccate subito.
- `skipLocked: true` e `noWait: true` insieme lanciano una `Eyrie\Exception\LogicException`.
- Vengono bloccate solo le righe dell'entità interrogata, non le righe delle relazioni lette da `include()`. MariaDB fa eccezione: blocca anche le righe delle tabelle unite.
- Su SQLite, i lock non hanno effetto, e `skipLocked` o `noWait` lanciano un'eccezione: vedi [SQLite](sqlite.md#cosa-cambia-rispetto-a-postgresql).

Con `noWait: true`, una riga bloccata da un'altra transazione lancia subito una `Eyrie\Exception\LockNotAvailableException`, invece di attendere. Questa eccezione estende `\PDOException`. PostgreSQL allora interrompe la transazione, MySQL e MariaDB no: esegui la query in una transazione annidata, il cui savepoint viene annullato, per proseguire nello stesso modo su tutti:

```php
use Eyrie\Database;
use Eyrie\Exception\LockNotAvailableException;

$db->transaction(function (Database $db) use ($id) {
    try {
        $account = $db->transaction(fn(Database $db) => $db->from(Account::class)->where(fn(Account $a) => $a->id === $id)->forUpdate(noWait: true)->first());
    } catch (LockNotAvailableException) {
        // another user is editing this account
    }
    // the transaction goes on
});
```
