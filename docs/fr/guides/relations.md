---
title: Relations
description: Mapper les relations entre entités, les parcourir dans les requêtes et les charger.
source_blob: 34fbd74b643c
---

Eyrie mappe les relations many-to-one et one-to-many. Les requêtes les parcourent en PHP standard, et `include()` les charge.

## Mapper les relations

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

- **Many-to-one :** une propriété typée par une entité. Sa colonne est le nom de la propriété en snake case suivi de `_id` : `user_id`, `country_id`. `#[ManyToOne(column: 'owner_id')]` définit une autre colonne. Un type nullable, comme `?Country`, correspond à une colonne nullable.
- **One-to-many :** une propriété `array` portant `#[OneToMany]`, qui indique l'entité de la collection et sa propriété many-to-one qui pointe en sens inverse.
- **Clé primaire :** la propriété `id`, ou la propriété marquée par `#[Id]`.

## Parcourir les relations dans les requêtes

Une closure suit une relation many-to-one avec `->` ou `?->`. Eyrie ajoute un `LEFT JOIN` pour chaque relation du chemin :

```php
$db->from(Order::class)->where(fn(Order $o) => $o->user->country?->code === 'GB');
```

Plusieurs closures qui parcourent la même relation partagent une seule jointure. `$u->country === null` compare la colonne `country_id`.

Une collection se lit avec les fonctions de tableau de PHP :

| PHP | Signification | SQL |
|---|---|---|
| `array_any($u->orders, fn(Order $o) => $o->amount > 100)` | Au moins une commande correspond | `EXISTS (...)` |
| `array_all($u->orders, fn(Order $o) => $o->amount < 100)` | Toutes les commandes correspondent, ou il n'y en a aucune | `NOT EXISTS (...)` |
| `count($u->orders)` | Nombre de commandes | `(SELECT COUNT(*) ...)` |

La closure passée à `array_any()` et `array_all()` peut lire les entités qui l'entourent :

```php
$db->from(User::class)->where(fn(User $u) => array_any($u->orders, fn(Order $o) => $o->amount > $u->age));
```

Les relations peuvent aussi être utilisées dans `orderBy()` et `select()` :

```php
$db->from(User::class)->select(fn(User $u) => ['email' => $u->email, 'orders' => count($u->orders)]);
```

## Charger les relations

Eyrie ne charge jamais une relation de lui-même. Une relation non chargée reste non initialisée, et la lire lève une `Error` : une requête cachée par entité (le problème « N+1 ») est impossible.

`include()` charge les relations avec les entités :

```php
// One query: the user and the country are joined
$orders = $db->from(Order::class)->include(fn(Order $o) => $o->user->country)->toList();

// Two queries: the users, then all their orders at once
$users = $db->from(User::class)->include(fn(User $u) => $u->orders)->toList();

// Several relations
$users = $db->from(User::class)->include(fn(User $u) => [$u->orders, $u->country])->toList();
```

Une collection est chargée par une seconde requête, `WHERE user_id = ANY(...)`, triée par clé primaire, quel que soit le nombre d'utilisateurs. Une relation many-to-one absente vaut `null`.

`include()` est ignoré par `select()`, qui ne lit que les colonnes nécessaires.

## Limites actuelles

- Les relations many-to-many et one-to-one, ainsi que les clés composites, ne sont pas encore prises en charge.
- `include()` ne peut pas encore traverser une collection, comme le produit de chaque commande d'un utilisateur.
- Une entité liée partagée par plusieurs lignes est un objet différent dans chaque ligne.
