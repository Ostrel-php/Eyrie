---
title: Scrivere query
description: Filtrare, ordinare, paginare e proiettare con Eyrie.
source_blob: 0c99e1ee0443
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

La closure del risultato mantiene il suo significato in PHP: dati gli stessi gruppi in memoria, restituisce gli stessi risultati. I gruppi sono ordinati per chiave, e `orderBy()` non può ancora essere combinato con `groupBy()`.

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

## Eseguire una query

| Metodo | Restituisce |
|---|---|
| `toList()` | Tutte le righe, come entità o come proiezione |
| `first()` | La prima riga, oppure `null` |
| `toSql()` | L'SQL e i suoi parametri, senza eseguire la query |
