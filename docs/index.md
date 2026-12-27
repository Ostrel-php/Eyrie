---
title: Eyrie
description: LINQ-style ORM for PHP, where queries are closures translated to SQL.
template: splash
# The title alone, instead of "Eyrie | Eyrie"
head:
  - tag: title
    content: Eyrie
hero:
  tagline: An ORM for PHP in the spirit of LINQ to Entities. Your queries are plain PHP closures, Eyrie translates them to SQL.
  image:
    light: ./assets/nest.svg
    dark: ./assets/nest-dark.svg
    alt: ""
  actions:
    - text: Get started
      link: getting-started/
      icon: right-arrow
    - text: View on GitHub
      link: https://github.com/Ostrel-php/Eyrie
      icon: external
      variant: minimal
---

```php
$users = $db->from(User::class)
    ->where(fn(User $u) => $u->age >= $min && str_starts_with($u->email, $prefix))
    ->orderByDescending(fn(User $u) => $u->createdAt)
    ->select(fn(User $u) => new UserSummary($u->id, $u->email))
    ->toList();
```

- **Queries are PHP:** autocompleted, refactorable and checked by static analysis, with no query language in strings.
- **Four databases:** PostgreSQL, MySQL 8.4, MariaDB 10.11 and SQLite 3.40, or later.
- **Documents too, experimental:** the same closures query [MongoDB](guides/documents.md).
- **Fast:** each closure is translated once, then served from memory or from opcache.
- **Explicit failures:** what cannot be translated throws, with its file and line. Nothing is evaluated in memory instead.
- **Explicit loading:** relations are loaded only when the query asks for them, so no hidden query runs per entity (no "N+1" problem).
- **Explicit writes:** each call writes now, several entities are written in one transaction, and `transaction()` groups your own statements.
- **Migrations included:** SQL files generated from your entities.
- **Runtime agnostic:** php-fpm, FrankenPHP and its worker mode.

New to Eyrie? [Write a first query](getting-started.md), then read [how Eyrie works](guides/concepts.md).
