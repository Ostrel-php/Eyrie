---
title: Écrire des requêtes
description: Filtrer, trier, paginer et projeter avec Eyrie.
source_blob: 22044282ae60
---

Une requête commence par `$db->from(Entity::class)` et enchaîne des opérateurs. Chaque opérateur retourne une nouvelle requête : une requête peut être conservée et réutilisée comme base.

```php
$active = $db->from(User::class)->where(fn(User $u) => $u->status === UserStatus::Active);

$recent = $active->orderByDescending(fn(User $u) => $u->createdAt)->take(10);
$adults = $active->where(fn(User $u) => $u->age >= 18);
```

## Filtrer

`where()` prend une closure à un seul paramètre, l'entité, qui retourne une condition. Plusieurs `where()` sont combinés avec `AND` :

```php
$db->from(User::class)
    ->where(fn(User $u) => $u->age >= $min)
    ->where(fn(User $u) => str_ends_with($u->email, '@example.com'));
```

Les variables utilisées par la closure sont lues à l'exécution de la requête et envoyées comme paramètres SQL : elles ne sont jamais concaténées dans le SQL.

## Trier

`orderBy()` trie par ordre croissant, `orderByDescending()` par ordre décroissant. Chaque appel ajoute une clé de tri :

```php
$db->from(User::class)
    ->orderByDescending(fn(User $u) => $u->createdAt)
    ->orderBy(fn(User $u) => strtolower($u->email));
```

`orderBy()` accepte aussi un `SortDirection`, l'enum de PHP 8.6, disponible sur PHP 8.4 et 8.5 via `symfony/polyfill-php86` :

```php
->orderBy(fn(User $u) => $u->age, \SortDirection::Descending)
```

## Paginer

`skip()` et `take()` sont traduits en `OFFSET` et `LIMIT` :

```php
$page = $db->from(User::class)->orderBy(fn(User $u) => $u->id)->skip(40)->take(20)->toList();
```

## Projections

`select()` ne lit que les colonnes nécessaires et construit directement le résultat, sans créer d'entités.

Dans une classe, avec des arguments positionnels ou nommés :

```php
$summaries = $db->from(User::class)
    ->select(fn(User $u) => new UserSummary($u->id, label: $u->firstName . ' ' . $u->lastName))
    ->toList();
```

Dans un tableau, ou en une seule valeur :

```php
$rows = $db->from(User::class)->select(fn(User $u) => ['id' => $u->id, 'email' => $u->email])->toList();
$emails = $db->from(User::class)->select(fn(User $u) => $u->email)->toList();
```

Une propriété sélectionnée telle quelle conserve son type PHP : une date est un `DateTimeImmutable`, une enum est un cas d'enum. Une valeur qui ne dépend pas de l'entité, comme une variable, est transmise au résultat sans passer par la base de données.

## Exécuter une requête

| Méthode | Retourne |
|---|---|
| `toList()` | Toutes les lignes, sous forme d'entités ou de projection |
| `first()` | La première ligne, ou `null` |
| `toSql()` | Le SQL et ses paramètres, sans exécuter la requête |
