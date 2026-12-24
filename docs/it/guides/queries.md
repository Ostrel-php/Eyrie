---
title: Scrivere query
description: Filtrare, ordinare, paginare e proiettare con Eyrie.
source_blob: ce2cac4bc5fe
---

Una query inizia con `$db->from(Entity::class)` e concatena operatori. Ogni operatore restituisce una nuova query: una query può essere conservata e riutilizzata come base.

```php
$active = $db->from(User::class)->where(fn(User $u) => $u->status === UserStatus::Active);

$recent = $active->orderByDescending(fn(User $u) => $u->createdAt)->take(10);
$adults = $active->where(fn(User $u) => $u->age >= 18);
```

## Filtrare

`where()` riceve una closure con un solo parametro, l'entità, che restituisce una condizione. Più `where()` vengono combinati con `AND`:

```php
$db->from(User::class)
    ->where(fn(User $u) => $u->age >= $min)
    ->where(fn(User $u) => str_ends_with($u->email, '@example.com'));
```

Per un `OR`, scrivi `||` in una stessa closure. Ciò che non dipende dall'entità viene deciso da PHP, il che permette un filtro opzionale: senza ricerca, la seconda riga non filtra nulla.

```php
->where(fn(User $u) => $u->age < 18 || $u->status === UserStatus::Disabled)
->where(fn(User $u) => $search === null || str_contains($u->email, $search))
```

Quando il numero di condizioni è noto solo a runtime, `array_any()` ne ripete una per ogni elemento di una lista con `OR`, e `array_all()` con `AND`:

```php
->where(fn(Product $p) => array_any($words, fn(string $w) => str_contains($p->name, $w)))
// WHERE (name LIKE ? OR name LIKE ?)
```

Le variabili usate dalla closure vengono lette quando la query viene eseguita, e inviate come parametri SQL: non vengono mai concatenate nell'SQL.

## Ordinare

`orderBy()` ordina in senso crescente, `orderByDescending()` in senso decrescente. Ogni chiamata aggiunge una chiave di ordinamento:

```php
$db->from(User::class)
    ->orderByDescending(fn(User $u) => $u->createdAt)
    ->orderBy(fn(User $u) => strtolower($u->email));
```

`orderBy()` accetta anche un `SortDirection`, l'enum di PHP 8.6, disponibile su PHP 8.4 e 8.5 tramite `symfony/polyfill-php86`:

```php
->orderBy(fn(User $u) => $u->age, \SortDirection::Descending)
```

## Paginare

`skip()` e `take()` si traducono in `OFFSET` e `LIMIT`:

```php
$page = $db->from(User::class)->orderBy(fn(User $u) => $u->id)->skip(40)->take(20)->toList();
```

`page()` legge una pagina per cursore: inizia dopo l'ultima riga della pagina precedente, che il database trova in un indice. Una pagina in fondo alla lista è veloce quanto la prima, mentre `OFFSET` legge tutte le righe che la precedono.

```php
$page = $db->from(User::class)
    ->orderByDescending(fn(User $u) => $u->createdAt)
    ->page(20, $cursor);

$page->items;    // gli utenti della pagina
$page->next;     // cursore della pagina successiva, null sull'ultima
$page->previous; // cursore della pagina precedente, null sulla prima
```

La prima pagina non riceve un cursore. La chiave primaria chiude l'ordinamento: due utenti creati nello stesso momento non sono mai su due pagine. Un indice sulle colonne ordinate, poi sulla chiave primaria, serve la query.

Un cursore malformato, o creato per una query con un altro ordinamento, lancia una `InvalidCursorException`: rispondete con un errore 400. `page()` non può seguire `take()`, `skip()` o `distinct()`.

Il cursore contiene i valori ordinati di una riga, in base64, che chiunque può leggere: non paginate per cursore su un ordinamento il cui valore deve restare privato.

## Proiezioni

`select()` legge solo le colonne che ti servono, e costruisce direttamente il risultato, senza creare entità.

In una classe, con argomenti posizionali o nominali:

```php
$summaries = $db->from(User::class)
    ->select(fn(User $u) => new UserSummary($u->id, label: $u->firstName . ' ' . $u->lastName))
    ->toList();
```

In un array, o in un singolo valore:

```php
$rows = $db->from(User::class)->select(fn(User $u) => ['id' => $u->id, 'email' => $u->email])->toList();
$emails = $db->from(User::class)->select(fn(User $u) => $u->email)->toList();
```

