---
title: Relations
description: Mapper les relations entre entités, les parcourir dans les requêtes et les charger.
source_blob: f653966c217a
---

Eyrie mappe les relations many-to-one, one-to-many, one-to-one et many-to-many. Les requêtes les parcourent en PHP simple, et `include()` les charge.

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

`Country` est une autre entité, avec un `id` et un `code`.

- **Many-to-one :** une propriété typée avec une entité. Sa colonne est le nom de la propriété en snake case suivi de `_id` : `user_id`, `country_id`. `#[ForeignKey('owner_id')]` définit une autre colonne. Un type nullable, comme `?Country`, mappe une colonne nullable.
- **One-to-many :** une propriété `array` portant `#[ReferencedBy]`, qui nomme l'entité de la collection et sa propriété many-to-one qui pointe en retour.
- **Clé primaire :** la propriété `id`, ou la propriété marquée avec `#[PrimaryKey]`. Une entité qui n'a ni l'une ni l'autre lève une `Eyrie\Exception\MappingException` (`User has no primary key: add an $id property or mark one with #[PrimaryKey]`).

Le mapping d'une classe est lu et vérifié la première fois qu'Eyrie l'utilise, dans une requête ou une écriture : une relation incorrecte lève une `Eyrie\Exception\MappingException` à ce moment-là. La [règle PHPStan](code-tools.md#phpstan) et `eyrie:lint` la signalent plus tôt, là où une requête utilise l'entité. Les attributs sont décrits dans la [référence du mapping](../api/mapping.md).

Les deux autres types de relations :

```php
use Eyrie\Mapping\Entity;
use Eyrie\Mapping\LinkedBy;
use Eyrie\Mapping\ReferencedBy;

#[Entity(table: 'profiles')]
final class Profile
{
    public int $id;
    public User $user;
}

#[Entity(table: 'tags')]
final class Tag
{
    public int $id;
    public string $name;

    /** @var list<User> */
    #[LinkedBy(User::class, table: 'user_tags')]
    public array $users;
}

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

- **One-to-one :** l'entité qui contient la clé étrangère la mappe comme une relation many-to-one, ici `public User $user;` dans `Profile`. L'autre a une propriété nullable portant `#[ReferencedBy]`, qui nomme cette propriété. La migration générée rend unique l'index de la clé étrangère, afin qu'un utilisateur n'ait qu'un seul profil : voir [Migrations](migrations.md#décrire-les-tables).
- **Many-to-many :** une propriété `array` portant `#[LinkedBy]`, qui nomme l'entité de la collection et la table de liaison. Les colonnes de cette table sont les noms des classes en snake case suivis de `_id` : `user_id`, `tag_id`. `column:` et `targetColumn:` en définissent d'autres. Une table de liaison qui contient plus que les deux clés est mappée comme une entité. La même table peut être mappée des deux côtés, comme `$users` dans `Tag` ci-dessus.

Une seule clé étrangère suffit pour parcourir une relation dans les deux sens : la propriété typée d'un côté, `#[ReferencedBy]` de l'autre. Deux entités peuvent aussi contenir chacune une clé étrangère vers l'autre, avec une propriété typée dans chacune : ce sont deux relations indépendantes, que rien ne maintient cohérentes, et l'une d'elles doit être nullable pour insérer la première ligne.

### Clés primaires composées

`#[PrimaryKey]` sur plusieurs propriétés crée une clé composée. Une propriété typée avec une entité peut en faire partie, ou être la seule, ce qui convient à une table de liaison avec davantage de colonnes :

```php
use Eyrie\Mapping\Entity;
use Eyrie\Mapping\PrimaryKey;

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
echo $line->product->id;   // connu sans include()
$db->delete($db->reference(OrderLine::class, ['order' => 42, 'product' => 7]));
```

