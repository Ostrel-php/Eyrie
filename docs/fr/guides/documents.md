---
title: Documents MongoDB
description: "Stocker des classes comme documents de MongoDB, et les interroger avec les mêmes closures que les entités : objets embarqués, listes, références, index."
source_blob: 08a1f56a68ad
---

Eyrie stocke aussi des classes dans MongoDB : les objets embarqués et les listes sont conservés dans un seul document, et interrogés avec les closures que vous connaissez déjà des entités.

:::caution[Expérimental]
Le mapper de documents est apparu dans Eyrie 1.3. Son API peut changer dans une version mineure, contrairement au reste d'Eyrie. Le changelog liste chaque changement.
:::

Il nécessite MongoDB 8.0 ou plus récent, et l'[extension `mongodb`][extension] de PHP. La bibliothèque `mongodb/mongodb` n'est pas nécessaire.

## Se connecter

```php
use Eyrie\Document\DocumentStore;
use MongoDB\Driver\Manager;

$store = new DocumentStore(
    new Manager('mongodb://localhost:27017/?replicaSet=rs0'),
    database: 'shop',
    cacheDir: __DIR__.'/var/eyrie',
);
```

- Un `DocumentStore` est aux documents ce qu'un `Database` est aux entités. Une application peut avoir les deux, avec le même `cacheDir`.
- En production, passez `autoReload: false`, comme pour un [`Database`](configuration.md#lobjet-database).
- Une application qui utilise `mongodb/mongodb` donne sa connexion : `$client->getManager()`.
- **Les transactions nécessitent un replica set,** même d'un seul serveur (`mongod --replSet rs0`) : MongoDB ne les propose que là. Écrire plusieurs documents en un appel en utilise une. MongoDB Atlas a toujours un replica set.

Dans un framework, le store est un service : voir [Symfony](symfony.md#documents-mongodb) et [Laravel](laravel.md#documents-mongodb).

## Décrire les documents

Les exemples de cette page utilisent ces classes :

```php
use Eyrie\Document\Mapping\Document;
use Eyrie\Document\Mapping\ListOf;
use Eyrie\Document\Mapping\StoredAs;
use Eyrie\Mapping\Index;
use Eyrie\Mapping\ReferencedBy;
use Eyrie\Mapping\Unique;
use Eyrie\Mapping\ValueObject;
use MongoDB\BSON\ObjectId;

#[Document(collection: 'customers')]
final class Customer
{
    public private(set) ObjectId $id;                // _id, donné par insert()

    /** @var list<Order> */
    #[ReferencedBy(Order::class, 'customer')]
    public private(set) array $orders;               // non stocké : chargé par include()

    public function __construct(
        #[Unique]
        public string $email,
        public string $country,
    ) {
    }
}

#[ValueObject]
final readonly class Address
{
    public function __construct(public string $city, public string $country)
    {
    }
}

#[ValueObject]
final readonly class Line
{
    public function __construct(public string $sku, public int $quantity, public int $price)
    {
    }
}

#[Document(collection: 'orders')]
#[Index('createdAt', 'id')]
final class Order
{
    public private(set) ObjectId $id;

    /**
     * @param list<Line>   $lines
     * @param list<string> $tags
     */
    public function __construct(
        #[Index]
        public Customer $customer,                   // un autre document : sa clé est stockée
        public Address $shipping,                    // embarqué
        #[ListOf(Line::class)]
        public array $lines,                         // une liste d'objets embarqués
        #[ListOf('string')]
        public array $tags = [],
        public int $total = 0,
        public ?string $note = null,
        #[StoredAs('created')]
        public DateTimeImmutable $createdAt = new DateTimeImmutable(),
    ) {
    }
}
```

Le type d'une propriété dit ce qui est stocké :

| Propriété | Stockée comme |
|---|---|
| `int`, `float`, `string`, `bool`, `ObjectId`, enum avec valeur, date | une valeur |
| une classe avec `#[ValueObject]` | un objet embarqué, ou une seule valeur quand l'attribut a `from:` et `to:` |
| une classe avec `#[Document]` | la clé du document |
| `array` avec `#[ListOf]` | une liste, dont les éléments suivent les mêmes règles |
| `array` sans `#[ListOf]` | des données libres : stockées telles quelles, et les requêtes n'y regardent pas |

- **La clé** est la propriété `$id`, ou celle qui porte `#[PrimaryKey]`. Un `ObjectId` est donné par `insert()`. Tout autre type, comme `int` ou un `Uuid`, est donné par vous.
- **Un champ porte le nom de sa propriété.** `#[StoredAs]` en donne un autre.
- **`null` n'est pas écrit,** et un champ absent est lu comme `null`. Un champ absent pour une propriété qui ne peut pas être `null` lève une `MappingException` qui nomme le document : laissez la propriété accepter `null` jusqu'à ce qu'un [`update()`](#écrire) ait rempli les anciens documents.
- **Les dates** sont stockées en UTC, avec les millisecondes : MongoDB ne conserve pas les microsecondes.
- `#[Version]`, `#[NotMapped]`, [`#[Tenant]` et `#[SoftDelete]`](#tenants-soft-delete-et-filtres) ont le même sens que sur une entité. Les attributs propres au SQL, comme `#[Column]` ou `#[ForeignKey]`, sont refusés.

## Écrire

```php
$ada = new Customer('ada@example.com', 'FR');
$order = new Order($ada, new Address('Paris', 'FR'), [new Line('LAMP', 2, 3000), new Line('CABLE', 1, 500)], ['new'], 6500);
$store->insert($ada, $order);             // les deux, ou aucun

$order->note = 'Fragile';
$store->update($order);                   // écrit toutes les propriétés

$tracker = $store->track($order);
$order->total = 7000;
$tracker->save();                         // n'écrit que le total

$store->upsert(fn(Customer $c) => $c->email, new Customer('ada@example.com', 'BE'));
```

`update()` ne remplace jamais un document : les champs que la classe ne connaît pas sont conservés. Un objet embarqué est écrit en entier.

Sans charger les documents, `update()` et `delete()` d'une requête modifient tous ceux qui correspondent en une seule commande :

```php
$store->from(Order::class)
    ->where(fn(Order $o) => $o->total > 5000)
    ->update(fn(Order $o) => ['total' => $o->total - 500]);
```

### Modifier une liste

Deux requêtes HTTP qui chargent le même document, ajoutent un élément à sa liste et l'enregistrent perdent l'un des deux éléments : la seconde écrit la liste telle qu'elle l'a lue. `update()` laisse le serveur modifier la liste, et les deux éléments sont là :

```php
$orders = $store->from(Order::class)->where(fn(Order $o) => $o->customer === $ada);

$orders->update(fn(Order $o) => ['tags' => [...$o->tags, 'gift']]);
$orders->update(fn(Order $o) => ['tags' => array_values(array_filter($o->tags, fn(string $t) => $t !== 'new'))]);
```

Utilisez-le pour une liste que plusieurs requêtes HTTP modifient. Sinon, un `#[Version]` sur le document fait lever une `StaleEntityException` à la seconde.

### Transactions

```php
$store->transaction(function (DocumentStore $store) use ($order): void {
    $store->delete($order);
    $store->from(Customer::class)->where(fn(Customer $c) => $c->country === 'BE')->update(fn(Customer $c) => ['country' => 'FR']);
});
```

- Quand la closure lève une exception, tout est annulé. MongoDB n'a pas de savepoint : une erreur dans une transaction imbriquée annule aussi celle qui l'entoure.
- Deux transactions qui modifient le même document ne s'attendent pas : la seconde lève une `Eyrie\Exception\WriteConflictException`. Exécutez-la de nouveau depuis son début, avec des documents rechargés.

## Interroger

Les opérateurs sont ceux d'une requête sur les entités : `where()`, `orderBy()`, `select()`, `groupBy()`, `take()`, `page()`, `count()`, les agrégats. Voir [Écrire des requêtes](queries.md).

```php
$store->insert(
    $alan = new Customer('alan@example.com', 'UK'),
    new Order($alan, new Address('London', 'UK'), [new Line('LAMP', 4, 3000), new Line('DESK', 1, 20000)], ['gift'], 32000),
    new Order($alan, new Address('Lyon', 'FR'), [new Line('CABLE', 8, 500)], total: 4000),
);

$found = $store->from(Order::class)
    ->where(fn(Order $o) => $o->shipping->country === 'FR')
    ->where(fn(Order $o) => array_any($o->lines, fn(Line $l) => $l->sku === 'CABLE' && $l->quantity > 3))
    ->orderByDescending(fn(Order $o) => $o->createdAt)
    ->toList();

$summaries = $store->from(Order::class)
    ->select(fn(Order $o) => ['city' => $o->shipping->city, 'lines' => count($o->lines), 'gift' => in_array('gift', $o->tags, true)])
    ->toList();
```

Une liste se lit avec `array_any()`, `array_all()`, `in_array()`, `count()`, et se calcule avec `array_filter()`, `array_map()` et `array_sum()` :

```php
$totals = $store->from(Order::class)
    ->select(fn(Order $o) => array_sum(array_map(fn(Line $l) => $l->price * $l->quantity, $o->lines)))
    ->toList();
```

`toCommand()` donne la commande sans l'exécuter, comme le fait `toSql()`. Une valeur est toujours comparée comme une valeur : un formulaire qui envoie `['$ne' => '']` ne peut pas changer la requête.

### Les éléments d'une liste

`elements()` interroge les éléments eux-mêmes, au lieu des documents qui les contiennent. Les closures qui suivent peuvent recevoir le document en second paramètre :

```php
$lamps = $store->from(Order::class)
    ->elements(fn(Order $o) => $o->lines)
    ->where(fn(Line $l, Order $o) => $l->sku === 'LAMP' && $o->total > 10000)
    ->select(fn(Line $l, Order $o) => ['city' => $o->shipping->city, 'quantity' => $l->quantity])
    ->toList();

$best = $store->from(Order::class)
    ->elements(fn(Order $o) => $o->lines)
    ->groupBy(
        fn(Line $l) => $l->sku,
        fn(string $sku, array $lines) => ['sku' => $sku, 'sold' => array_sum(array_column($lines, 'quantity'))],
    )
    ->orderByDescending(fn(array $group) => $group['sold'])
    ->take(10)
    ->toList();
```

### Ce qui diffère des entités

| | Entités | Documents |
|---|---|---|
| Ordre des `null` | en dernier | en premier, comme dans les index de MongoDB |
| `mb_strtolower()` | partout | seulement comparé à un texte, ou dans `str_contains()`, `str_starts_with()` et `str_ends_with()` : MongoDB ne change la casse que des lettres ASCII |
| Une propriété d'un autre objet | jointe | refusée pour un autre document : voir [ci-dessous](#références) |
| Ce qui n'a pas de closure | `fromSql()` | `fromPipeline()` |
| `forUpdate()`, `link()`, `call()`, `#[Check]`, `#[Trigger]` | oui | non |

Les autres [règles de traduction](translation.md) s'appliquent, [valeurs nulles](translation.md#valeurs-nulles) comprises. Une closure qui ne peut pas être traduite lève une exception, et la [règle PHPStan](code-tools.md#phpstan) la signale.

## Références

Un document fait référence à un autre par sa clé. `include()` le charge, avec une requête de plus par référence, quel que soit le nombre de documents :

```php
$withCustomers = $store->from(Order::class)
    ->include(fn(Order $o) => $o->customer)
    ->toList();

$customers = $store->from(Customer::class)
    ->include(fn(Customer $c) => array_filter($c->orders, fn(Order $o) => $o->total > 10000))
    ->toList();
```

Une référence qui n'est pas incluse ne contient que sa clé : lire une autre propriété lève une exception. `$store->reference(Customer::class, $id)` en crée une sans requête.

Une condition lit la clé d'une référence (`$o->customer->id`, `$o->customer === $ada`), et rien d'autre : MongoDB joindrait tous les documents avant de les filtrer. Interrogez d'abord l'autre collection, dont les clés sont ensuite envoyées :

```php
$french = $store->from(Customer::class)->where(fn(Customer $c) => $c->country === 'FR');

$theirOrders = $store->from(Order::class)
    ->where(fn(Order $o) => in_array($o->customer, $french->toList(), true))
    ->toList();
```

Quand la plupart des requêtes en ont besoin, embarquez la valeur dans le document, ou utilisez les entités. MongoDB n'a pas de clés étrangères : une référence vers un document supprimé est chargée comme `null`, ou lève une exception quand la propriété ne peut pas être `null`.

## Index

Il n'y a pas de migrations. `#[Index]` et `#[Unique]` décrivent les index, sur une propriété, ou sur la classe pour plusieurs propriétés. Ils peuvent traverser les objets embarqués et les listes : `#[Index('lines.sku')]`. Deux commandes les comparent à la base de données :

| Commande | Ce qu'elle fait |
|---|---|
| `eyrie:indexes:check` | Liste les index absents ou différents, et échoue quand il y en a : exécutez-la en CI. Ceux qu'aucun document ne déclare, comme un index de texte, sont listés sans la faire échouer. |
| `eyrie:indexes:create` | Crée ceux qui manquent : exécutez-la au déploiement. |

Eyrie ne supprime et ne remplace jamais un index : la commande affiche ce qu'il faut exécuter. Un index unique sur une propriété qui peut être `null` laisse de côté les documents sans valeur, et plusieurs peuvent donc ne pas en avoir.

Sans framework, retournez-les depuis [`eyrie.php`](migrations.md#sans-framework), seuls ou dans un tableau avec les migrations, puis exécutez `vendor/bin/eyrie indexes:check` :

```php
use Eyrie\Document\Indexes;

return new Indexes($store, [__DIR__.'/src']);
```

- **`page()`** a besoin d'un index sur les propriétés du tri suivies de la clé, comme `#[Index('createdAt', 'id')]` ci-dessus : la dernière page est alors aussi rapide que la première.
- **Un index sur une liste** sert aussi à `array_any()`, `in_array()` et `elements()`.
- **Une condition calculée ne peut pas utiliser d'index,** comme `$o->total * 2 > 100`, ni la comparaison de deux champs. Dans une condition qui a les deux, la partie simple l'utilise toujours.

## Tenants, soft delete et filtres

`#[Tenant]`, `#[SoftDelete]` et les filtres fonctionnent [comme pour les entités](soft-delete-and-tenants.md), avec les mêmes méthodes : `forTenant()`, `allTenants()`, `softDelete()`, `restore()`, `withDeleted()`, `filtered()`. Une différence : l'index d'un `#[Unique]` n'a pas de `where:`, et contient aussi les documents supprimés.

## Étapes d'une agrégation

`fromPipeline()` part des étapes d'une [agrégation][aggregation], pour ce qui n'a pas de closure, comme une recherche ou un graphe. Tous les opérateurs s'appliquent aux documents qu'elles retournent :

```php
$sample = $store->fromPipeline(Order::class, [['$sample' => ['size' => 100]]])
    ->where(fn(Order $o) => $o->total > 1000)
    ->toList();
```

N'écrivez jamais une valeur reçue d'une requête HTTP comme clé d'une étape : MongoDB l'exécuterait comme un opérateur. Dans une valeur, encadrez-la : `['$literal' => $value]`.

## Préchauffer le cache

Les closures sont traduites une seule fois, comme celles des entités. `cache:warmup` (Symfony) et `eyrie:warm` (Laravel) traduisent les deux. Sans framework, appelez `$store->warm([__DIR__.'/src'])` au déploiement : voir [Cache et runtimes](runtimes.md#sans-framework).

## Ce qui n'est pas disponible

Les jointures (`$lookup`), `Decimal128`, la validation par le serveur, les change streams, les champs chiffrés, et les index de texte, vectoriels, géographiques et à expiration. Les bases de données qui imitent MongoDB, comme Amazon DocumentDB, ne sont pas testées.

Voir la [référence de l'API](../api/documents.md), et l'[ADR 0025][adr-0025] pour les mesures derrière ces choix.

[extension]: https://www.php.net/manual/en/mongodb.installation.php
[aggregation]: https://www.mongodb.com/docs/manual/aggregation/
[adr-0025]: https://github.com/Ostrel-php/Eyrie/blob/main/docs/adr/0025-document-mapper.md
