---
title: Scrivere query
description: Filtrare, ordinare, paginare e proiettare con Eyrie.
source_blob: 22044282ae60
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

## Eseguire una query

| Metodo | Restituisce |
|---|---|
| `toList()` | Tutte le righe, come entità o come proiezione |
| `first()` | La prima riga, oppure `null` |
| `toSql()` | L'SQL e i suoi parametri, senza eseguire la query |