Les relations de la clé sont chargées comme des [références](writes.md#faire-référence-à-une-entité-sans-la-charger) : leur propre clé est connue, et `include()` charge le reste.

Une relation vers une telle entité a une colonne pour chaque élément de sa clé :

```php
use Eyrie\Mapping\Entity;
use Eyrie\Mapping\ForeignKey;

#[Entity(table: 'shipments')]
final class Shipment
{
    public private(set) int $id;
    public OrderLine $line;           // line_order_id, line_product_id

    #[ForeignKey(['order' => 'old_order_id', 'product' => 'old_product_id'])]
    public ?OrderLine $replacement;
}
```

`#[ForeignKey]` donne d'autres noms, par propriété de la clé. Deux relations peuvent partager une colonne, comme un `tenant_id` qui commence chaque clé : elle est écrite une seule fois, et deux valeurs différentes sont refusées. Une clé stockée dans un type particulier, comme `uuid`, le déclare avec `#[Column(type: 'uuid')]`.

## Parcourir les relations dans les requêtes

Une closure suit une relation vers une entité avec `->` ou `?->`. Eyrie ajoute un `LEFT JOIN` pour chaque relation du chemin :

```php
$db->from(Order::class)->where(fn(Order $o) => $o->user->country?->code === 'GB');
```

Plusieurs closures qui parcourent la même relation partagent une seule jointure. `$u->country === null` compare la colonne `country_id`.

`->` et `?->` donnent le même `LEFT JOIN`. Lorsque la ligne liée est absente, ses propriétés valent `NULL` en SQL, comme `?->` donne `null` en PHP. Écrivez `?->` sur une relation nullable, comme `$u->country?->code`, afin que la closure garde sa signification en PHP et que l'analyse statique l'accepte. Les règles de `null` sont dans les [Règles de traduction](translation.md#valeurs-nulles).

Une collection se lit avec les fonctions de tableau de PHP :

| PHP | Signification | SQL |
|---|---|---|
| `array_any($u->orders, fn(Order $o) => $o->amount > 100)` | Au moins une commande correspond | `EXISTS (...)` |
| `array_all($u->orders, fn(Order $o) => $o->amount < 100)` | Toutes les commandes correspondent, ou il n'y en a aucune | `NOT EXISTS (...)` |
| `count($u->orders)` | Nombre de commandes | `(SELECT COUNT(*) ...)` |

La closure donnée à `array_any()` et `array_all()` peut lire les entités qui l'entourent :

```php
$db->from(User::class)->where(fn(User $u) => array_any($u->orders, fn(Order $o) => $o->amount > $u->age));
```

Les relations peuvent aussi être utilisées dans `orderBy()` et `select()` :

```php
$db->from(User::class)->select(fn(User $u) => ['email' => $u->email, 'orders' => count($u->orders)]);
```

Une relation est comparée à une entité, ou à une référence, par clé primaire :

```php
$db->from(Order::class)->where(fn(Order $o) => $o->user === $user);
$db->from(Order::class)->where(fn(Order $o) => in_array($o->user, $users, true));
```

## Charger les relations

Eyrie ne charge jamais une relation de lui-même. Une relation qui n'est pas chargée reste non initialisée, même lorsqu'elle a une valeur par défaut ou qu'elle est nullable. La lire lève une `Error` de PHP, `Typed property User::$country must not be accessed before initialization` : une requête cachée par entité (le problème « N+1 ») ne peut pas se produire.

`include()` charge les relations avec les entités :

```php
// Une requête : l'utilisateur et le pays sont joints
$orders = $db->from(Order::class)->include(fn(Order $o) => $o->user->country)->toList();

// Deux requêtes : les utilisateurs, puis toutes leurs commandes en une fois
$users = $db->from(User::class)->include(fn(User $u) => $u->orders)->toList();

// Plusieurs relations
$users = $db->from(User::class)->include(fn(User $u) => [$u->orders, $u->country])->toList();
```

Une collection est chargée par une seconde requête, `WHERE user_id = ANY(?)` sur PostgreSQL et `WHERE user_id IN (...)` sur les autres bases de données, quel que soit le nombre d'utilisateurs. Elle est triée par clé primaire, sauf si elle a un [ordre](#collections-triées-et-indexées). Une relation many-to-one absente vaut `null`.

`include()` est ignoré par `select()`, qui ne lit que les colonnes dont il a besoin.

Pour traverser une collection, donnez une seconde closure : elle part des entités atteintes par la première, et ainsi de suite.

```php
// Trois requêtes : les tags, leurs utilisateurs, et les commandes de ces utilisateurs
$tags = $db->from(Tag::class)->include(fn(Tag $t) => $t->users, fn(User $u) => $u->orders)->toList();
```

Chaque collection demande une requête de plus, quel que soit le nombre d'entités. Pour charger plusieurs relations depuis la même collection, retournez un tableau, ou appelez `include()` plusieurs fois : la collection est chargée une seule fois.

Pour charger une partie d'une collection, filtrez-la avec `array_filter()`. La condition peut utiliser les relations de ses entités, mais pas le propriétaire de la collection :

```php
$users = $db->from(User::class)->include(fn(User $u) => array_filter($u->orders, fn(Order $o) => $o->amount > 100))->toList();
```

## Collections triées et indexées

`orderBy:` donne l'ordre d'une collection, et `indexBy:` ses clés, sur `#[ReferencedBy]` et `#[LinkedBy]` :

```php
use Eyrie\Mapping\Entity;
use Eyrie\Mapping\LinkedBy;
use Eyrie\Mapping\ReferencedBy;

#[Entity(table: 'products')]
final class Product
{
    public int $id;

    /** @var list<Picture> */
    #[ReferencedBy(Picture::class, 'product', orderBy: ['position' => \SortDirection::Ascending])]
    public array $pictures;

    /** @var array<string, Translation> par locale */
    #[ReferencedBy(Translation::class, 'product', indexBy: 'locale')]
    public array $translations;

    /** @var array<string, Category> par nom */
    #[LinkedBy(Category::class, table: 'product_categories', orderBy: ['name' => \SortDirection::Ascending], indexBy: 'name')]
    public array $categories;
}

$product = $db->from(Product::class)->include(fn(Product $p) => [$p->pictures, $p->translations])->first();
$product->translations['fr']->title;
```

- **`orderBy` :** des propriétés de l'entité de la collection, chacune avec un `\SortDirection`, l'énumération de PHP 8.6 (disponible sur PHP 8.4 et 8.5 par `symfony/polyfill-php86`). Une propriété d'un objet valeur est nommée par son chemin, comme `'price.amount'`. La clé primaire suit, pour que deux chargements donnent le même ordre. Les valeurs `null` viennent en dernier par ordre croissant, comme dans [`orderBy()`](queries.md#trier).
- **`indexBy` :** une propriété de l'entité de la collection, ou le chemin d'une propriété dans un objet valeur : un `int`, une `string` ou une énumération typée, qui ne peut pas être nulle. Ses valeurs sont les clés du tableau ; pour une énumération, la clé est sa valeur. Deux entités d'une même collection avec la même clé lèvent une `Eyrie\Exception\LogicException` : ajoutez un `#[Unique]` sur la propriété et la clé étrangère, pour que la base de données les refuse d'abord.

Les deux s'appliquent aux collections chargées par `include()`, y compris avec `array_filter()`. Une propriété inconnue, une relation, ou une clé qui peut être nulle lève une `Eyrie\Exception\MappingException` lorsqu'une requête inclut la collection, et est signalée avant par la [règle PHPStan, `eyrie:lint`](code-tools.md#phpstan) et `eyrie:schema:check`. Dans une requête, `array_any()`, `array_all()` et `count()` lisent une collection indexée comme une autre.

## Limites actuelles

- Une relation many-to-many ne peut pas lier une entité dont la clé primaire est composée, ou est elle-même une relation : mappez sa table de liaison avec une entité.
- Une entité liée partagée par plusieurs lignes, ou par plusieurs collections, est un objet différent dans chacune d'elles.
