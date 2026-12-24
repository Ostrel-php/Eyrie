---
title: Scrivere dati
description: Inserisci, aggiorna ed elimina entità, modifica molte righe in una volta, traccia le modifiche e usa le transazioni.
source_blob: 05f675740eff
---

Eyrie scrive solo ciò che chiedi, quando lo chiedi: non esiste una unit of work che esegue il flush di ogni entità caricata.

## Inserire, aggiornare ed eliminare entità

```php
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
- Le entità di una classe vengono inserite con una sola istruzione: `$db->insert(...$countries)` inserisce 1000 entità in pochi millisecondi.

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

## Inserire o aggiornare tramite una chiave univoca

`upsert()` inserisce le entità la cui chiave non è nella tabella, e aggiorna le righe che la hanno, con una sola istruzione:

```php
$db->upsert(fn(Product $p) => $p->sku, ...$products);
// INSERT INTO "products" (...) VALUES (...), (...) ON CONFLICT ("sku") DO UPDATE SET "name" = EXCLUDED."name", ...

$db->upsert(fn(Price $p) => [$p->product, $p->currency], ...$prices);   // a key of several properties
```

`insertMissing()` riceve gli stessi argomenti, e lascia invariate le righe che esistono.

- La chiave è la chiave primaria, o un `#[Unique]` dell'entità: il database trova la riga tramite il suo indice univoco. Un `#[Unique(where: ...)]` parziale funziona su PostgreSQL e SQLite.
- Ogni colonna che `insert()` scriverebbe viene aggiornata, tranne la chiave e la chiave primaria. Dopo la chiamata, ogni entità ha la chiave primaria e i valori calcolati della sua riga, sia che sia stata inserita sia che sia stata aggiornata.
- Una proprietà non inizializzata mantiene il valore della riga esistente. La sua colonna deve avere un valore predefinito o accettare `null`: il database verifica la riga che inserirebbe, anche quando ne aggiorna un'altra.
- Due entità con la stessa chiave in una chiamata lanciano un'eccezione, prima che venga inviato qualsiasi cosa.
- Un'entità con un `#[Version]` lancia un'eccezione: la versione della riga esistente non può essere verificata. Usa `insert()` e `update()`.
- Un'entità con un `#[SoftDelete]` lancia un'eccezione: una riga eliminata avrebbe la chiave, e nessuna query la restituirebbe. Usa `insert()` e `update()`, oppure `restore()`.
- La chiave di un'entità con un [`#[Tenant]`](queries.md#soft-delete-e-tenant) deve contenerlo.
- MySQL e MariaDB aggiornano la riga che ha lo stesso valore per qualsiasi chiave univoca della tabella, non solo per quella indicata. Quando l'entità ha un'altra chiave univoca, o fornisce la sua chiave primaria, `upsert()` lancia invece un'eccezione. MySQL non restituisce chiavi: una seconda query le legge. Tutte le entità di una chiamata vengono scritte in un'unica transazione.

Una riga eliminata può anche essere conservata e nascosta dalle query: vedi [soft delete](queries.md#soft-delete-e-tenant).

## Fare riferimento a un'entità senza caricarla

`reference()` fornisce un'entità di cui si conosce solo la chiave primaria, per scrivere una relazione o eliminare una riga:

```php
$customer = $db->reference(Customer::class, 5);   // no query
$db->insert(new Order($customer, amount: 120));
$db->delete($db->reference(Order::class, 42));
```

Leggere un'altra proprietà di un riferimento, o aggiornarlo, lancia un'eccezione: nulla viene caricato a tua insaputa. Una chiave che non esiste viene rifiutata dalla chiave esterna del database.

## Collegare le entità

Le righe della tabella di collegamento di una relazione many-to-many vengono aggiunte con `link()` e rimosse con `unlink()`:

```php
$db->link($user, fn(User $u) => $u->tags, $math, $compiler);   // INSERT INTO "user_tags" ...
$db->unlink($user, fn(User $u) => $u->tags, $math);            // DELETE FROM "user_tags" ...
```

Entrambi restituiscono il numero di righe. Un collegamento già esistente viene mantenuto, purché la tabella abbia una chiave primaria o un vincolo di unicità sulle sue due colonne. La proprietà `$user->tags` non viene modificata.

## Modificare molte righe in una volta

`delete()` e `update()` su una query modificano ogni riga corrispondente con un'unica istruzione, senza caricare le entità:

```php
$deleted = $db->from(Order::class)->where(fn(Order $o) => $o->amount < 50)->delete();

$updated = $db->from(User::class)
    ->where(fn(User $u) => $u->status === UserStatus::Active)
    ->update(fn(User $u) => ['age' => $u->age + 1, 'status' => UserStatus::Pending]);
```

Entrambi restituiscono il numero di righe. Il filtro può navigare le relazioni, e usare `orderBy()`, `take()` e `skip()`: in quel caso le righe vengono selezionate per chiave primaria in una sottoquery. I nuovi valori possono essere calcolati solo dalle colonne dell'entità stessa.

## Tracciare le modifiche

`track()` acquisisce uno snapshot delle entità indicate. `save()` scrive poi solo le colonne che sono cambiate:

```php
$changes = $db->track($user);
$user->nickname = 'ada';
$changes->save();            // UPDATE "users" SET "nickname" = ? WHERE "id" = ?
```

Vengono confrontate solo le entità passate a `track()`. Un'entità non più usata viene dimenticata, quindi nulla si accumula in modalità worker.

## Rilevare le modifiche concorrenti

Due richieste possono caricare la stessa entità e poi modificarla: la seconda scrittura cancellerebbe la prima. Una proprietà `int` con `#[Version]` lo impedisce:

```php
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

Ogni scrittura incrementa la versione. Quando la riga è stata modificata o eliminata dopo il caricamento dell'entità, `update()`, `delete()` e `save()` lanciano una `Eyrie\Exception\StaleEntityException`, la cui proprietà `$entity` è l'entità rifiutata: ricaricala, poi applica di nuovo la modifica. Anche un `update()` su una query incrementa la versione, senza verificarla. Dopo il rollback di una transazione, ricarica le sue entità: la loro versione non corrisponde più.

## Transazioni

```php
$order = $db->transaction(function (Database $db) use ($user): Order {
    $order = new Order($user, 120, new \DateTimeImmutable());
    $db->insert($order);
    $db->from(User::class)->where(fn(User $u) => $u->id === $user->id)->update(fn(User $u) => ['status' => UserStatus::Active]);

    return $order;
});
```

La transazione viene confermata (commit) quando la closure termina, e annullata (rollback) quando solleva un'eccezione. Una transazione all'interno di un'altra usa un savepoint: vengono annullate solo le sue modifiche.
