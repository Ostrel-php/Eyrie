---
title: Relazioni
description: Mappa le relazioni tra entità, navigale nelle query e caricale.
source_blob: 34fbd74b643c
---

Eyrie mappa le relazioni many-to-one e one-to-many. Le query le navigano con semplice PHP, e `include()` le carica.

## Mappare le relazioni

```php
use Eyrie\Mapping\Entity;
use Eyrie\Mapping\OneToMany;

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
    #[OneToMany(Order::class, mappedBy: 'user')]
    public array $orders;
}
```

- **Many-to-one:** una proprietà tipizzata con un'entità. La sua colonna è il nome della proprietà in snake case seguito da `_id`: `user_id`, `country_id`. `#[ManyToOne(column: 'owner_id')]` imposta un'altra colonna. Un tipo nullable, come `?Country`, mappa una colonna nullable.
- **One-to-many:** una proprietà `array` con `#[OneToMany]`, che indica l'entità della collezione e la sua proprietà many-to-one che punta indietro.
- **Chiave primaria:** la proprietà `id`, o la proprietà marcata con `#[Id]`.

## Navigare nelle query

Una closure segue una relazione many-to-one con `->` o `?->`. Eyrie aggiunge un `LEFT JOIN` per ogni relazione del percorso:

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

## Caricare le relazioni

Eyrie non carica mai una relazione di sua iniziativa. Una relazione non caricata resta non inizializzata, e leggerla solleva un `Error`: una query nascosta per ogni entità (il problema "N+1") non può verificarsi.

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

## Limiti attuali

- Le relazioni many-to-many e one-to-one, e le chiavi composite, non sono ancora supportate.
- `include()` non può ancora attraversare una collezione, come il prodotto di ogni ordine di un utente.
- Un'entità correlata condivisa da più righe è un oggetto diverso in ogni riga.