Una proprietà selezionata così com'è mantiene il suo tipo PHP: una data è un `DateTimeImmutable`, un enum è un caso dell'enum. Un valore che non dipende dall'entità, come una variabile, viene passato al risultato senza passare dal database.

`distinct()` conserva uno solo dei risultati uguali:

```php
$codes = $db->from(User::class)->select(fn(User $u) => $u->country?->code)->distinct()->toList();
```

## Contare e aggregare

Questi metodi eseguono la query e restituiscono un singolo valore. Tengono conto di `where()`, `take()` e `skip()`:

| Metodo | Restituisce |
|---|---|
| `count()` | Il numero di righe |
| `any()`, `any(fn(Order $o) => ...)` | Se una riga corrisponde |
| `sum(fn(Order $o) => $o->amount)` | La somma, `0` senza righe, come `array_sum([])` |
| `average(fn(Order $o) => $o->amount)` | La media come `float`, oppure `null` senza righe |
| `min(...)`, `max(...)` | Il valore più piccolo o più grande, oppure `null` senza righe. Una proprietà mantiene il suo tipo PHP, come una data |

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

### Filtrare e ordinare i gruppi

Dopo `groupBy()`, gli operatori si applicano ai gruppi: `where()`, `orderBy()`, `take()`, `skip()` e `count()`, le cui closure ricevono il risultato di ogni gruppo. Un `where()` prima di `groupBy()` filtra le righe.

```php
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

Una closure legge le chiavi di un array, i parametri promossi di un costruttore, o il parametro stesso per un singolo valore. Senza `orderBy()`, e a parità di risultato, i gruppi sono ordinati per chiave.

Le date si raggruppano per il testo di `format()`, nel fuso orario di PHP:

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

In memoria, queste closure eseguono una query per ogni elemento, con lo stesso risultato.

## Filtrare e ordinare a runtime

Un filtro o un ordinamento scelto da un client, come il nome di un campo in una query string, non è una closure scritta nel codice. `wherePath()` e `orderByPath()` ricevono invece il percorso di una proprietà:

```php
$query = $db->from(User::class)
    ->wherePath('age', '>=', 18)
    ->wherePath('email', 'startsWith', $search, ignoreCase: true)
    ->wherePath('country.code', 'in', ['FR', 'GB'])
    ->orderByPath('createdAt', \SortDirection::Descending);
```

Il percorso viene verificato rispetto al mapping, e può seguire le relazioni many-to-one. Il valore viene sempre inviato come parametro. Operatori: `=`, `<>`, `<`, `<=`, `>`, `>=`, `in`, `startsWith`, `endsWith` e `contains`.

## Soft delete e tenant

Due attributi nascondono righe in ogni query di un'entità, anche nei join e nelle sottoquery, e verificano le scritture.

```php
use Eyrie\Mapping\SoftDelete;
use Eyrie\Mapping\Tenant;

#[Entity(table: 'invoices')]
final class Invoice
{
    #[Tenant]
    public Customer $tenant;                         // or a column: public int $tenantId

    #[SoftDelete]
    public ?\DateTimeImmutable $deletedAt = null;
    // ...
}
```

**Soft delete.** Le righe con la data di eliminazione valorizzata sono escluse dalle query dell'entità, dalle collezioni caricate da `include()`, e da `array_any()`, `array_all()` e `count()` su una collezione. Un'entità raggiunta da una relazione many-to-one viene comunque letta quando è eliminata: la fattura di un cliente eliminato mantiene il suo cliente.

```php
$db->softDelete($invoice);                                   // writes the date, and gives it to the entity
$db->restore($invoice);
$db->from(Invoice::class)->where(fn(Invoice $i) => $i->total === 0)->softDelete();
$db->from(Invoice::class)->withDeleted()->toList();          // the deleted rows too
$db->from(Invoice::class)->onlyDeleted()->toList();
```

`delete()` elimina comunque la riga.

**Tenant.** Una query o una scrittura su un'entità con un `#[Tenant]` ha bisogno del tenant della richiesta, e senza di esso lancia un'eccezione:

```php
$db = $db->forTenant($customer);     // an entity, or the value of the column: an id, a Uuid, an enum
$db->from(Invoice::class)->toList(); // WHERE t0."tenant_id" = ?
$db->allTenants();                   // every tenant: administration, commands
```

