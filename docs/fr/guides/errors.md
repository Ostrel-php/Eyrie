---
title: Erreurs et dépannage
description: Chaque exception levée par Eyrie, quand elle est levée et que faire, et les solutions aux problèmes fréquents.
source_blob: 6bbf9acca551
---

Eyrie échoue tôt et clairement : une closure qui ne peut pas être traduite, un mapping incorrect ou une mauvaise utilisation lève une exception dont le message nomme la classe, la propriété ou la ligne en cause. Rien n'est évalué en PHP à votre insu à la place, et rien n'est chargé dans votre dos.

Cette page liste les exceptions, puis les problèmes fréquents avec leur cause et leur solution. La [référence de l'API des exceptions](../api/exceptions.md) donne leurs déclarations.

## Intercepter les erreurs d'Eyrie

Chaque exception d'Eyrie implémente l'interface `Eyrie\Exception\EyrieException`, et étend une exception de PHP (`\LogicException`, `\InvalidArgumentException`, `\RuntimeException` ou `\PDOException`). Chacune peut être interceptée par sa propre classe, par la classe de PHP qu'elle étend, ou toutes ensemble :

```php
use Eyrie\Exception\EyrieException;
use Eyrie\Exception\StaleEntityException;

try {
    $db->update($profile);
} catch (StaleEntityException $e) {
    // un cas précis
} catch (EyrieException $e) {
    // toute autre exception d'Eyrie
} catch (\PDOException $e) {
    // une erreur de la base de données, comme une clé en double
}
```

Les erreurs de la base de données elle-même ne sont pas encapsulées : ce sont les `\PDOException` de PDO (voir [Erreurs de la base de données](#erreurs-de-la-base-de-données)), et les `MongoDB\Driver\Exception\Exception` de l'extension pour les [documents](documents.md). Deux exceptions d'Eyrie étendent aussi `\PDOException`, `LockNotAvailableException` et `TransactionCancelledException` : placez leur `catch` avant celui de `\PDOException`.

## Classes d'exceptions

Toutes les classes sont dans le namespace `Eyrie\Exception`.

| Exception | Étend | Levée lorsque | Que faire |
|---|---|---|---|
| `UntranslatableExpression` | `\LogicException` | Une closure de requête ne peut pas être traduite en SQL, ou pour MongoDB : à la première exécution de la requête, par `toSql()` ou `toCommand()`, ou par `warm()`. Le message donne l'expression, son fichier et sa ligne. | Réécrivez l'expression avec ce que [la traduction prend en charge](translation.md). La [règle PHPStan et `eyrie:lint`](code-tools.md#phpstan) la signalent avant l'exécution du code. |
| `MappingException` | `\LogicException` | Les attributs ou les types d'une entité sont invalides, comme une clé primaire manquante, un type de propriété qui ne peut pas être stocké, un `#[Version]` qui n'est pas un `int`, deux propriétés sur une même colonne. Levée à la première utilisation de l'entité. Levée aussi lorsqu'une colonne contient une valeur qui ne peut pas être lue dans sa propriété (pas du JSON, un objet valeur incomplet). | Corrigez l'entité : le message nomme la classe et la propriété. Voir [Types des propriétés](types.md) et [Relations](relations.md). |
| `StaleEntityException` | `\RuntimeException` | `update()`, `delete()`, `softDelete()`, `restore()` ou `Tracker::save()` n'a trouvé aucune ligne pour une entité portant un `#[Version]` (modifiée ou supprimée depuis son chargement), ou pour une entité portant un `#[Tenant]` (ligne d'un autre tenant, ou manquante). Sa propriété publique `$entity` est l'entité refusée. | Rechargez l'entité, puis appliquez de nouveau la modification, ou affichez le conflit. Voir [Détecter les modifications concurrentes](writes.md#détecter-les-modifications-concurrentes). |
| `LockNotAvailableException` | `\PDOException` | Une requête avec `forUpdate(noWait: true)` ou `forShare(noWait: true)` a rencontré des lignes verrouillées par une autre transaction. | Réessayez plus tard, ou indiquez à l'utilisateur que les lignes sont en cours de modification. Voir [Verrouiller des lignes](queries.md#verrouiller-des-lignes). |
| `TransactionCancelledException` | `\PDOException` | MySQL ou MariaDB a annulé toute la transaction après un deadlock : levée par l'instruction qui l'a subi, avec le SQLSTATE `40001`, et par toute instruction envoyée après elle dans la même transaction. | Exécutez de nouveau toute la transaction depuis son début. Voir [Deadlocks](writes.md#deadlocks-sur-mysql-et-mariadb). |
| `WriteConflictException` | `\RuntimeException` | Avec [MongoDB](documents.md#transactions), une autre transaction a modifié le même document : toute la transaction est annulée. | Exécutez de nouveau toute la transaction depuis son début, avec des documents rechargés. |
| `InvalidCursorException` | `\InvalidArgumentException` | Le curseur donné à `Query::page()` est malformé, ou a été construit pour une requête avec un autre tri : `The cursor is invalid, or was built for another sort.` | Le curseur vient généralement d'une URL : répondez par une erreur HTTP 400, ou repartez de la première page. |
| `MigrationException` | `\RuntimeException` | Une migration ne peut pas être générée ou exécutée : une migration modifiée après avoir été exécutée, une migration pas encore exécutée lors de la comparaison, une instruction qui échoue, une migration ne contenant que des commentaires, aucune entité trouvée. | Lisez le message : il nomme la migration et la solution. Voir [Migrations](migrations.md). |
| `LogicException` | `\LogicException` | Une mauvaise utilisation d'Eyrie, à corriger dans le code : une requête sans son tenant, `forUpdate()` hors d'une transaction, la lecture d'une référence, une relation inconnue, l'`include()` d'une relation qui ne peut pas être nulle dont la ligne appartient à un autre tenant, une requête dans une closure sur une autre copie de la base de données, `upsert()` sur une entité portant un `#[Version]`, une fonctionnalité que la base de données n'a pas. | Corrigez le code : le message dit ce qui est attendu. |
| `InvalidArgumentException` | `\InvalidArgumentException` | Une valeur qu'Eyrie n'accepte pas : un driver non pris en charge, un paramètre de SQL brut qui n'est pas un scalaire, des entités de classes différentes dans un même `upsert()`, une cible de la mauvaise classe dans `link()`, un nom de procédure invalide, une taille de page inférieure à 1. | Corrigez la valeur donnée : le message la nomme. |
| `RuntimeException` | `\RuntimeException` | Une erreur de l'environnement, comme un répertoire de cache dans lequel on ne peut pas écrire. | Corrigez l'environnement, comme les permissions du répertoire de cache. |

## Erreurs de la base de données

Eyrie ne vérifie pas ce que la base de données vérifie. Une contrainte non respectée lève la `\PDOException` de PDO, avec le SQLSTATE dans `getCode()` et le message de la base de données :

| Problème | PostgreSQL | MySQL, MariaDB | SQLite |
|---|---|---|---|
| Clé primaire ou valeur unique en double | `23505` | `23000` | `23000` |
| Clé étrangère qui ne fait référence à aucune ligne, ou ligne encore référencée | `23503` | `23000` | `23000` |
| `null` dans une colonne `NOT NULL` | `23502` | `23000` | `23000` |

Ces valeurs de SQLSTATE sont définies par chaque base de données ([PostgreSQL][pg-errors], [MySQL][mysql-errors]). Sur MySQL, MariaDB et SQLite, `$e->errorInfo[1]` contient le numéro d'erreur précis du driver.

```php
try {
    $db->insert(new User('ada@example.com'));
} catch (\PDOException $e) {
    if ('23505' === $e->getCode()) {   // PostgreSQL
        // l'email est déjà pris
    } else {
        throw $e;
    }
}
```

Pour éviter l'erreur plutôt que de l'intercepter, [`insertMissing()`](writes.md#insérer-ou-mettre-à-jour-par-une-clé-unique) laisse les lignes existantes inchangées.

## Dépannage

### "Typed property ... must not be accessed before initialization"

```
Error: Typed property App\Entity\Order::$user must not be accessed before initialization
```

Cette `\Error` vient de PHP, pas d'Eyrie. La propriété n'a jamais reçu de valeur. Trois causes sont fréquentes :

- **Une relation qui n'a pas été chargée.** Eyrie ne charge jamais une relation de lui-même : ajoutez-la à la requête avec `include(fn(Order $o) => $o->user)`. Voir [Charger les relations](relations.md#charger-les-relations).
- **Une clé primaire lue avant l'insertion.** Un id généré reçoit sa valeur de `insert()`.
- **Une colonne remplie par la base de données.** Une propriété laissée non initialisée à l'insertion reçoit la valeur par défaut de sa colonne dans la ligne, mais reste non initialisée dans l'objet. Donnez-lui une valeur en PHP, marquez-la `#[Generated]` pour la relire, ou rechargez l'entité.

### "lambdas have the same signature on lines ..."

```
2 lambdas have the same signature on lines 42-42 of src/Repository/OrderQueries.php: put them on separate lines
```

PHP n'indique que la ligne d'une closure, pas sa colonne. Lorsque deux requêtes sur une même ligne ont des closures avec le même opérateur, les mêmes paramètres et les mêmes variables, Eyrie ne peut pas savoir laquelle s'exécute. Placez chaque appel de la requête sur sa propre ligne, ou laissez la [règle PHP-CS-Fixer ou Rector](code-tools.md#php-cs-fixer) le faire.

### "has a #[Tenant]: choose it with forTenant()"

```
App\Entity\Invoice has a #[Tenant]: choose it with forTenant(), or read every tenant with allTenants()
```

Une `Eyrie\Exception\LogicException`. L'entité porte un `#[Tenant]`, et la base de données n'a pas été informée du tenant à lire ou à écrire. Utilisez la copie retournée par `$db->forTenant($customer)`, ou `$db->allTenants()` pour l'administration et les commandes. Voir [Tenants](soft-delete-and-tenants.md#tenants).

### "forUpdate() needs a transaction"

```
forUpdate() needs a transaction: the rows would be unlocked at once
```

Une `Eyrie\Exception\LogicException`, également pour `forShare()`. Un verrou dure jusqu'à la fin de la transaction : en dehors d'une transaction, il se terminerait avec l'instruction. Exécutez la requête, et les écritures qui reposent sur le verrou, à l'intérieur de [`$db->transaction()`](writes.md#transactions).

### "This ... is a reference"

```
This App\Entity\Customer is a reference: only its primary key is known, load it to read the rest
```

Une `Eyrie\Exception\LogicException`. L'objet vient de [`$db->reference()`](writes.md#faire-référence-à-une-entité-sans-la-charger), qui ne connaît que la clé primaire. Chargez l'entité avec une requête lorsque vous avez besoin de ses autres propriétés.

### "has no primary key value: insert it first"

```
App\Entity\User has no primary key value: insert it first
```

Une `Eyrie\Exception\LogicException`. L'entité a été donnée à `update()`, à `delete()` ou comme relation avant d'avoir été insérée. Insérez-la d'abord, ou dans le même appel à `insert()` que les entités qui y font référence.

### Une clé étrangère est devenue NULL après update()

Aucune erreur n'est levée. L'entité a été lue avec `include()` depuis une base de données dont un [filtre](queries.md#filtres-pour-toutes-les-requêtes) ou un [tenant](soft-delete-and-tenants.md#tenants) masque l'entité liée : sa propriété vaut donc `null`. Puis une **copie** en a été mise à jour : un `clone`, ou une entité reprise d'une session, d'un cache ou d'une file d'attente. Eyrie ne protège que la clé étrangère de l'objet retourné par la requête.

Écrivez la copie avec [`$db->track($copy)`](queries.md#modifier-la-copie-dune-entité-dont-une-relation-est-masquée), qui n'écrit que les colonnes modifiées.

### Requêtes qui ne correspondent pas au code après un déploiement

Après un déploiement ou une mise à jour d'Eyrie, des requêtes échouent avec une colonne inconnue, ou ne voient pas une modification d'une entité. En production (`autoReload` à `false`, comme le font les bridges hors du mode debug), une closure traduite est lue depuis le répertoire de cache sans vérifier son fichier source. Un cache laissé par la version précédente conserve le SQL précédent.

Videz le répertoire de cache à chaque déploiement, puis préchauffez-le : `bin/console cache:clear` avec Symfony, `php artisan optimize:clear` puis `php artisan optimize` avec Laravel, ou supprimez le répertoire donné à `new Database()` et appelez [`$db->warm()`](runtimes.md#préchauffer-le-cache).

### "Cannot write in the cache directory"

Une `Eyrie\Exception\RuntimeException`. L'utilisateur qui exécute PHP ne peut pas créer de fichiers dans le répertoire de cache donné à `new Database()`. Corrigez ses permissions, ou choisissez un autre répertoire.

### "eyrie.php must return the migrations"

```
No eyrie.php in /app: run the commands from the directory of this file, which ends with return new Eyrie\Schema\Migrations($database, __DIR__.'/migrations', [__DIR__.'/src']);
/app/eyrie.php must return the migrations: return new Eyrie\Schema\Migrations($database, __DIR__.'/migrations', [__DIR__.'/src']);
```

`vendor/bin/eyrie` cherche un fichier `eyrie.php` dans le répertoire courant, qui doit retourner (`return`) un objet `Migrations`. Exécutez la commande depuis la racine du projet, et vérifiez que le fichier se termine par `return new Migrations(...)`. Voir [Sans framework](migrations.md#sans-framework).

### "Eyrie needs the character set utf8mb4"

```
Eyrie needs the character set utf8mb4: add charset=utf8mb4 to the DSN of the connection
```

Une `Eyrie\Exception\LogicException`, sur MySQL et MariaDB. Ajoutez `charset=utf8mb4` au DSN : `mysql:host=localhost;dbname=app;charset=utf8mb4`. Les URL des bridges Symfony et Laravel l'ajoutent déjà. Voir [MySQL et MariaDB](mysql.md).

### "The connection uses the driver ..."

Eyrie a choisi son dialecte SQL pour une base de données, et la connexion en est une autre. Deux messages :

```
The connection uses the driver mysql, not pgsql: the driver is only needed with a closure
```

Une `Eyrie\Exception\InvalidArgumentException` levée par le constructeur : un `\PDO` a été donné avec un argument `driver:` qui en diffère. Supprimez l'argument, puisque le driver est lu depuis la connexion.

```
The connection uses the driver mysql: give it to the constructor, new Database(..., driver: 'mysql'). In Symfony or Laravel, use a URL of this database, such as mariadb:// or ?serverVersion=11.8-MariaDB
```

Une `Eyrie\Exception\LogicException` à la première instruction : la connexion est ouverte par une closure, et l'argument `driver:` est manquant (il vaut `pgsql` par défaut) ou incorrect. Donnez le driver de la connexion : `pgsql`, `mysql`, `mariadb` ou `sqlite`. Pour un serveur MariaDB, le driver est `mariadb`, pas `mysql`.

### Deadlocks sur MySQL et MariaDB

Une instruction lève une `Eyrie\Exception\TransactionCancelledException`, dont le SQLSTATE est `40001` : `The database cancelled the transaction after a deadlock: run it again from its beginning`. MySQL et MariaDB ont annulé toute la transaction. Interceptez l'erreur en dehors de `$db->transaction()`, et exécutez de nouveau toute la transaction : voir [l'exemple de nouvelle tentative](writes.md#deadlocks-sur-mysql-et-mariadb). Verrouiller les lignes dans le même ordre dans chaque transaction rend les deadlocks plus rares.

[pg-errors]: https://www.postgresql.org/docs/current/errcodes-appendix.html
[mysql-errors]: https://dev.mysql.com/doc/mysql-errors/8.4/en/server-error-reference.html
