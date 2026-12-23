---
title: Écrire des requêtes
description: Filtrer, trier, paginer et projeter avec Eyrie.
source_blob: 1681d447f975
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

`page()` lit une page par curseur : elle commence après la dernière ligne de la page précédente, que la base trouve dans un index. Une page loin dans la liste est aussi rapide que la première, là où `OFFSET` lit toutes les lignes qui la précèdent.

```php
$page = $db->from(User::class)
    ->orderByDescending(fn(User $u) => $u->createdAt)
    ->page(20, $cursor);

$page->items;    // les utilisateurs de la page
$page->next;     // curseur de la page suivante, null sur la dernière
$page->previous; // curseur de la page précédente, null sur la première
```

La première page ne prend pas de curseur. La clé primaire termine le tri : deux utilisateurs créés au même moment ne sont jamais sur deux pages. Un index sur les colonnes triées, puis la clé primaire, sert la requête.

Un curseur malformé, ou construit pour une requête avec un autre tri, lève une `InvalidCursorException` : répondez-y par une erreur 400. `page()` ne peut pas suivre `take()`, `skip()` ou `distinct()`.

Le curseur contient les valeurs triées d'une ligne, en base64, que tout le monde peut lire : ne paginez pas par curseur sur un tri dont la valeur doit rester privée.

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

`distinct()` garde un seul des résultats égaux :

```php
$codes = $db->from(User::class)->select(fn(User $u) => $u->country?->code)->distinct()->toList();
```

## Compter et agréger

Ces méthodes exécutent la requête et retournent une seule valeur. Elles tiennent compte de `where()`, `take()` et `skip()` :

| Méthode | Retourne |
|---|---|
| `count()` | Le nombre de lignes |
| `any()`, `any(fn(Order $o) => ...)` | Si une ligne correspond |
| `sum(fn(Order $o) => $o->amount)` | La somme, `0` sans lignes, comme `array_sum([])` |
| `average(fn(Order $o) => $o->amount)` | La moyenne sous forme de `float`, ou `null` sans lignes |
| `min(...)`, `max(...)` | La plus petite ou la plus grande valeur, ou `null` sans lignes. Une propriété conserve son type PHP, comme une date |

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

La closure de résultat garde son sens en PHP : avec les mêmes groupes en mémoire, elle retourne les mêmes résultats.

### Filtrer et trier les groupes

Après `groupBy()`, les opérateurs s'appliquent aux groupes : `where()`, `orderBy()`, `take()`, `skip()` et `count()`, dont les closures reçoivent le résultat de chaque groupe. Un `where()` placé avant `groupBy()` filtre les lignes.

```php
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

Une closure lit les clés d'un tableau, les paramètres promus d'un constructeur, ou le paramètre lui-même pour une valeur seule. Sans `orderBy()`, et à résultats égaux, les groupes sont triés par clé.

Les dates se groupent par le texte de `format()`, dans le fuseau horaire de PHP :

```php
$byMonth = $db->from(Order::class)->groupBy(
    fn(Order $o) => $o->placedAt->format('Y-m'),
    fn(string $month, array $orders) => ['month' => $month, 'total' => array_sum(array_column($orders, 'amount'))],
)->toList();
```

## Autres entités

Une closure peut interroger une entité qu'aucune relation ne lie, avec `where()`, puis `any()`, `count()`, `sum()`, `average()`, `min()` ou `max()`. La liste d'une autre requête est aussi lue dans la même instruction :

```php
$db->from(User::class)->where(fn(User $u) => $db->from(Ban::class)->any(fn(Ban $b) => $b->email === $u->email));
// WHERE EXISTS (SELECT 1 FROM "bans" s1 WHERE (s1."email" = t0."email"))

$db->from(Product::class)->where(fn(Product $p) => $p->price > $db->from(Offer::class)->where(fn(Offer $o) => $o->sku === $p->sku)->max(fn(Offer $o) => $o->price));

$big = $db->from(Order::class)->where(fn(Order $o) => $o->amount > 1000)->select(fn(Order $o) => $o->user->id);
$db->from(User::class)->where(fn(User $u) => in_array($u->id, $big->toList(), true));
// WHERE t0."id" IN (SELECT ...)
```

En mémoire, ces closures exécutent une requête pour chaque élément, avec le même résultat.

## Filtrer et trier à l'exécution

Un filtre ou un tri choisi par un client, comme un nom de champ dans une query string, n'est pas une closure écrite dans le code. `wherePath()` et `orderByPath()` prennent à la place le chemin d'une propriété :

```php
$query = $db->from(User::class)
    ->wherePath('age', '>=', 18)
    ->wherePath('email', 'startsWith', $search, ignoreCase: true)
    ->wherePath('country.code', 'in', ['FR', 'GB'])
    ->orderByPath('createdAt', \SortDirection::Descending);
```

Le chemin est vérifié par rapport au mapping, et peut suivre les relations many-to-one. La valeur est toujours envoyée comme paramètre. Opérateurs : `=`, `<>`, `<`, `<=`, `>`, `>=`, `in`, `startsWith`, `endsWith` et `contains`.

## Exécuter une requête

| Méthode | Retourne |
|---|---|
| `toList()` | Toutes les lignes, sous forme d'entités ou de projection |
| `first()` | La première ligne, ou `null` |
| `foreach ($query as $result)` | Les résultats un par un, lus par lots |
| `toSql()` | Le SQL et ses paramètres, sans exécuter la requête |

### Lire beaucoup de lignes

`toList()` garde tous les résultats en mémoire. Un `foreach` sur la requête les lit par lots de 1 000, avec leurs relations :

```php
foreach ($db->from(Order::class)->include(fn(Order $o) => $o->lines) as $order) {
    fputcsv($file, $export->row($order));
}
```

### Verrouiller des lignes

`forUpdate()` verrouille les lignes jusqu'à la fin de la transaction, pour qu'aucune autre ne les modifie entre-temps. Avec `skipLocked: true`, les lignes verrouillées par une autre transaction sont ignorées, ce qui permet à plusieurs workers de se partager une file :

```php
$db->transaction(function (Database $db) {
    $jobs = $db->from(Job::class)->where(fn(Job $j) => !$j->done)->take(10)->forUpdate(skipLocked: true)->toList();
    // ...
});
```