- La condizione viene aggiunta alle query dell'entità, alle sue collezioni e sottoquery, e ai join che la raggiungono, anche quelli di `orderByPath()` e `wherePath()`.
- `insert()` assegna il tenant a un'entità la cui proprietà non è inizializzata, e rifiuta un'entità di un altro tenant.
- `update()`, `delete()` e `softDelete()` di un'entità modificano solo una riga del tenant: altrimenti lanciano una `StaleEntityException`.
- `link()` e `unlink()` rifiutano un'entità o una destinazione di un altro tenant.
- La chiave di `upsert()` deve contenere la proprietà del tenant.
- `forTenant()` restituisce una copia del database, come `filtered()`: creala per ogni richiesta.

Un `#[Unique]` dell'entità dovrebbe contenere il tenant: `eyrie:schema:check` segnala quello che non lo contiene, perché due tenant non potrebbero avere lo stesso valore.

## Filtri per ogni query

Per le altre condizioni che ogni query di un'entità deve avere, scrivi un filtro:

```php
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

Le condizioni vengono aggiunte alle query dell'entità, ai loro aggregati, pagine e gruppi, agli `update()` e `delete()` su insiemi, e alle collezioni caricate da `include()`. Non vengono aggiunte a:

- `insert()`, `update()`, `delete()` e `upsert()` di entità, che scrivono gli oggetti forniti;
- `reference()`, `call()` e l'SQL grezzo.

Una query che legge un'entità filtrata tramite una relazione verso un'entità, in una condizione, una proiezione, un ordinamento o `include()`, oppure tramite `array_any()` su una collezione, lancia un'eccezione: la condizione non può ancora essere aggiunta lì, e la query restituirebbe righe che il filtro nasconde. Interroga direttamente l'entità filtrata, oppure rimuovi il filtro con `unfiltered()`. Gli attributi di [soft delete e tenant](#soft-delete-e-tenant) non hanno questo limite.

Su PostgreSQL, la [row-level security][rls] verifica una condizione nel database stesso, anche per l'SQL grezzo e per gli altri client.

Una condizione che non è una questione di sicurezza può anche essere scritta una sola volta e passata a `where()`:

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

## Eseguire una query

| Metodo | Restituisce |
|---|---|
| `toList()` | Tutte le righe, come entità o come proiezione |
| `first()` | La prima riga, oppure `null` |
| `foreach ($query as $result)` | I risultati uno alla volta, letti a blocchi |
| `toSql()` | L'SQL e i suoi parametri, senza eseguire la query |

### Leggere molte righe

`toList()` tiene tutti i risultati in memoria. Un `foreach` sulla query li legge a blocchi di 1000, con le loro relazioni:

```php
foreach ($db->from(Order::class)->include(fn(Order $o) => $o->lines) as $order) {
    fputcsv($file, $export->row($order));
}
```

### Bloccare le righe

`forUpdate()` blocca le righe fino alla fine della transazione, in modo che nessun'altra le modifichi nel frattempo. Con `skipLocked: true`, le righe bloccate da un'altra transazione vengono tralasciate, il che permette a più worker di condividere una coda:

```php
$db->transaction(function (Database $db) {
    $jobs = $db->from(Job::class)->where(fn(Job $j) => !$j->done)->take(10)->forUpdate(skipLocked: true)->toList();
    // ...
});
```

Anche `forShare()` blocca le righe, ma condivide il blocco con gli altri lettori: possono ancora leggere le righe e bloccarle in modo condiviso, e solo una modifica o `forUpdate()` attendono. Le righe restano invariate finché la transazione si basa su di esse, come la giacenza dei prodotti di un ordine.

Con `noWait: true`, una riga bloccata da un'altra transazione solleva subito una `LockNotAvailableException`, invece di attendere. PostgreSQL annulla allora la transazione, MySQL e MariaDB no: eseguite la query in una transazione annidata, il cui savepoint viene annullato, per proseguire allo stesso modo su tutti i database:

```php
$db->transaction(function (Database $db) use ($id) {
    try {
        $account = $db->transaction(fn(Database $db) => $db->from(Account::class)->where(fn(Account $a) => $a->id === $id)->forUpdate(noWait: true)->first());
    } catch (LockNotAvailableException) {
        // un altro utente sta modificando questo conto
    }
    // la transazione prosegue
});
```

[rls]: https://www.postgresql.org/docs/current/ddl-rowsecurity.html
