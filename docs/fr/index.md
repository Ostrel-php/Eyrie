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
source_blob: 6deb0799e338
---

```php
$users = $db->from(User::class)
    ->where(fn(User $u) => $u->age >= $min && str_starts_with($u->email, $prefix))
    ->orderByDescending(fn(User $u) => $u->createdAt)
    ->select(fn(User $u) => new UserSummary($u->id, $u->email))
    ->toList();
```

- **Les requêtes sont du PHP :** autocomplétion, refactoring et analyse statique, sans langage de requête dans des chaînes.
- **Quatre bases de données :** PostgreSQL, MySQL 8.4, MariaDB 10.11 et SQLite 3.40, ou plus récentes.
- **Les documents aussi, à titre expérimental :** les mêmes closures interrogent [MongoDB](guides/documents.md).
- **Rapide :** chaque closure est traduite une seule fois, puis servie depuis la mémoire ou depuis opcache.
- **Des échecs explicites :** ce qui ne peut pas être traduit lève une exception, avec son fichier et sa ligne. Rien n'est évalué en mémoire à la place.
- **Un chargement explicite :** les relations ne sont chargées que lorsque la requête les demande, aucune requête cachée ne s'exécute donc pour chaque entité (pas de problème « N+1 »).
- **Des écritures explicites :** chaque appel écrit immédiatement, plusieurs entités sont écrites dans une seule transaction, et `transaction()` regroupe vos propres instructions.
- **Migrations incluses :** des fichiers SQL générés à partir de vos entités.
- **Indépendant du runtime :** php-fpm, FrankenPHP et son mode worker.

Vous découvrez Eyrie ? [Écrivez une première requête](getting-started.md), puis lisez [comment fonctionne Eyrie](guides/concepts.md).
