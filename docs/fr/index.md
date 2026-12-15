---
title: Eyrie
description: ORM pour PHP à la manière de LINQ, où les requêtes sont des closures traduites en SQL.
template: splash
# The title alone, instead of "Eyrie | Eyrie"
head:
  - tag: title
    content: Eyrie
hero:
  tagline: Un ORM pour PHP dans l'esprit de LINQ to Entities. Vos requêtes sont de simples closures PHP, Eyrie les traduit en SQL.
  image:
    light: ../assets/nest.svg
    dark: ../assets/nest-dark.svg
    alt: ""
  actions:
    - text: Démarrer
      link: getting-started/
      icon: right-arrow
    - text: Voir sur GitHub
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

- **Les requêtes sont du PHP :** autocomplétion, refactoring et analyse statique, sans langage de requête dans des chaînes.
- **Rapide :** chaque closure est traduite une seule fois, puis servie depuis la mémoire ou depuis opcache.
- **Des échecs explicites :** ce qui ne peut pas être traduit lève une exception, avec son fichier et sa ligne.
- **Migrations incluses :** des fichiers SQL générés à partir de vos entités.
- **Indépendant du runtime :** php-fpm, FrankenPHP et son mode worker.

Vous découvrez Eyrie ? [Écrivez une première requête](getting-started.md).
