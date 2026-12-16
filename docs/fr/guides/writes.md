---
title: Écrire des données
description: Insérer, mettre à jour et supprimer des entités, modifier de nombreuses lignes à la fois, suivre les modifications et utiliser les transactions.
source_blob: 5dc7af229862
---

Eyrie n'écrit que ce que vous lui demandez, quand vous le lui demandez : aucune unit of work ne fait le flush de chaque entité chargée.

## Insérer, mettre à jour et supprimer des entités

```php
$country = new Country('FR', 'France');
$db->insert($country);       // INSERT ... RETURNING "id"
echo $country->id;           // assigned by the database

$user->email = 'ada@example.com';
$db->update($user);          // UPDATE "users" SET ... WHERE "id" = ?

$db->delete($user);          // DELETE FROM "users" WHERE "id" = ?
```

`insert()`, `update()` et `delete()` prennent une ou plusieurs entités.

- Seules les propriétés initialisées sont écrites. Une propriété laissée non initialisée conserve sa valeur par défaut en base de données à l'insertion, et n'est pas modifiée à la mise à jour.
- Une relation many-to-one est écrite sous la forme de sa clé étrangère, à partir de la clé primaire de l'entité liée. Cette entité doit être insérée avant, ou dans le même appel.
- Les collections ne sont pas écrites : insérez ou mettez à jour chaque entité d'une collection séparément.
- L'ordre des arguments ne compte pas : `$db->insert($line, $order, $customer)` insère le client, la commande, puis la ligne, et `delete()` fait l'inverse. Une entité qui n'est pas donnée n'est jamais écrite, même quand une autre y fait référence : `$db->insert($order, ...$order->lines)`.
- Les entités d'une même classe sont insérées en une seule instruction : `$db->insert(...$countries)` insère 1 000 entités en quelques millisecondes.

Un id généré par la base de données peut être déclaré sans argument de constructeur, grâce à la visibilité asymétrique de PHP 8.4 : il est lisible partout, et seul Eyrie l'affecte.

```php
#[Entity(table: 'countries')]
final class Country
{
    public private(set) int $id;

    public function __construct(public string $code, public string $name)
    {
    }
}
```

## Faire référence à une entité sans la charger

`reference()` donne une entité dont seule la clé primaire est connue, pour écrire une relation ou supprimer une ligne :

```php
$customer = $db->reference(Customer::class, 5);   // no query
$db->insert(new Order($customer, amount: 120));
$db->delete($db->reference(Order::class, 42));
```

Lire une autre propriété d'une référence, ou la mettre à jour, lève une exception : rien n'est chargé à votre insu. Une clé qui n'existe pas est refusée par la clé étrangère de la base de données.

## Lier des entités

Les lignes de la table de liaison d'une relation many-to-many sont ajoutées par `link()` et supprimées par `unlink()` :

```php
$db->link($user, fn(User $u) => $u->tags, $math, $compiler);   // INSERT INTO "user_tags" ...
$db->unlink($user, fn(User $u) => $u->tags, $math);            // DELETE FROM "user_tags" ...
```

Les deux retournent le nombre de lignes. Un lien qui existe déjà est conservé, à condition que la table ait une clé primaire ou une contrainte d'unicité sur ses deux colonnes. La propriété `$user->tags` n'est pas modifiée.

## Modifier plusieurs lignes à la fois

`delete()` et `update()`, appelés sur une requête, modifient toutes les lignes correspondantes en une seule instruction, sans charger les entités :

```php
$deleted = $db->from(Order::class)->where(fn(Order $o) => $o->amount < 50)->delete();

$updated = $db->from(User::class)
    ->where(fn(User $u) => $u->status === UserStatus::Active)
    ->update(fn(User $u) => ['age' => $u->age + 1, 'status' => UserStatus::Pending]);
```

Les deux retournent le nombre de lignes. Le filtre peut parcourir les relations, et utiliser `orderBy()`, `take()` et `skip()` : les lignes sont alors sélectionnées par clé primaire dans une sous-requête. Les nouvelles valeurs ne peuvent être calculées qu'à partir des colonnes de l'entité elle-même.

## Suivre les modifications

`track()` prend un snapshot des entités données. `save()` n'écrit ensuite que les colonnes modifiées :

```php
$changes = $db->track($user);
$user->nickname = 'ada';
$changes->save();            // UPDATE "users" SET "nickname" = ? WHERE "id" = ?
```

Seules les entités passées à `track()` sont comparées. Une entité qui n'est plus utilisée est oubliée : rien ne s'accumule donc en mode worker.

## Détecter les modifications concurrentes

Deux requêtes HTTP peuvent charger la même entité, puis la modifier : la seconde écriture effacerait la première. Une propriété `int` portant `#[Version]` l'empêche :

```php
#[Entity(table: 'profiles')]
final class Profile
{
    public private(set) int $id;

    #[Version]
    public private(set) int $version;

    // ...
}

$db->update($profile);   // UPDATE "profiles" SET ..., "version" = 4 WHERE "id" = ? AND "version" = 3
```

Chaque écriture incrémente la version. Lorsque la ligne a été modifiée ou supprimée depuis le chargement de l'entité, `update()`, `delete()` et `save()` lèvent une `Eyrie\Exception\StaleEntityException`, dont la propriété `$entity` est l'entité refusée : rechargez-la, puis appliquez de nouveau la modification. Un `update()` sur une requête incrémente aussi la version, sans la vérifier. Après le rollback d'une transaction, rechargez ses entités : leur version ne correspond plus.

## Transactions

```php
$order = $db->transaction(function (Database $db) use ($user): Order {
    $order = new Order($user, 120, new \DateTimeImmutable());
    $db->insert($order);
    $db->from(User::class)->where(fn(User $u) => $u->id === $user->id)->update(fn(User $u) => ['status' => UserStatus::Active]);

    return $order;
});
```

La transaction est validée (commit) quand la closure retourne, et annulée (rollback) quand elle lève une exception. Une transaction imbriquée dans une autre utilise un savepoint : seules ses propres modifications sont annulées.
