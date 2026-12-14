---
title: Scrivere dati
description: Inserisci, aggiorna ed elimina entità, modifica molte righe in una volta, traccia le modifiche e usa le transazioni.
source_blob: 58f0eedbd9e4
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
- Una relazione many-to-one viene scritta come chiave esterna, a partire dalla chiave primaria dell'entità correlata. Quell'entità deve essere inserita prima.
- Le collezioni non vengono scritte: inserisci o aggiorna separatamente ogni entità di una collezione.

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
