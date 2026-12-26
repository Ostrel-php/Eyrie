---
title: Écrire des données
description: Insérer, mettre à jour et supprimer des entités, modifier de nombreuses lignes à la fois, suivre les modifications et utiliser les transactions.
source_blob: 702457837f68
---

Eyrie n'écrit que ce que vous lui demandez, quand vous le lui demandez : aucune unit of work ne fait le flush de chaque entité chargée. Chaque méthode de cette page envoie immédiatement ses instructions, et retourne lorsque la base de données a répondu.

Les exemples utilisent les entités `User`, `Order` et `Tag` de [Mapper les relations](relations.md#mapper-les-relations), et `$db` est une `Eyrie\Database` ([Démarrage](../getting-started.md#créer-lobjet-database)). `Country`, `Product`, `Stock` et `Profile` sont définies ci-dessous. Les autres entités, comme `Customer`, `OrderLine` ou `Invoice`, sont des entités ordinaires mappées de la même manière : seul ce qui compte sur cette page est montré.

## Insérer, mettre à jour et supprimer des entités

```php
use Eyrie\Database;
use Eyrie\Mapping\Entity;

$country = new Country('FR', 'France');
$db->insert($country);       // INSERT ... RETURNING "id"
echo $country->id;           // affecté par la base de données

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
- `update()` écrit chaque colonne initialisée, qu'elle ait changé ou non. Pour n'écrire que les colonnes modifiées, voir [Suivre les modifications](#suivre-les-modifications).
- Une relation que `include()` a lue comme `null` parce qu'un filtre ou le tenant masque son entité garde sa clé étrangère. Ce n'est pas vrai pour un `clone`, ni pour une entité reprise d'une session ou d'un cache : `update()` efface la clé étrangère, sauf si la copie est [suivie](queries.md#modifier-la-copie-dune-entité-dont-une-relation-est-masquée).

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

### Tout ou rien

Lorsqu'un appel reçoit plusieurs entités, ses instructions s'exécutent dans une seule transaction : soit toutes les entités sont écrites, soit aucune. Cela s'applique à `insert()`, `update()`, `delete()`, `softDelete()`, `restore()` et `Tracker::save()`. À l'intérieur d'une de vos [transactions](#transactions), l'appel utilise un savepoint, afin qu'un échec n'annule que les instructions de cet appel.

Un appel avec une seule entité exécute son instruction sans transaction : une instruction est déjà atomique.

Après un échec, Eyrie remet les propriétés que les écritures annulées avaient modifiées, comme une version ou une date de suppression : les entités peuvent être écrites de nouveau. Une entité insérée avant l'échec garde la clé primaire que la base de données lui a donnée, bien que la base de données l'ait annulée : recréez les entités, ou rechargez-les, avant de les insérer de nouveau.

Plusieurs appels ne sont pas regroupés : si un second appel échoue, le premier reste écrit. Pour regrouper différents appels, exécutez-les dans [`$db->transaction()`](#transactions).

### Une ligne qui n'existe plus

`update()` et `delete()` trouvent la ligne par sa clé primaire. Lorsqu'aucune ligne n'a cette clé, parce qu'une autre requête l'a supprimée, rien n'est écrit et aucune erreur n'est levée.

Deux cas lèvent plutôt une `Eyrie\Exception\StaleEntityException` :

- l'entité porte un [`#[Version]`](#détecter-les-modifications-concurrentes) : c'est la manière de détecter la modification ;
- l'entité porte un [`#[Tenant]`](soft-delete-and-tenants.md#tenants), la base de données a reçu un tenant avec `forTenant()`, et la ligne est absente ou appartient à un autre tenant.

### Erreurs de la base de données

La base de données vérifie ses propres contraintes. Une valeur en double d'une clé primaire ou d'un index unique, une clé étrangère qui ne fait référence à aucune ligne (ou une ligne encore référencée, à la suppression), ou un `null` dans une colonne `NOT NULL` lève la `\PDOException` de PDO, avec le SQLSTATE de la base de données dans `getCode()` (comme `23505` pour une clé en double sur PostgreSQL, `23000` sur MySQL et MariaDB). Voir [Erreurs et dépannage](errors.md).

## Insérer ou mettre à jour par une clé unique

`upsert()` insère les entités dont la clé n'est pas dans la table, et met à jour les lignes qui l'ont, en une seule instruction :

```php
use Eyrie\Mapping\Entity;
use Eyrie\Mapping\Unique;

#[Entity(table: 'products')]
#[Unique('sku')]
final class Product
{
    public private(set) int $id;

    public function __construct(public string $sku, public string $name, public int $price)
    {
    }
}

#[Entity(table: 'stocks')]
#[Unique('product', 'warehouse')]
final class Stock
{
    public private(set) int $id;

    public function __construct(public Product $product, public string $warehouse, public int $quantity)
    {
    }
}

$db->upsert(fn(Product $p) => $p->sku, ...$products);
// INSERT INTO "products" (...) VALUES (...), (...) ON CONFLICT ("sku") DO UPDATE SET "name" = EXCLUDED."name", ...

$db->upsert(fn(Stock $s) => [$s->product, $s->warehouse], ...$stocks);   // une clé de plusieurs propriétés
```

`insertMissing()` prend les mêmes arguments, et laisse inchangées les lignes qui existent.

- La clé est la clé primaire, ou un `#[Unique]` de l'entité : la base de données trouve la ligne grâce à son index unique. Un `#[Unique(where: ...)]` partiel fonctionne sur PostgreSQL et SQLite. Une autre clé lève une `Eyrie\Exception\LogicException`.
- Chaque colonne que `insert()` écrirait est mise à jour, sauf la clé et la clé primaire. Après l'appel, chaque entité a la clé primaire et les valeurs calculées de sa ligne, qu'elle ait été insérée ou mise à jour.
- Avec un [`#[SoftDelete]`](soft-delete-and-tenants.md#soft-delete), `upsert()` restaure la ligne supprimée qui a la clé : un import fait revenir ce qu'un utilisateur avait supprimé.
- Une propriété non initialisée conserve la valeur de la ligne existante. Sa colonne doit avoir une valeur par défaut ou accepter `null` : la base de données vérifie la ligne qu'elle insérerait, même quand elle en met à jour une autre.
- Les entités d'un appel sont écrites dans une seule transaction, même lorsqu'il n'y en a qu'une : toutes ou aucune. Un appel sans entités ne fait rien.

Certains appels sont refusés avant que quoi que ce soit ne soit envoyé à la base de données :

| Appel | Exception |
|---|---|
| Des entités de classes différentes : un appel prend une seule classe | `Eyrie\Exception\InvalidArgumentException` |
| Deux entités avec la même clé dans un même appel | `Eyrie\Exception\InvalidArgumentException` |
| Une entité portant un `#[Version]` : la version de la ligne existante ne peut pas être vérifiée. Utilisez `insert()` et `update()` | `Eyrie\Exception\LogicException` |
| Avec `insertMissing()`, une entité portant un `#[SoftDelete]`, sauf si le `#[Unique]` écarte les lignes supprimées : une ligne supprimée aurait la clé, et aucune requête ne la retournerait | `Eyrie\Exception\LogicException` |
| Avec un `#[Unique]` qui écarte les lignes supprimées, une entité dont la date de suppression est définie : chaque appel l'insérerait de nouveau | `Eyrie\Exception\LogicException` |
| Une entité portant un [`#[Tenant]`](soft-delete-and-tenants.md#tenants) dont la clé ne contient pas la propriété du tenant | `Eyrie\Exception\LogicException` |
| Sur MySQL et MariaDB, une entité avec une autre clé unique, ou qui donne sa clé primaire (voir ci-dessous) | `Eyrie\Exception\LogicException` |

MySQL et MariaDB mettent à jour la ligne qui a la même valeur pour n'importe quelle clé unique de la table, pas seulement celle donnée : c'est pourquoi `upsert()` y refuse une entité qui a une autre clé unique. MySQL ne retourne aucune clé : une seconde requête les lit.

## Marquer des entités comme supprimées

Une entité avec une propriété portant `#[SoftDelete]` peut être marquée comme supprimée, et masquée des requêtes, au lieu d'être supprimée :

```php
$db->softDelete($invoice);   // UPDATE "invoices" SET "deleted_at" = ? WHERE "id" = ?
$db->restore($invoice);      // UPDATE "invoices" SET "deleted_at" = NULL WHERE "id" = ?
```

Les deux prennent une ou plusieurs entités, et lèvent une `Eyrie\Exception\LogicException` pour une entité sans `#[SoftDelete]`. `delete()` supprime toujours la ligne. Le mapping, les requêtes et le `softDelete()` ensembliste sont décrits dans [Soft delete](soft-delete-and-tenants.md#soft-delete).

## Faire référence à une entité sans la charger

`reference()` donne une entité dont seule la clé primaire est connue, pour écrire une relation ou supprimer une ligne :

```php
$customer = $db->reference(Customer::class, 5);   // aucune requête
$db->insert(new Order($customer, amount: 120));
$db->delete($db->reference(Order::class, 42));

$line = $db->reference(OrderLine::class, ['order' => 42, 'product' => 7]);   // une clé composée, par propriété
```

- Lire une autre propriété que la clé primaire lève une `Eyrie\Exception\LogicException` : `This Customer is a reference: only its primary key is known, load it to read the rest`. Rien n'est chargé à votre insu.
- Une clé composée est donnée sous forme de tableau, par propriété. Une seule valeur pour une clé composée, ou une valeur manquante, lève une `Eyrie\Exception\InvalidArgumentException`.
- Une clé qui n'existe pas n'est pas vérifiée par `reference()` : la clé étrangère de la base de données la refuse lorsque la relation est écrite (une `\PDOException`).

## Lier des entités

Les lignes de la table de liaison d'une relation many-to-many sont ajoutées par `link()` et supprimées par `unlink()` :

```php
$db->link($user, fn(User $u) => $u->tags, $math, $compiler);   // INSERT INTO "user_tags" ...
$db->unlink($user, fn(User $u) => $u->tags, $math);            // DELETE FROM "user_tags" ...
```

Les deux retournent le nombre de lignes ajoutées ou supprimées. Un lien qui existe déjà est conservé, à condition que la table ait une clé primaire ou une contrainte d'unicité sur ses deux colonnes. La propriété `$user->tags` n'est pas modifiée, et les entités liées elles-mêmes ne sont ni insérées ni supprimées.

- Une closure qui ne nomme pas une propriété many-to-many de l'entité lève une `Eyrie\Exception\LogicException`.
- Une cible qui n'est pas de la classe de la relation lève une `Eyrie\Exception\InvalidArgumentException`.
- Avec [`forTenant()`](soft-delete-and-tenants.md#tenants), une entité ou une cible d'un autre tenant lève une `Eyrie\Exception\LogicException`.

## Modifier plusieurs lignes à la fois

`delete()` et `update()`, appelés sur une requête, modifient toutes les lignes correspondantes en une seule instruction, sans charger les entités :

```php
$deleted = $db->from(Order::class)->where(fn(Order $o) => $o->amount < 50)->delete();

$updated = $db->from(User::class)
    ->where(fn(User $u) => $u->status === UserStatus::Active)
    ->update(fn(User $u) => ['age' => $u->age + 1, 'status' => UserStatus::Pending]);
```

- Les deux retournent le nombre de lignes.
- Les clés du tableau retourné par la closure de `update()` sont des noms de propriétés, pas des noms de colonnes : `'createdAt'`, pas `'created_at'`.
- Les nouvelles valeurs ne peuvent être calculées qu'à partir des colonnes de l'entité elle-même.
- Le filtre peut parcourir les relations, et utiliser `orderBy()`, `take()` et `skip()` : les lignes sont alors sélectionnées par clé primaire dans une sous-requête.
- Les lignes qu'une requête ne retourne pas ne sont pas modifiées non plus : les lignes masquées par un `#[SoftDelete]` (utilisez `withDeleted()` pour les inclure), les lignes d'un autre tenant, et les lignes exclues par un [filtre](queries.md#filtres-pour-toutes-les-requêtes). Voir [Soft delete](soft-delete-and-tenants.md#soft-delete).
- Sur une entité portant un `#[Version]`, `update()` incrémente la version de chaque ligne, sans la vérifier.
- Les entités chargées ne sont pas modifiées : rechargez-les pour voir les nouvelles valeurs.

## Suivre les modifications

`track()` prend un snapshot des entités données. `save()` n'écrit ensuite que les colonnes modifiées :

```php
$changes = $db->track($user);
$user->nickname = 'ada';
$changes->save();            // UPDATE "users" SET "nickname" = ? WHERE "id" = ?
```

- `save()` exécute un `UPDATE` pour chaque entité modifiée, tous dans une seule transaction : toutes les modifications sont écrites, ou aucune. Elle retourne le nombre d'entités mises à jour. Une entité sans modification n'envoie rien.
- Après `save()`, les snapshots contiennent les valeurs écrites : un second `save()` sans nouvelle modification n'écrit rien.
- `save()` lève une `Eyrie\Exception\StaleEntityException` lorsqu'une entité portant un `#[Version]` a été modifiée ou supprimée depuis son chargement, et une `\PDOException` lorsque la base de données refuse une valeur.
- Seules les entités passées à `track()` sont comparées. Pour ajouter des entités plus tard, comme une entité insérée après la création du tracker, appelez `track()` sur le tracker lui-même :

```php
$changes = $db->track($order);
$line = new OrderLine($order, $product, quantity: 2);
$db->insert($line);
$changes->track($line);

$line->quantity = 3;
$order->status = OrderStatus::Paid;
$changes->save();            // 2 : deux instructions UPDATE, dans une seule transaction
```

Une entité qui n'est plus utilisée ailleurs est oubliée par le tracker : rien ne s'accumule donc en mode worker.

## Détecter les modifications concurrentes

Deux requêtes HTTP peuvent charger la même entité, puis la modifier : la seconde écriture effacerait la première. Une propriété `int` portant `#[Version]` l'empêche :

```php
use Eyrie\Mapping\Entity;
use Eyrie\Mapping\Version;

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

- La propriété doit être un `int` non nullable. Un autre type lève une `Eyrie\Exception\MappingException` à la première utilisation de l'entité.
- `insert()` donne la valeur `1` à une version non initialisée.
- Chaque `update()`, `softDelete()`, `restore()` et `save()` incrémente la version.
- Lorsque la ligne a été modifiée ou supprimée depuis le chargement de l'entité, `update()`, `delete()`, `softDelete()`, `restore()` et `save()` lèvent une `Eyrie\Exception\StaleEntityException`. Sa propriété publique `$entity` est l'entité refusée : rechargez-la, puis appliquez de nouveau la modification, ou montrez le conflit à l'utilisateur.

```php
use Eyrie\Exception\StaleEntityException;

try {
    $db->update($profile);
} catch (StaleEntityException $e) {
    $fresh = $db->from(Profile::class)->where(fn(Profile $p) => $p->id === $e->entity->id)->first();
    // null lorsque la ligne a été supprimée ; sinon, appliquez la modification à $fresh et mettez-la à jour
}
```

Un `update()` sur une requête incrémente aussi la version, sans la vérifier. Après le rollback d'une transaction, rechargez ses entités : leur version ne correspond plus à la base de données.

## Transactions

`transaction()` exécute une closure dans une transaction. La closure reçoit la base de données, et sa valeur de retour est retournée par `transaction()` :

```php
use Eyrie\Database;

$order = $db->transaction(function (Database $db) use ($user): Order {
    $order = new Order($user, 120, new \DateTimeImmutable());
    $db->insert($order);
    $db->from(User::class)->where(fn(User $u) => $u->id === $user->id)->update(fn(User $u) => ['status' => UserStatus::Active]);

    return $order;
});
```

- La transaction est validée (commit) quand la closure retourne, et annulée (rollback) quand elle lève une exception. L'exception est alors relevée par `transaction()`.
- Une transaction à l'intérieur d'une autre utilise un savepoint : lorsque la closure interne lève une exception, seules ses propres modifications sont annulées, et la transaction externe peut continuer si l'exception est interceptée.
- Utilisez `$db->transaction()` plutôt que `$db->pdo->beginTransaction()` : Eyrie ne compte pas une transaction démarrée sur PDO : il ne détecterait pas un deadlock sur MySQL et MariaDB (voir ci-dessous), et après une connexion perdue, il pourrait en ouvrir une nouvelle au milieu de votre transaction, dont les premières instructions ont été annulées par le serveur.
- Le SQL brut de `execute()` et `fetchAll()` s'exécute dans la même transaction.

### Deadlocks sur MySQL et MariaDB

Lorsque deux transactions s'attendent mutuellement, la base de données annule l'une d'elles. MySQL et MariaDB annulent alors toute la transaction, pas seulement l'instruction qui a échoué : ce qui s'est exécuté avant est perdu, et on ne peut pas revenir à un savepoint.

L'instruction qui a échoué lève une `Eyrie\Exception\TransactionCancelledException` (`The database cancelled the transaction after a deadlock: run it again from its beginning`). Elle étend `\PDOException`, avec le SQLSTATE `40001` de la base de données. Si votre code l'intercepte à l'intérieur de la transaction et continue, l'instruction suivante, ou le commit, la lève de nouveau plutôt que d'écrire la suite sans le début. Exécutez de nouveau toute la transaction :

```php
use Eyrie\Database;
use Eyrie\Exception\TransactionCancelledException;

function transfer(Database $db, int $from, int $to, int $amount): void
{
    for ($attempt = 1; ; ++$attempt) {
        try {
            $db->transaction(function (Database $db) use ($from, $to, $amount): void {
                $db->execute('UPDATE accounts SET balance = balance - ? WHERE id = ?', [$amount, $from]);
                $db->execute('UPDATE accounts SET balance = balance + ? WHERE id = ?', [$amount, $to]);
            });

            return;
        } catch (TransactionCancelledException $e) {
            if (3 === $attempt) {
                throw $e;
            }
        }
    }
}
```

Ne réessayez que du code dont tous les effets sont dans la base de données : un email envoyé depuis la closure serait envoyé de nouveau.
