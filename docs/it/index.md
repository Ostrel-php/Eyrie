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
source_blob: 6deb0799e338
---

```php
$users = $db->from(User::class)
    ->where(fn(User $u) => $u->age >= $min && str_starts_with($u->email, $prefix))
    ->orderByDescending(fn(User $u) => $u->createdAt)
    ->select(fn(User $u) => new UserSummary($u->id, $u->email))
    ->toList();
```

- **Le query sono PHP:** autocompletamento, refactoring e verifica dell'analisi statica, senza alcun linguaggio di query nelle stringhe.
- **Quattro database:** PostgreSQL, MySQL 8.4, MariaDB 10.11 e SQLite 3.40, o versioni successive.
- **Anche i documenti, in via sperimentale:** le stesse closure interrogano [MongoDB](guides/documents.md).
- **Veloce:** ogni closure viene tradotta una sola volta, poi servita dalla memoria o da opcache.
- **Errori espliciti:** ciò che non può essere tradotto lancia un'eccezione, con il suo file e la sua riga. Nulla viene valutato in memoria al suo posto.
- **Caricamento esplicito:** le relazioni vengono caricate solo quando la query lo chiede, quindi nessuna query nascosta viene eseguita per ogni entità (nessun problema "N+1").
- **Scritture esplicite:** ogni chiamata scrive subito, più entità vengono scritte in una sola transazione, e `transaction()` raggruppa le tue istruzioni.
- **Migrazioni incluse:** file SQL generati dalle tue entità.
- **Indipendente dal runtime:** php-fpm, FrankenPHP e la sua modalità worker.

Nuovo su Eyrie? [Scrivi una prima query](getting-started.md), poi leggi [come funziona Eyrie](guides/concepts.md).
