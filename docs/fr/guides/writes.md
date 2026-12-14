---
title: Écrire des données
description: Insérer, mettre à jour et supprimer des entités, modifier de nombreuses lignes à la fois, suivre les modifications et utiliser les transactions.
source_blob: 58f0eedbd9e4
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
- Une relation many-to-one est écrite sous la forme de sa clé étrangère, à partir de la clé primaire de l'entité liée. Cette entité doit être insérée en premier.
- Les collections ne sont pas écrites : insérez ou mettez à jour chaque entité d'une collection séparément.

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
