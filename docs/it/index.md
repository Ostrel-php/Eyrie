---
title: Eyrie
description: ORM per PHP in stile LINQ, in cui le query sono closure tradotte in SQL.
template: splash
# The title alone, instead of "Eyrie | Eyrie"
head:
  - tag: title
    content: Eyrie
hero:
  tagline: Un ORM per PHP nello spirito di LINQ to Entities. Le tue query sono semplici closure PHP, Eyrie le traduce in SQL.
  image:
    light: ../assets/nest.svg
    dark: ../assets/nest-dark.svg
    alt: ""
  actions:
    - text: Inizia
      link: getting-started/
      icon: right-arrow
    - text: Vedi su GitHub
      link: https://github.com/Ostrel-php/Eyrie
      icon: external
      variant: minimal
source_blob: 657868646e6d
---

```php
$users = $db->from(User::class)
    ->where(fn(User $u) => $u->age >= $min && str_starts_with($u->email, $prefix))
    ->orderByDescending(fn(User $u) => $u->createdAt)
    ->select(fn(User $u) => new UserSummary($u->id, $u->email))
    ->toList();
```

- **Le query sono PHP:** autocompletamento, refactoring e verifica dell'analisi statica, senza alcun linguaggio di query nelle stringhe.
- **Veloce:** ogni closure viene tradotta una sola volta, poi servita dalla memoria o da opcache.
- **Errori espliciti:** ciò che non può essere tradotto solleva un'eccezione, con il suo file e la sua riga.
- **Migrazioni incluse:** file SQL generati dalle tue entità.
- **Indipendente dal runtime:** php-fpm, FrankenPHP e la sua modalità worker.

Nuovo su Eyrie? [Scrivi una prima query](getting-started.md).
