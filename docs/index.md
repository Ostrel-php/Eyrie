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
- **Fast:** each closure is translated once, then served from memory or from opcache.
- **Explicit failures:** what cannot be translated throws, with its file and line.
- **Migrations included:** SQL files generated from your entities.
- **Runtime agnostic:** php-fpm, FrankenPHP and its worker mode.

New to Eyrie? [Write a first query](getting-started.md).
