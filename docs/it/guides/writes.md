---
title: Scrivere dati
description: Inserisci, aggiorna ed elimina entità, modifica molte righe in una volta, traccia le modifiche e usa le transazioni.
source_blob: 702457837f68
---

Eyrie scrive solo ciò che chiedi, quando lo chiedi: non esiste una unit of work che esegue il flush di ogni entità caricata. Ogni metodo di questa pagina invia subito le sue istruzioni, e restituisce il controllo quando il database ha risposto.

Gli esempi usano le entità `User`, `Order` e `Tag` di [Mappare le relazioni](relations.md#mappare-le-relazioni), e `$db` è un `Eyrie\Database` ([Per iniziare](../getting-started.md#creare-loggetto-database)). `Country`, `Product`, `Stock` e `Profile` sono definite più sotto. Le altre entità, come `Customer`, `OrderLine` o `Invoice`, sono entità ordinarie mappate nello stesso modo: viene mostrato solo ciò che conta in questa pagina.

## Inserire, aggiornare ed eliminare entità

```php
use Eyrie\Database;
use Eyrie\Mapping\Entity;

$country = new Country('FR', 'France');
$db->insert($country);       // INSERT ... RETURNING "id"
echo $country->id;           // assigned by the database

$user->email = 'ada@example.com';
$db->update($user);          // UPDATE "users" SET ... WHERE "id" = ?

$db->delete($user);          // DELETE FROM "users" WHERE "id" = ?
```

`insert()`, `update()` e `delete()` ricevono una o più entità.

- Vengono scritte solo le proprietà inizializzate. Una proprietà lasciata non inizializzata mantiene il valore predefinito del database all'inserimento, e non viene modificata all'aggiornamento.
- Una relazione many-to-one viene scritta come chiave esterna, a partire dalla chiave primaria dell'entità correlata. Questa entità deve essere inserita prima, o nella stessa chiamata.
- Le collezioni non vengono scritte: inserisci o aggiorna separatamente ogni entità di una collezione.
- L'ordine degli argomenti non conta: `$db->insert($line, $order, $customer)` inserisce il cliente, l'ordine e poi la riga, e `delete()` fa il contrario. Un'entità non passata non viene mai scritta, anche quando un'altra vi fa riferimento: `$db->insert($order, ...$order->lines)`.
- Le entità di una classe vengono inserite con una sola istruzione: `$db->insert(...$countries)` inserisce 1.000 entità in pochi millisecondi.
- `update()` scrive ogni colonna inizializzata, che sia cambiata o meno. Per scrivere solo le colonne modificate, vedi [Tracciare le modifiche](#tracciare-le-modifiche).
- Una relazione che `include()` ha letto come `null` perché un filtro o il tenant nasconde la sua entità mantiene la sua chiave esterna. Non è così per un `clone`, né per un'entità ripresa da una sessione o una cache: `update()` cancella la chiave esterna, a meno che la copia sia [tracciata](queries.md#aggiornare-la-copia-di-unentità-con-una-relazione-nascosta).

Un id generato dal database può essere dichiarato senza argomento del costruttore, con la visibilità asimmetrica di PHP 8.4: può essere letto ovunque, e solo Eyrie lo assegna.

```php
#[Entity(table: 'countries')]
final class Country
{
    public private(set) int $id;

    public function __construct(public string $code, public string $name)
    {
    }
}
```

### Tutto o niente

Quando una chiamata riceve più entità, le sue istruzioni vengono eseguite in un'unica transazione: o ogni entità viene scritta, o nessuna. Questo vale per `insert()`, `update()`, `delete()`, `softDelete()`, `restore()` e `Tracker::save()`. All'interno di una tua [transazione](#transazioni), la chiamata usa un savepoint, in modo che un errore annulli solo le istruzioni di questa chiamata.

Una chiamata con una sola entità esegue la sua istruzione senza transazione: un'istruzione è già atomica.

Dopo un errore, Eyrie ripristina le proprietà che le scritture annullate avevano modificato, come una versione o una data di eliminazione: le entità possono essere scritte di nuovo. Un'entità inserita prima dell'errore mantiene la chiave primaria che il database le ha dato, anche se il database l'ha annullata: ricrea le entità, o ricaricale, prima di inserirle di nuovo.

Più chiamate non vengono raggruppate: se una seconda chiamata fallisce, la prima resta scritta. Per raggruppare chiamate diverse, eseguile in [`$db->transaction()`](#transazioni).

### Una riga che non esiste più

`update()` e `delete()` trovano la riga tramite la sua chiave primaria. Quando nessuna riga ha questa chiave, perché un'altra richiesta l'ha eliminata, nulla viene scritto e non viene lanciato alcun errore.

Due casi lanciano invece una `Eyrie\Exception\StaleEntityException`:

- l'entità ha un [`#[Version]`](#rilevare-le-modifiche-concorrenti): è il modo per rilevare la modifica;
- l'entità ha un [`#[Tenant]`](soft-delete-and-tenants.md#tenant), al database è stato fornito un tenant con `forTenant()`, e la riga manca o appartiene a un altro tenant.

### Errori del database

Il database verifica i propri vincoli. Un valore duplicato di una chiave primaria o di un indice univoco, una chiave esterna che non fa riferimento ad alcuna riga (o una riga ancora referenziata, all'eliminazione), o un `null` in una colonna `NOT NULL` lancia la `\PDOException` di PDO, con lo SQLSTATE del database in `getCode()` (come `23505` per una chiave duplicata su PostgreSQL, `23000` su MySQL e MariaDB). Vedi [Errori e risoluzione dei problemi](errors.md).

## Inserire o aggiornare tramite una chiave univoca

`upsert()` inserisce le entità la cui chiave non è nella tabella, e aggiorna le righe che la hanno, con una sola istruzione:

```php
use Eyrie\Mapping\Entity;
use Eyrie\Mapping\Unique;

#[Entity(table: 'products')]
#[Unique('sku')]
final class Product
{
    public private(set) int $id;

    public function __construct(public string $sku, public string $name, public int $price)
    {
    }
}

#[Entity(table: 'stocks')]
#[Unique('product', 'warehouse')]
final class Stock
{
    public private(set) int $id;

    public function __construct(public Product $product, public string $warehouse, public int $quantity)
    {
    }
}

$db->upsert(fn(Product $p) => $p->sku, ...$products);
// INSERT INTO "products" (...) VALUES (...), (...) ON CONFLICT ("sku") DO UPDATE SET "name" = EXCLUDED."name", ...

$db->upsert(fn(Stock $s) => [$s->product, $s->warehouse], ...$stocks);   // a key of several properties
```

`insertMissing()` riceve gli stessi argomenti, e lascia invariate le righe che esistono.

- La chiave è la chiave primaria, o un `#[Unique]` dell'entità: il database trova la riga tramite il suo indice univoco. Un `#[Unique(where: ...)]` parziale funziona su PostgreSQL e SQLite. Un'altra chiave lancia una `Eyrie\Exception\LogicException`.
- Ogni colonna che `insert()` scriverebbe viene aggiornata, tranne la chiave e la chiave primaria. Dopo la chiamata, ogni entità ha la chiave primaria e i valori calcolati della sua riga, sia che sia stata inserita sia che sia stata aggiornata.
- Con un [`#[SoftDelete]`](soft-delete-and-tenants.md#soft-delete), `upsert()` ripristina la riga eliminata che ha la chiave: un'importazione riporta ciò che un utente aveva eliminato.
- Una proprietà non inizializzata mantiene il valore della riga esistente. La sua colonna deve avere un valore predefinito o accettare `null`: il database verifica la riga che inserirebbe, anche quando ne aggiorna un'altra.
- Le entità di una chiamata vengono scritte in un'unica transazione, anche quando ce n'è una sola: tutte o nessuna. Una chiamata senza entità non fa nulla.

Alcune chiamate vengono rifiutate prima che qualsiasi cosa venga inviata al database:

| Chiamata | Eccezione |
|---|---|
| Entità di classi diverse: una chiamata riceve una sola classe | `Eyrie\Exception\InvalidArgumentException` |
| Due entità con la stessa chiave in una chiamata | `Eyrie\Exception\InvalidArgumentException` |
| Un'entità con un `#[Version]`: la versione della riga esistente non può essere verificata. Usa `insert()` e `update()` | `Eyrie\Exception\LogicException` |
| Con `insertMissing()`, un'entità con un `#[SoftDelete]`, a meno che il `#[Unique]` escluda le righe eliminate: una riga eliminata avrebbe la chiave, e nessuna query la restituirebbe | `Eyrie\Exception\LogicException` |
| Con un `#[Unique]` che esclude le righe eliminate, un'entità la cui data di eliminazione è impostata: ogni chiamata la inserirebbe di nuovo | `Eyrie\Exception\LogicException` |
| Un'entità con un [`#[Tenant]`](soft-delete-and-tenants.md#tenant) la cui chiave non contiene la proprietà del tenant | `Eyrie\Exception\LogicException` |
| Su MySQL e MariaDB, un'entità con un'altra chiave univoca, o che fornisce la sua chiave primaria (vedi sotto) | `Eyrie\Exception\LogicException` |

MySQL e MariaDB aggiornano la riga che ha lo stesso valore per qualsiasi chiave univoca della tabella, non solo per quella indicata: per questo `upsert()` vi rifiuta un'entità che ha un'altra chiave univoca. MySQL non restituisce chiavi: una seconda query le legge.

## Eliminare entità con soft delete

Un'entità con una proprietà `#[SoftDelete]` può essere marcata come eliminata, e nascosta dalle query, invece di essere eliminata:

```php
$db->softDelete($invoice);   // UPDATE "invoices" SET "deleted_at" = ? WHERE "id" = ?
$db->restore($invoice);      // UPDATE "invoices" SET "deleted_at" = NULL WHERE "id" = ?
```

Entrambi ricevono una o più entità, e lanciano una `Eyrie\Exception\LogicException` per un'entità senza `#[SoftDelete]`. `delete()` elimina comunque la riga. Il mapping, le query e `softDelete()` su insiemi di righe sono descritti in [Soft delete](soft-delete-and-tenants.md#soft-delete).

## Fare riferimento a un'entità senza caricarla

`reference()` fornisce un'entità di cui si conosce solo la chiave primaria, per scrivere una relazione o eliminare una riga:

```php
$customer = $db->reference(Customer::class, 5);   // no query
$db->insert(new Order($customer, amount: 120));
$db->delete($db->reference(Order::class, 42));

$line = $db->reference(OrderLine::class, ['order' => 42, 'product' => 7]);   // a composite key, by property
```

- Leggere una proprietà diversa dalla chiave primaria lancia una `Eyrie\Exception\LogicException`: `This Customer is a reference: only its primary key is known, load it to read the rest`. Nulla viene caricato a tua insaputa.
- Una chiave composta si fornisce come array, per proprietà. Un solo valore per una chiave composta, o un valore mancante, lancia una `Eyrie\Exception\InvalidArgumentException`.
- Una chiave che non esiste non viene verificata da `reference()`: la chiave esterna del database la rifiuta quando la relazione viene scritta (una `\PDOException`).

## Collegare le entità

Le righe della tabella di collegamento di una relazione many-to-many si aggiungono con `link()` e si rimuovono con `unlink()`:

```php
$db->link($user, fn(User $u) => $u->tags, $math, $compiler);   // INSERT INTO "user_tags" ...
$db->unlink($user, fn(User $u) => $u->tags, $math);            // DELETE FROM "user_tags" ...
```

Entrambi restituiscono il numero di righe aggiunte o rimosse. Un collegamento già esistente viene mantenuto, a condizione che la tabella abbia una chiave primaria o un vincolo univoco sulle sue due colonne. La proprietà `$user->tags` non viene modificata, e le entità collegate stesse non vengono né inserite né eliminate.

- Una closure che non nomina una proprietà many-to-many dell'entità lancia una `Eyrie\Exception\LogicException`.
- Una destinazione che non è della classe della relazione lancia una `Eyrie\Exception\InvalidArgumentException`.
- Con [`forTenant()`](soft-delete-and-tenants.md#tenant), un'entità o una destinazione di un altro tenant lancia una `Eyrie\Exception\LogicException`.

## Modificare molte righe in una volta

`delete()` e `update()` su una query modificano ogni riga corrispondente con una sola istruzione, senza caricare le entità:

```php
$deleted = $db->from(Order::class)->where(fn(Order $o) => $o->amount < 50)->delete();

$updated = $db->from(User::class)
    ->where(fn(User $u) => $u->status === UserStatus::Active)
    ->update(fn(User $u) => ['age' => $u->age + 1, 'status' => UserStatus::Pending]);
```

- Entrambi restituiscono il numero di righe.
- Le chiavi dell'array restituito dalla closure di `update()` sono nomi di proprietà, non nomi di colonne: `'createdAt'`, non `'created_at'`.
- I nuovi valori possono essere calcolati solo a partire dalle colonne dell'entità stessa.
- Il filtro può navigare le relazioni, e usare `orderBy()`, `take()` e `skip()`: le righe vengono allora selezionate per chiave primaria in una sottoquery.
- Anche le righe che una query non restituisce non vengono modificate: righe nascoste da un `#[SoftDelete]` (usa `withDeleted()` per includerle), righe di un altro tenant, e righe escluse da un [filtro](queries.md#filtri-per-ogni-query). Vedi [Soft delete](soft-delete-and-tenants.md#soft-delete).
- Su un'entità con un `#[Version]`, `update()` incrementa la versione di ogni riga, senza verificarla.
- Le entità caricate non vengono modificate: ricaricale per vedere i nuovi valori.

## Tracciare le modifiche

`track()` cattura un'istantanea delle entità fornite. `save()` scrive poi solo le colonne modificate:

```php
$changes = $db->track($user);
$user->nickname = 'ada';
$changes->save();            // UPDATE "users" SET "nickname" = ? WHERE "id" = ?
```

- `save()` esegue un `UPDATE` per ogni entità modificata, tutti in un'unica transazione: ogni modifica viene scritta, oppure nessuna. Restituisce il numero di entità aggiornate. Un'entità senza modifiche non invia nulla.
- Dopo `save()`, le istantanee contengono i valori scritti: un secondo `save()` senza nuove modifiche non scrive nulla.
- `save()` lancia una `Eyrie\Exception\StaleEntityException` quando un'entità con un `#[Version]` è stata modificata o eliminata da quando è stata caricata, e una `\PDOException` quando il database rifiuta un valore.
- Vengono confrontate solo le entità passate a `track()`. Per aggiungere entità in seguito, come una inserita dopo la creazione del tracker, chiama `track()` sul tracker stesso:

```php
$changes = $db->track($order);
$line = new OrderLine($order, $product, quantity: 2);
$db->insert($line);
$changes->track($line);

$line->quantity = 3;
$order->status = OrderStatus::Paid;
$changes->save();            // 2: two UPDATE statements, in one transaction
```

Un'entità che non viene più usata altrove viene dimenticata dal tracker, quindi nulla si accumula in modalità worker.

## Rilevare le modifiche concorrenti

Due richieste possono caricare la stessa entità, poi modificarla: la seconda scrittura cancellerebbe la prima. Una proprietà `int` con `#[Version]` lo impedisce:

```php
use Eyrie\Mapping\Entity;
use Eyrie\Mapping\Version;

#[Entity(table: 'profiles')]
final class Profile
{
    public private(set) int $id;

    #[Version]
    public private(set) int $version;

    // ...
}

$db->update($profile);   // UPDATE "profiles" SET ..., "version" = 4 WHERE "id" = ? AND "version" = 3
```

- La proprietà deve essere un `int` non nullable. Un altro tipo lancia una `Eyrie\Exception\MappingException` quando l'entità viene usata per la prima volta.
- `insert()` imposta a `1` una versione non inizializzata.
- Ogni `update()`, `softDelete()`, `restore()` e `save()` incrementa la versione.
- Quando la riga è stata modificata o eliminata da quando l'entità è stata caricata, `update()`, `delete()`, `softDelete()`, `restore()` e `save()` lanciano una `Eyrie\Exception\StaleEntityException`. La sua proprietà pubblica `$entity` è l'entità rifiutata: ricaricala, poi applica di nuovo la modifica, o mostra il conflitto all'utente.

```php
use Eyrie\Exception\StaleEntityException;

try {
    $db->update($profile);
} catch (StaleEntityException $e) {
    $fresh = $db->from(Profile::class)->where(fn(Profile $p) => $p->id === $e->entity->id)->first();
    // null when the row was deleted; otherwise, apply the change to $fresh and update it
}
```

Anche un `update()` su una query incrementa la versione, senza verificarla. Dopo l'annullamento di una transazione, ricarica le sue entità: la loro versione non corrisponde più al database.

## Transazioni

`transaction()` esegue una closure in una transazione. La closure riceve il database, e il suo valore di ritorno viene restituito da `transaction()`:

```php
use Eyrie\Database;

$order = $db->transaction(function (Database $db) use ($user): Order {
    $order = new Order($user, 120, new \DateTimeImmutable());
    $db->insert($order);
    $db->from(User::class)->where(fn(User $u) => $u->id === $user->id)->update(fn(User $u) => ['status' => UserStatus::Active]);

    return $order;
});
```

- La transazione viene confermata (commit) quando la closure termina, e annullata (rollback) quando lancia un'eccezione. L'eccezione viene allora rilanciata da `transaction()`.
- Una transazione all'interno di un'altra usa un savepoint: quando la closure interna lancia un'eccezione, vengono annullate solo le sue modifiche, e la transazione esterna può proseguire se l'eccezione viene catturata.
- Usa `$db->transaction()` piuttosto che `$db->pdo->beginTransaction()`: Eyrie non conteggia una transazione avviata su PDO: non rileverebbe un deadlock su MySQL e MariaDB (vedi sotto), e dopo una connessione persa potrebbe aprirne una nuova nel mezzo della tua transazione, le cui prime istruzioni sono state annullate dal server.
- L'SQL grezzo di `execute()` e `fetchAll()` viene eseguito nella stessa transazione.

### Deadlock su MySQL e MariaDB

Quando due transazioni si attendono a vicenda, il database ne annulla una. MySQL e MariaDB annullano allora l'intera transazione, non solo l'istruzione fallita: ciò che è stato eseguito prima va perso, e non è possibile tornare a un savepoint.

L'istruzione fallita lancia una `Eyrie\Exception\TransactionCancelledException` (`The database cancelled the transaction after a deadlock: run it again from its beginning`). Estende `\PDOException`, con lo SQLSTATE `40001` del database. Se il tuo codice la cattura all'interno della transazione e prosegue, l'istruzione successiva, o il commit, la lancia di nuovo invece di scrivere il resto senza l'inizio. Esegui di nuovo l'intera transazione:

```php
use Eyrie\Database;
use Eyrie\Exception\TransactionCancelledException;

function transfer(Database $db, int $from, int $to, int $amount): void
{
    for ($attempt = 1; ; ++$attempt) {
        try {
            $db->transaction(function (Database $db) use ($from, $to, $amount): void {
                $db->execute('UPDATE accounts SET balance = balance - ? WHERE id = ?', [$amount, $from]);
                $db->execute('UPDATE accounts SET balance = balance + ? WHERE id = ?', [$amount, $to]);
            });

            return;
        } catch (TransactionCancelledException $e) {
            if (3 === $attempt) {
                throw $e;
            }
        }
    }
}
```

Ripeti solo codice i cui effetti sono tutti nel database: un'email inviata dall'interno della closure verrebbe inviata di nuovo.
