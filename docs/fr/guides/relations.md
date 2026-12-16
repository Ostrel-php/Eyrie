---
title: Relations
description: Mapper les relations entre entités, les parcourir dans les requêtes et les charger.
source_blob: 7f1312b324c9
---

Eyrie mappe les relations many-to-one, one-to-many, one-to-one et many-to-many. Les requêtes les parcourent en PHP standard, et `include()` les charge.

## Mapper les relations

```php
use Eyrie\Mapping\Entity;
use Eyrie\Mapping\ReferencedBy;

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
    #[ReferencedBy(Order::class, 'user')]
    public array $orders;
}
```

- **Many-to-one :** une propriété typée par une entité. Sa colonne est le nom de la propriété en snake case suivi de `_id` : `user_id`, `country_id`. `#[ForeignKey('owner_id')]` définit une autre colonne. Un type nullable, comme `?Country`, correspond à une colonne nullable.
- **One-to-many :** une propriété `array` portant `#[ReferencedBy]`, qui indique l'entité de la collection et sa propriété many-to-one qui pointe en sens inverse.
- **Clé primaire :** la propriété `id`, ou la propriété marquée par `#[PrimaryKey]`.

Les deux autres types de relations :

```php
#[Entity(table: 'users')]
final class User
{
    // ...

    #[ReferencedBy(Profile::class, 'user')]
    public ?Profile $profile;

    /** @var list<Tag> */
    #[LinkedBy(Tag::class, table: 'user_tags')]
    public array $tags;
}
```

- **One-to-one :** l'entité qui porte la clé étrangère la mappe comme une relation many-to-one, ici `public User $user;` dans `Profile`. L'autre a une propriété nullable portant `#[ReferencedBy]`, qui indique cette propriété.
- **Many-to-many :** une propriété `array` portant `#[LinkedBy]`, qui indique l'entité de la collection et la table de liaison. Les colonnes de cette table sont les noms des classes en snake case suivis de `_id` : `user_id`, `tag_id`. `column:` et `targetColumn:` en définissent d'autres. Une table de liaison qui contient plus que les deux clés est mappée comme une entité.

Une seule clé étrangère suffit pour parcourir une relation dans les deux sens : la propriété typée d'un côté, `#[ReferencedBy]` de l'autre. Deux entités peuvent aussi porter chacune une clé étrangère vers l'autre, avec une propriété typée dans chacune : ce sont alors deux relations indépendantes, dont rien ne garantit la cohérence, et l'une des deux doit être nullable pour insérer la première ligne.

### Clés primaires composées

`#[PrimaryKey]` sur plusieurs propriétés forme une clé composée. Une propriété typée par une entité peut en faire partie, ou être la seule, ce qui convient à une table de liaison avec d'autres colonnes :

```php
#[Entity(table: 'order_lines')]
final class OrderLine
{
    public function __construct(
        #[PrimaryKey]
        public private(set) Order $order,
        #[PrimaryKey]
        public private(set) Product $product,
        public int $quantity,
    ) {
    }
}

$line = $db->from(OrderLine::class)->first();
echo $line->product->id;   // known without include()
$db->delete($db->reference(OrderLine::class, ['order' => 42, 'product' => 7]));
```

Les relations de la clé sont chargées comme des [références](writes.md) : leur propre clé est connue, et `include()` charge le reste.

Une relation vers une telle entité a une colonne pour chacune de celles de sa clé :

```php
#[Entity(table: 'shipments')]
final class Shipment
{
    public private(set) int $id;
    public OrderLine $line;           // line_order_id, line_product_id

    #[ForeignKey(['order' => 'old_order_id', 'product' => 'old_product_id'])]
    public ?OrderLine $replacement;
}
```

`#[ForeignKey]` donne d'autres noms, par propriété de la clé. Deux relations peuvent partager une colonne, comme un `tenant_id` qui commence chaque clé : elle est écrite une fois, et deux valeurs différentes sont refusées. Une clé stockée dans un type particulier, comme `uuid`, le déclare avec `#[Column(type: 'uuid')]`.

## Parcourir les relations dans les requêtes

Une closure suit une relation vers une seule entité avec `->` ou `?->`. Eyrie ajoute un `LEFT JOIN` pour chaque relation du chemin :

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

Une relation se compare à une entité, ou à une référence, par clé primaire :

```php
$db->from(Order::class)->where(fn(Order $o) => $o->user === $user);
$db->from(Order::class)->where(fn(Order $o) => in_array($o->user, $users, true));
```

## Charger les relations

Eyrie ne charge jamais une relation de lui-même. Une relation non chargée reste non initialisée, même avec une valeur par défaut, et la lire lève une `Error` : une requête cachée par entité (le problème « N+1 ») est impossible.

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

Pour traverser une collection, donnez une seconde closure : elle part des entités atteintes par la première, et ainsi de suite.

```php
// Three queries: the tags, their users, and the orders of these users
$tags = $db->from(Tag::class)->include(fn(Tag $t) => $t->users, fn(User $u) => $u->orders)->toList();
```

Chaque collection demande une requête de plus, quel que soit le nombre d'entités. Pour charger plusieurs relations depuis la même collection, retournez un tableau, ou appelez `include()` plusieurs fois : la collection n'est chargée qu'une fois.

Pour charger une partie d'une collection, filtrez-la avec `array_filter()`. La condition peut utiliser les relations de ses entités, mais pas le propriétaire de la collection :

```php
$users = $db->from(User::class)->include(fn(User $u) => array_filter($u->orders, fn(Order $o) => $o->amount > 100))->toList();
```

## Limites actuelles

- Une relation many-to-many ne peut pas lier une entité dont la clé primaire est composée, ou est elle-même une relation : déclarez sa table de liaison comme une entité.
- Une entité liée partagée par plusieurs lignes, ou par plusieurs collections, est un objet différent dans chacune d'elles.
