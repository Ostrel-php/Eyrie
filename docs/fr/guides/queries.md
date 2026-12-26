---
title: Écrire des requêtes
description: Filtrer, trier, paginer, projeter, grouper et verrouiller des lignes avec Eyrie.
source_blob: f2ef157e84c5
---

Une requête commence par `$db->from(Entity::class)` et enchaîne des opérateurs. Chaque opérateur retourne une nouvelle requête, et laisse inchangée celle sur laquelle il a été appelé : une requête peut être conservée et réutilisée comme base.

```php
use App\Entity\User;
use App\Entity\UserStatus;
use Eyrie\Database;

$active = $db->from(User::class)->where(fn(User $u) => $u->status === UserStatus::Active);

$recent = $active->orderByDescending(fn(User $u) => $u->createdAt)->take(10);
$adults = $active->where(fn(User $u) => $u->age >= 18);
```

`$db` est la `Eyrie\Database` créée dans [Démarrage](../getting-started.md#créer-lobjet-database). `$query->entity()` retourne la classe qu'une requête lit, comme `User::class`. Chaque méthode est listée dans la [référence de l'API](../api/query.md).

## Les entités de cette page

Les exemples utilisent ces entités. Les autres, comme `Product` ou `Job`, sont de simples entités avec les propriétés que l'exemple lit.

```php
namespace App\Entity;

use Eyrie\Mapping\Entity;
use Eyrie\Mapping\ReferencedBy;

enum UserStatus: string
{
    case Active = 'active';
    case Disabled = 'disabled';
}

#[Entity(table: 'countries')]
final class Country
{
    public int $id;
    public string $code;
}

#[Entity(table: 'users')]
final class User
{
    public int $id;
    public string $email;
    public string $firstName;
    public string $lastName;
    public int $age;
    public UserStatus $status;
    public ?Country $country;
    public \DateTimeImmutable $createdAt;

    /** @var list<Order> */
    #[ReferencedBy(Order::class, 'user')]
    public array $orders;
}

#[Entity(table: 'orders')]
final class Order
{
    public int $id;
    public int $amount;
    public User $user;
    public \DateTimeImmutable $placedAt;
}
```

[Relations](relations.md) explique comment `$country`, `$user` et `$orders` sont mappées.

## Quand la requête s'exécute

Construire une requête n'exécute aucun SQL. Les opérateurs (`where()`, `orderBy()`, `select()`, `include()`...) ne font qu'enregistrer ce que la requête doit faire. Le SQL s'exécute lorsqu'une méthode terminale est appelée :

| Méthode terminale | Exécute |
|---|---|
| `toList()`, `first()` | Un `SELECT` des résultats |
| `foreach ($query as $result)` | Un `SELECT` lu par lots |
| `page()` | Un `SELECT` d'une page |
| `count()`, `any()`, `sum()`, `average()`, `min()`, `max()` | Un `SELECT` d'une seule valeur |
| `delete()`, `update()`, `softDelete()` | Un `DELETE` ou un `UPDATE` des lignes correspondantes |

Les closures sont aussi traduites en SQL à ce moment-là : une closure qui ne peut pas être traduite lève une `Eyrie\Exception\UntranslatableExpression` à la première exécution de la requête, pas à l'appel de `where()`. `toSql()` traduit sans exécuter, et PHPStan ou `eyrie:lint` signalent l'erreur avant l'exécution du code (voir [Règles de traduction](translation.md#erreurs)). [Concepts](concepts.md) explique ce cycle de vie.

## Filtrer

`where()` prend une closure à un seul paramètre, l'entité, qui retourne une condition. Plusieurs `where()` sont combinés avec `AND` :

```php
$db->from(User::class)
    ->where(fn(User $u) => $u->age >= $min)
    ->where(fn(User $u) => str_ends_with($u->email, '@example.com'));
```

Pour un `OR`, écrivez `||` dans une même closure. Ce qui ne dépend pas de l'entité est décidé par PHP, ce qui permet un filtre optionnel : sans recherche, la seconde ligne ne filtre rien.

```php
->where(fn(User $u) => $u->age < 18 || $u->status === UserStatus::Disabled)
->where(fn(User $u) => $search === null || str_contains($u->email, $search))
```

Quand le nombre de conditions n'est connu qu'à l'exécution, `array_any()` en répète une pour chaque élément d'une liste avec `OR`, et `array_all()` avec `AND` :

```php
->where(fn(Product $p) => array_any($words, fn(string $w) => str_contains($p->name, $w)))
// WHERE (name LIKE ? OR name LIKE ?)
```

Les variables utilisées par la closure sont lues à l'exécution de la requête et envoyées comme paramètres SQL : elles ne sont jamais concaténées dans le SQL.

Ce qu'une closure peut contenir, et le SQL qu'elle devient, est listé dans les [Règles de traduction](translation.md).

## Trier

`orderBy()` trie par ordre croissant, `orderByDescending()` par ordre décroissant. Chaque appel ajoute une clé de tri :

```php
$db->from(User::class)
    ->orderByDescending(fn(User $u) => $u->createdAt)
    ->orderBy(fn(User $u) => strtolower($u->email));
```

Les valeurs `null` viennent en dernier par ordre croissant et en premier par ordre décroissant, sur toutes les bases de données, comme sur PostgreSQL.

`orderBy()` accepte aussi un `SortDirection`, l'enum de PHP 8.6, disponible sur PHP 8.4 et 8.5 via `symfony/polyfill-php86` :

```php
->orderBy(fn(User $u) => $u->age, \SortDirection::Descending)
```

Sans `orderBy()`, la base de données retourne les lignes dans un ordre quelconque, qui peut changer d'une exécution à l'autre.

## Paginer

`skip()` et `take()` sont traduits en `OFFSET` et `LIMIT` :

```php
$page = $db->from(User::class)->orderBy(fn(User $u) => $u->id)->skip(40)->take(20)->toList();
```

`page()` lit une page par curseur : elle commence après la dernière ligne de la page précédente, que la base trouve dans un index. Une page loin dans la liste est aussi rapide que la première, là où `OFFSET` lit toutes les lignes qui la précèdent.

```php
$page = $db->from(User::class)
    ->orderByDescending(fn(User $u) => $u->createdAt)
    ->page(20, $cursor);

$page->items;    // les utilisateurs de la page
$page->next;     // curseur de la page suivante, null sur la dernière
$page->previous; // curseur de la page précédente, null sur la première
```

`page()` retourne une [`Eyrie\Page`](../api/page.md). La première page ne prend pas de curseur, ou `null`. La clé primaire termine le tri : deux utilisateurs créés au même moment ne sont jamais sur deux pages. Un index sur les colonnes triées, puis la clé primaire, sert la requête.

`page()` lève :

- une `Eyrie\Exception\InvalidCursorException` lorsque le curseur est malformé, ou a été construit pour une requête avec un autre tri : répondez-y par une erreur 400 ;
- une `Eyrie\Exception\InvalidArgumentException` lorsque la taille est inférieure à 1 ;
- une `Eyrie\Exception\LogicException` lorsque la requête a `take()`, `skip()` ou `distinct()`.

Le curseur contient les valeurs triées d'une ligne, en base64, que n'importe qui peut lire : ne triez pas une page par curseur sur une valeur qui doit rester privée.

## Projections

`select()` ne lit que les colonnes dont vous avez besoin, et construit directement le résultat, sans créer d'entités.

Dans une classe, avec des arguments positionnels ou nommés :

```php
final readonly class UserSummary
{
    public function __construct(public int $id, public string $label)
    {
    }
}

$summaries = $db->from(User::class)
    ->select(fn(User $u) => new UserSummary($u->id, label: $u->firstName . ' ' . $u->lastName))
    ->toList();
```

Dans un tableau, ou une seule valeur :

```php
$rows = $db->from(User::class)->select(fn(User $u) => ['id' => $u->id, 'email' => $u->email])->toList();
$emails = $db->from(User::class)->select(fn(User $u) => $u->email)->toList();
```

Une propriété sélectionnée telle quelle conserve son type PHP : une date est une `DateTimeImmutable`, une enum est un cas d'enum. Une valeur qui ne dépend pas de l'entité, comme une variable, est transmise au résultat sans passer par la base de données. `include()` est ignoré avec `select()`.

`distinct()` conserve un seul des résultats égaux :

```php
$codes = $db->from(User::class)->select(fn(User $u) => $u->country?->code)->distinct()->toList();
```

## Compter et agréger

Ces méthodes exécutent la requête et retournent une seule valeur. Elles tiennent compte de `where()`, `take()` et `skip()` :

| Méthode | Retourne |
|---|---|
| `count()` | Le nombre de lignes. Après `distinct()`, le nombre de résultats distincts |
| `any()`, `any(fn(Order $o) => ...)` | Si une ligne correspond. La closure est une condition supplémentaire, comme dans `where()` |
| `sum(fn(Order $o) => $o->amount)` | La somme, `0` sans lignes, comme `array_sum([])` |
| `average(fn(Order $o) => $o->amount)` | La moyenne sous forme de `float`, ou `null` sans lignes |
| `min(...)`, `max(...)` | La plus petite ou la plus grande valeur, ou `null` sans lignes. Une propriété conserve son type PHP, comme une date |

La closure de `sum()`, `average()`, `min()` et `max()` doit retourner une seule valeur. Un tableau ou un objet lève une `Eyrie\Exception\LogicException`.

## Grouper

`groupBy()` prend la clé des groupes, puis une closure qui transforme chaque groupe en résultat. Cette closure reçoit la clé et les lignes du groupe, et les agrège avec les fonctions de PHP :

```php
$totals = $db->from(Order::class)->groupBy(
    fn(Order $o) => $o->user->country?->code,
    fn(?string $country, array $orders) => [
        'country' => $country,
        'orders' => count($orders),
        'total' => array_sum(array_column($orders, 'amount')),
        'largest' => max(array_map(fn(Order $o) => $o->amount, $orders)),
    ],
)->toList();
// SELECT "t0.user.country"."code", COUNT(*), SUM(t0."amount"), MAX(t0."amount") FROM "orders" t0 ... GROUP BY 1 ORDER BY 1
```

| PHP | SQL |
|---|---|
| `count($rows)` | `COUNT(*)` |
| `array_sum(array_column($rows, 'amount'))` | `SUM(amount)` |
| `array_sum(array_map(fn($o) => ..., $rows))` | `SUM(...)` |
| `min(...)`, `max(...)` de `array_column()` ou `array_map()` | `MIN(...)`, `MAX(...)` |

La closure de résultat garde sa signification en PHP : avec les mêmes groupes en mémoire, elle retourne les mêmes résultats.

`groupBy()` lève une `Eyrie\Exception\LogicException` lorsque `orderBy()`, `take()` ou `skip()` le précèdent (ils s'appliquent aux groupes : appelez-les après), ou lorsque la requête a `distinct()`, `forUpdate()` ou `forShare()`.

### Plusieurs valeurs dans une clé

La closure de la clé peut retourner un tableau. La closure du résultat lit ses valeurs dans la clé :

```php
$byStatusAndCountry = $db->from(Order::class)->groupBy(
    fn(Order $o) => ['status' => $o->status, 'country' => $o->user->country?->code],
    fn(array $key, array $orders) => [
        'status' => $key['status'],
        'country' => $key['country'],
        'total' => array_sum(array_column($orders, 'amount')),
    ],
)->toList();
// ... GROUP BY 1, 2 ORDER BY 1, 2
```

Les noms sont facultatifs : avec `[$o->status, $o->amount]`, le statut est `$key[0]`. Le résultat retourne les valeurs une par une, et non la `$key` entière.

### Filtrer et trier les groupes

`groupBy()` retourne un [`Eyrie\Groups`](../api/groups.md). Ses méthodes s'appliquent aux groupes, et leurs closures reçoivent le résultat de chaque groupe :

| Méthode | Effet |
|---|---|
| `where()` | Conserve les groupes dont le résultat correspond (`HAVING` en SQL) |
| `orderBy()`, `orderByDescending()` | Trie les groupes selon leur résultat |
| `take()`, `skip()` | Conserve les premiers groupes, ou les écarte |
| `count()` | Exécute la requête et retourne le nombre de groupes |
| `toList()`, `first()` | Exécute la requête et retourne les résultats, ou le premier ou `null` |
| `toSql()` | Retourne le SQL et ses paramètres, sans exécuter la requête |

Un `where()` avant `groupBy()` filtre les lignes, un `where()` après filtre les groupes :

```php
final readonly class Sales
{
    public function __construct(public string $product, public int $quantity)
    {
    }
}

$bestSellers = $db->from(OrderLine::class)
    ->where(fn(OrderLine $l) => $l->order->placedAt >= $start)
    ->groupBy(
        fn(OrderLine $l) => $l->product->name,
        fn(string $product, array $lines) => new Sales($product, array_sum(array_column($lines, 'quantity'))),
    )
    ->where(fn(Sales $s) => $s->quantity > 100)
    ->orderByDescending(fn(Sales $s) => $s->quantity)
    ->take(10)
    ->toList();
```

Une closure lit les clés d'un tableau, les paramètres promus d'un constructeur, ou le paramètre lui-même pour une valeur unique. Sans `orderBy()`, et pour des résultats égaux, les groupes sont triés par clé.

Les dates sont regroupées selon le texte de `format()`, dans le fuseau horaire de PHP :

```php
$byMonth = $db->from(Order::class)->groupBy(
    fn(Order $o) => $o->placedAt->format('Y-m'),
    fn(string $month, array $orders) => ['month' => $month, 'total' => array_sum(array_column($orders, 'amount'))],
)->toList();
```

## Autres entités

Une closure peut interroger une entité qu'aucune relation ne relie, avec `where()`, puis `any()`, `count()`, `sum()`, `average()`, `min()` ou `max()`. La liste d'une autre requête est aussi lue dans la même instruction :

```php
$db->from(User::class)->where(fn(User $u) => $db->from(Ban::class)->any(fn(Ban $b) => $b->email === $u->email));
// WHERE EXISTS (SELECT 1 FROM "bans" s1 WHERE (s1."email" = t0."email"))

$db->from(Product::class)->where(fn(Product $p) => $p->price > $db->from(Offer::class)->where(fn(Offer $o) => $o->sku === $p->sku)->max(fn(Offer $o) => $o->price));

$big = $db->from(Order::class)->where(fn(Order $o) => $o->amount > 1000)->select(fn(Order $o) => $o->user->id);
$db->from(User::class)->where(fn(User $u) => in_array($u->id, $big->toList(), true));
// WHERE t0."id" IN (SELECT ...)
```

Ces requêtes internes s'exécutent à l'intérieur du SQL de la requête externe : `$big->toList()` n'est pas appelée seule. En mémoire, ces closures exécuteraient une requête pour chaque élément, avec le même résultat.

## Des entités depuis du SQL brut

Certaines requêtes n'ont pas de closure : une requête récursive sur un arbre, un `UNION`, une fonction de fenêtre. `fromSql()` prend le `SELECT`, et commence une requête sur ses lignes :

```php
$tree = $db->fromSql(Category::class, <<<'SQL'
    WITH RECURSIVE tree AS (
        SELECT * FROM categories WHERE id = ?
        UNION ALL
        SELECT c.* FROM categories c JOIN tree t ON c.parent_id = t.id
    )
    SELECT * FROM tree
    SQL, [$root->id]);

$tree->where(fn(Category $c) => $c->isPublished)->orderBy(fn(Category $c) => $c->name)->toList();
$tree->count();
```

Tous les opérateurs s'appliquent, y compris `include()`, `page()` et les `update()` et `delete()` ensemblistes. Il en va de même du [tenant, de la suppression logique](soft-delete-and-tenants.md) et des [filtres](#filtres-pour-toutes-les-requêtes), que `fetchAll()` ne connaît pas.

- **Les colonnes :** le `SELECT` retourne celles de la table de l'entité, par leurs noms, comme le fait `SELECT *`. Les autres sont ignorées.
- **Les paramètres** s'écrivent `?`, et sont convertis comme pour [`fetchAll()`](database.md#sql-brut).
- **L'ordre** du SQL n'est pas conservé : utilisez `orderBy()`.
- **Le tenant et les filtres s'appliquent aux lignes que le SQL retourne,** pas aux tables qu'il lit : une somme calculée dans le SQL additionne les lignes de tous les tenants, sauf si le SQL contient la condition.
- **`forUpdate()` et `forShare()`** lèvent une `Eyrie\Exception\LogicException` : verrouillez les lignes dans le SQL.
- Le préchauffage et PHPStan ne vérifient pas le SQL.

## Filtrer et trier à l'exécution

Un filtre ou un tri choisi par un client, comme un nom de champ dans une query string, n'est pas une closure écrite dans le code. `wherePath()` et `orderByPath()` prennent à la place le chemin d'une propriété :

```php
$query = $db->from(User::class)
    ->wherePath('age', '>=', 18)
    ->wherePath('email', 'startsWith', $search, ignoreCase: true)
    ->wherePath('country.code', 'in', ['FR', 'GB'])
    ->orderByPath('createdAt', \SortDirection::Descending);
```

Le chemin est un nom de propriété, ou plusieurs séparés par des points pour suivre des relations many-to-one. Il est vérifié par rapport au mapping. La valeur est toujours envoyée comme paramètre.

| Opérateur | Correspond aux lignes où la propriété |
|---|---|
| `=`, `<>` | Est égale, ou non égale, à la valeur |
| `<`, `<=`, `>`, `>=` | Se compare à la valeur |
| `in` | Est l'une des valeurs d'une liste |
| `startsWith`, `endsWith`, `contains` | Commence par, se termine par ou contient le texte |

`ignoreCase: true` compare en minuscules, et ne s'applique qu'à `startsWith`, `endsWith` et `contains` : il est ignoré avec les autres opérateurs. Les règles de `null` sont celles d'une closure : `wherePath('country.code', '=', null)` devient `IS NULL`.

- Un opérateur inconnu lève une `Eyrie\Exception\InvalidArgumentException` à l'appel de `wherePath()`. Répondez-y par une erreur 400 lorsque l'opérateur vient d'un client.
- Un chemin qui n'est pas une propriété de l'entité, dans `wherePath()` ou `orderByPath()`, lève une `Eyrie\Exception\MappingException` à l'exécution de la requête ou à l'appel de `toSql()`.

Vérifiez les chemins qu'un client peut utiliser par rapport à une liste qui vous est propre avant de les transmettre : sinon, n'importe quelle propriété mappée peut être lue.

## Soft delete et tenants

`#[SoftDelete]` masque les lignes supprimées, et `#[Tenant]` limite chaque requête aux lignes d'un tenant. Les deux s'appliquent aux requêtes de cette page sans aucun appel : les lignes qu'ils masquent sont exclues des requêtes, des jointures, des sous-requêtes et des collections. [Soft delete et tenants](soft-delete-and-tenants.md) décrit leurs règles pour les lectures et les écritures, avec `withDeleted()`, `onlyDeleted()`, `forTenant()` et `allTenants()`.

## Filtres pour toutes les requêtes

Pour d'autres conditions que chaque requête d'une entité doit avoir, écrivez un filtre : une classe qui implémente `Eyrie\Filter`, dont `condition()` retourne la closure d'une entité, ou `null` pour les entités qu'elle ne filtre pas.

```php
use App\Entity\Customer;
use App\Entity\Invoice;
use App\Entity\Region;
use Eyrie\Filter;

final readonly class RegionFilter implements Filter
{
    public function __construct(private Region $region)
    {
    }

    public function condition(string $class): ?\Closure
    {
        return match ($class) {
            Invoice::class => fn(Invoice $i) => $i->region === $this->region,
            Customer::class => fn(Customer $c) => $c->region === $this->region,
            default => null,
        };
    }
}

$db = $db->filtered(new RegionFilter($region));
$db->from(Invoice::class)->toList();                         // WHERE t0."region_id" = ?
$db->unfiltered(RegionFilter::class)->from(Invoice::class);  // sans lui
```

`filtered()` retourne une copie de la base de données : celle donnée est inchangée, et la copie partage sa connexion et sa transaction. Créez-la pour chaque requête HTTP, à partir de l'utilisateur courant : un filtre conservé dans un service partagé passerait à la requête suivante en mode worker. Les guides [Symfony](symfony.md#filtrer-selon-lutilisateur-courant) et [Laravel](laravel.md#filtrer-selon-lutilisateur-courant) montrent où.

Les conditions sont ajoutées aux requêtes de l'entité, à leurs agrégats, pages et groupes, aux `update()` et `delete()` ensemblistes, et aux collections chargées par `include()`. Elles ne sont pas ajoutées à :

- `insert()`, `update()`, `delete()` et `upsert()` d'entités, qui écrivent les objets donnés ;
- `reference()`, `call()` et le SQL brut.

Les conditions atteignent aussi les entités filtrées qu'une requête lit à travers une relation ou une sous-requête :

- **Une collection,** dans `array_any()`, `array_all()` et `count()`, et une requête sur [une autre entité](#autres-entités) dans une closure : les lignes masquées ne sont ni trouvées ni comptées.
- **Une relation qui peut être nulle,** comme `?Customer $customer` : un client masqué est lu comme `null`, comme le serait un client absent. Une projection donne `null`, `include()` donne `null` à la propriété, et une condition compare un `null` : `$i->customer?->name === 'Smith'` est faux, `$i->customer?->name !== 'Smith'` est vrai.
- **Une relation qui ne peut pas être nulle,** comme `Customer $customer` : la ligne qui la lit est écartée, comme le ferait une jointure interne. `$db->from(Invoice::class)->select(fn(Invoice $i) => $i->customer->name)` ne retourne aucun nom pour les factures d'un client masqué, et `include(fn(Invoice $i) => $i->customer)` écarte ces factures. `count()`, `any()` et les autres méthodes de la même requête les écartent aussi.

La clé étrangère elle-même est une colonne de la facture, qui ne masque rien : `$i->customer->id`, `$i->customer === $customer` et `$i->customer === null` la lisent, y compris pour un client masqué.

```php
$db = $db->filtered(new RegionFilter($region));
$db->from(Invoice::class)->where(fn(Invoice $i) => $i->customer->name === 'Smith')->toList();
// WHERE ("t0.customer"."name" = ?) AND (t0."region_id" = ?) AND ("t0.customer"."id" IS NULL OR ("t0.customer"."region_id" = ?))
```

Donnez le filtre aux deux entités, comme le fait `RegionFilter`, pour qu'aucune ligne ne fasse référence à une ligne masquée. La condition d'un filtre n'est pas filtrée elle-même : lorsqu'elle lit une autre entité, comme `fn(Customer $c) => $c->country->region === $this->region`, les filtres de `Country` ne lui sont pas ajoutés.

- **Écrire une entité dont une relation est masquée :** `update()` laisse sa clé étrangère inchangée. Une copie de l'entité a besoin de `track()` : voir [ci-dessous](#modifier-la-copie-dune-entité-dont-une-relation-est-masquée).
- **Une requête dans une closure** s'exécute dans le SQL de celle qui l'entoure, avec ses filtres : partez de la même copie pour les deux. Une requête interne avec un filtre, ou un tenant, que la requête externe n'a pas lève une `Eyrie\Exception\LogicException`.

Sur PostgreSQL, la [row-level security](soft-delete-and-tenants.md#ce-qui-nest-pas-filtré) vérifie une condition dans la base de données elle-même, y compris pour le SQL brut et les autres clients.

Une condition qui ne relève pas de la sécurité peut aussi être écrite une seule fois et donnée à `where()` :

```php
final class Invoices
{
    public static function unpaid(): \Closure
    {
        return static fn(Invoice $i) => null === $i->paidAt;
    }
}

$db->from(Invoice::class)->where(Invoices::unpaid())->toList();
```

### Modifier la copie d'une entité dont une relation est masquée

`include()` donne `null` à une relation qui peut être nulle dont l'entité est masquée par un filtre, ou appartient à un autre tenant. La ligne a toujours sa clé étrangère : ce `null` dit seulement que vous ne pouvez pas voir l'entité. `update()` et `upsert()` le savent, et laissent la clé étrangère inchangée :

```php
$db = $db->filtered(new RegionFilter($region));
$invoice = $db->from(Invoice::class)->include(fn(Invoice $i) => $i->customer)->first();
$invoice->customer;               // null : le client est dans une autre région

$invoice->total = 1200;
$db->update($invoice);            // la ligne garde son customer_id
```

**Une copie perd cette information,** qu'Eyrie attache à l'objet retourné par la requête. Un `clone`, ou une entité reprise d'une session, d'un cache ou d'une file d'attente, contient un `null` comme un autre, et `update()` l'écrit : **la clé étrangère est effacée, sans erreur**.

Appelez `track()` sur la copie, avant de la modifier. Son `save()` n'écrit que les colonnes modifiées :

```php
$copy = clone $invoice;           // ou unserialize(...)
$tracker = $db->track($copy);
$copy->total = 1200;
$tracker->save();                 // UPDATE "invoices" SET "total" = ? WHERE "id" = ?
```

Les autres solutions sont de recharger l'entité avant la modification, ou de ne pas faire d'`include()` de la relation : une relation non chargée n'est pas initialisée, ce qu'une copie conserve, et n'est jamais écrite.

Pour changer la relation, donnez-lui une autre entité. Pour la vider, lisez l'entité depuis une base de données qui montre la relation, avec `unfiltered()` ou `allTenants()`, puis écrivez `null`.

## Exécuter une requête

| Méthode | Retourne |
|---|---|
| `toList()` | Tous les résultats dans une `list`, sous forme d'entités ou de la projection |
| `first()` | Le premier résultat, ou `null`. Exécute la requête avec `LIMIT 1` : utilisez `orderBy()` pour choisir lequel |
| `foreach ($query as $result)` | Les résultats un par un, lus par lots de 1 000 |
| `page($size, $cursor)` | Une page, sous forme d'`Eyrie\Page` : voir [Paginer](#paginer) |
| `count()`, `any()` | Le nombre de lignes, ou si l'une correspond |
| `sum()`, `average()`, `min()`, `max()` | Une valeur agrégée : voir [Compter et agréger](#compter-et-agréger) |
| `delete()` | Supprime les lignes correspondantes en une seule instruction, sans les charger. Retourne le nombre de lignes |
| `update(fn(User $u) => ['age' => $u->age + 1])` | Met à jour les lignes correspondantes en une seule instruction. Retourne le nombre de lignes |
| `softDelete()` | Marque les lignes correspondantes comme supprimées : voir [Soft delete](soft-delete-and-tenants.md#soft-delete) |
| `toSql()` | Le SQL et ses paramètres, sans exécuter la requête |

`delete()` et `update()` sont décrites dans [Modifier plusieurs lignes à la fois](writes.md#modifier-plusieurs-lignes-à-la-fois). Une requête qui échoue dans la base de données lève une `\PDOException`. [Erreurs](errors.md) liste les exceptions d'Eyrie.

### Lire beaucoup de lignes

`toList()` garde tous les résultats en mémoire. Un `foreach` sur la requête les lit par lots de 1 000, avec leurs relations :

```php
foreach ($db->from(User::class)->include(fn(User $u) => $u->orders) as $user) {
    fputcsv($file, [$user->email, count($user->orders)]);
}
```

La manière dont les lignes arrivent dans PHP dépend de la base de données :

- **PostgreSQL**, dans une transaction : un curseur lit les lignes par lots, et le serveur les calcule au fur et à mesure qu'elles sont récupérées.
- **PostgreSQL**, en dehors d'une transaction : le curseur est déclaré `WITH HOLD`, le serveur calcule donc d'abord tout le résultat et le conserve jusqu'à la fin de la boucle. Exécutez la boucle dans une [transaction](writes.md#transactions) pour l'éviter sur un résultat volumineux.
- **MySQL, MariaDB et SQLite :** les lignes sont lues depuis le driver une par une, et regroupées par lots pour les relations. Le driver MySQL garde tout le résultat en mémoire : voir [MySQL et MariaDB](mysql.md#ce-qui-diffère-de-postgresql).

### Verrouiller des lignes

`forUpdate()` verrouille les lignes jusqu'à la fin de la transaction, afin qu'aucune autre ne les modifie entre-temps. Avec `skipLocked: true`, les lignes qu'une autre transaction a verrouillées sont exclues, ce qui permet à plusieurs workers de se partager une file :

```php
$db->transaction(function (Database $db) {
    $jobs = $db->from(Job::class)->where(fn(Job $j) => !$j->done)->take(10)->forUpdate(skipLocked: true)->toList();
    // ...
});
```

`forShare()` verrouille aussi les lignes, mais partage le verrou avec les autres lecteurs : ils peuvent encore lire les lignes et les verrouiller en partage, et seuls une modification ou `forUpdate()` attendent. Il garde les lignes inchangées tant que la transaction s'appuie sur elles, comme le stock des produits d'une commande.

- Une requête verrouillée qui s'exécute en dehors d'une transaction (`toList()`, `first()`, `foreach` ou `page()`) lève une `Eyrie\Exception\LogicException` : les lignes seraient déverrouillées immédiatement.
- `skipLocked: true` et `noWait: true` ensemble lèvent une `Eyrie\Exception\LogicException`.
- Seules les lignes de l'entité interrogée sont verrouillées, pas les lignes des relations lues par `include()`. MariaDB fait exception : il verrouille aussi les lignes des tables jointes.
- Sur SQLite, les verrous n'ont aucun effet, et `skipLocked` ou `noWait` lèvent une exception : voir [SQLite](sqlite.md#ce-qui-diffère-de-postgresql).

Avec `noWait: true`, une ligne qu'une autre transaction a verrouillée lève immédiatement une `Eyrie\Exception\LockNotAvailableException`, au lieu d'attendre. Cette exception étend `\PDOException`. PostgreSQL interrompt alors la transaction, MySQL et MariaDB non : exécutez la requête dans une transaction imbriquée, dont le savepoint est annulé, pour continuer de la même manière sur toutes :

```php
use Eyrie\Database;
use Eyrie\Exception\LockNotAvailableException;

$db->transaction(function (Database $db) use ($id) {
    try {
        $account = $db->transaction(fn(Database $db) => $db->from(Account::class)->where(fn(Account $a) => $a->id === $id)->forUpdate(noWait: true)->first());
    } catch (LockNotAvailableException) {
        // un autre utilisateur modifie ce compte
    }
    // la transaction continue
});
```
