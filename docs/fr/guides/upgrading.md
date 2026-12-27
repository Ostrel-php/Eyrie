---
title: Mise à jour
description: "Que faire après chaque mise à jour d'Eyrie, et les changements à vérifier en venant de la 0.12 ou de la 1.0."
source_blob: 5df7806798b0
---

Cette page indique que faire après une mise à jour d'Eyrie, et liste les changements qui peuvent nécessiter une modification de votre code. Le [changelog][changelog] liste chaque changement de chaque version.

## Après chaque mise à jour

1. **Lisez le changelog** de chaque version entre la vôtre et la nouvelle. Les changements qui peuvent casser votre code sont sous « Changed » et « Removed », avec la modification à apporter.
2. **Videz et préchauffez le cache** des requêtes traduites. Le format des fichiers compilés peut changer dans n'importe quelle version, et une nouvelle version peut traduire une closure différemment.
   - Symfony : `bin/console cache:clear`, qui préchauffe aussi le cache.
   - Laravel : `php artisan optimize:clear`, puis `php artisan optimize`.
   - Sans framework : supprimez les fichiers du répertoire de cache, puis appelez `$db->warm()` : voir [Cache et runtimes](runtimes.md#sans-framework).
3. **Vérifiez les requêtes et le schéma** en CI : `eyrie:lint` (Symfony) ou `eyrie:warm` (Laravel), puis `eyrie:schema:check`. Une nouvelle version peut indexer ou typer une colonne différemment : lorsque `eyrie:schema:check` échoue, générez une migration et relisez-la. Voir [Migrations](migrations.md).

## Règles de compatibilité

L'API publique est ce que la documentation décrit, listé dans l'[ADR 0014][adr-0014]. Les classes et méthodes marquées `@internal` n'en font pas partie, pas plus que le SQL généré, le contenu du répertoire de cache, le panneau du profiler et les messages d'erreur.

- **Avant la 1.0,** une version mineure pouvait casser l'API publique. Chaque rupture est listée dans le changelog sous « Changed » ou « Removed ».
- **Depuis la 1.0,** une version mineure ou corrective ne casse rien, à part une requête qui ignorait un tenant ou un filtre sans le dire : elle peut désormais lever une exception. Une fonctionnalité est dépréciée pendant au moins une version mineure avant d'être retirée dans une version majeure, et chaque version majeure vient avec un fichier `UPGRADE-x.0.md`.
- **Le [mapper de documents](documents.md) est une exception :** il est expérimental, et peut changer dans une version mineure.

Exigez `ostrel-php/eyrie:^1.0` : Composer accepte alors toutes les versions 1.x, sans rupture.

## De la 1.0 à la 1.1

Deux requêtes s'exécutaient en 1.0 alors qu'elles ignoraient un tenant ou un filtre. Elles lèvent désormais une `Eyrie\Exception\LogicException` :

- **Une entité portant un `#[Tenant]` lue par une jointure dans une sous-requête,** comme `array_any($p->comments, fn(Comment $c) => $c->author->name === $name)`, sur une base de données sans tenant : elle lisait les lignes de tous les tenants. Utilisez la copie de `forTenant()`, ou `allTenants()` si c'est ce que vous voulez.
- **Une requête dans une closure qui part d'une autre copie de la base de données,** avec un filtre ou un tenant que la requête autour n'a pas : ils n'étaient pas appliqués. Partez de la même copie pour les deux requêtes.

Dans Symfony, un argument de contrôleur typé par une entité est désormais résolu par Eyrie. Votre propre résolveur passe toujours en premier lorsque la route a un `id`. Lorsque la route nomme l'argument, comme `/posts/{post}`, donnez au vôtre une priorité supérieure à 110, ou mettez `#[MapEntity(disabled: true)]` sur l'argument : voir [Les entités dans les contrôleurs](symfony.md#les-entités-dans-les-contrôleurs).

Le SQL généré par `Query::count()` ne trie plus, et une requête qui levait une exception à cause d'un filtre sur une autre entité s'exécute désormais : voir [Filtres pour toutes les requêtes](queries.md#filtres-pour-toutes-les-requêtes).

## De 0.12 à 1.0

Ces changements font partie de la 1.0.0. `UPGRADE-1.0.md`, à la racine du dépôt, les résume.

### Exceptions

Chaque exception levée par Eyrie implémente désormais `Eyrie\Exception\EyrieException`. Les mauvaises utilisations lèvent `Eyrie\Exception\LogicException` ou `Eyrie\Exception\InvalidArgumentException`, qui étendent `\LogicException` et `\InvalidArgumentException`.

- **Les blocs `catch` existants fonctionnent toujours :** `catch (\LogicException $e)` et `catch (\InvalidArgumentException $e)` interceptent toujours ces exceptions.
- **`catch (EyrieException $e)`** intercepte désormais toutes les exceptions d'Eyrie. Il n'intercepte pas les erreurs de PDO et de la base de données, qui restent des `\PDOException`.
- **Un deadlock qui annule une transaction sur MySQL** lève `Eyrie\Exception\TransactionCancelledException`, qui étend `\PDOException`.

Voir [Erreurs](errors.md) et la [référence de l'API](../api/exceptions.md).

### Driver donné à `new Database()`

`new Database()` lève désormais `Eyrie\Exception\InvalidArgumentException` lorsque son `driver` diffère de celui d'un objet `PDO` donné tel quel. L'argument était ignoré.

```php
use Eyrie\Database;

// lève désormais une exception : la connexion est PostgreSQL
new Database(\PDO::connect('pgsql:host=localhost;dbname=app'), __DIR__.'/var/eyrie', driver: 'mysql');

// avec un objet PDO, ne donnez pas le driver : il est lu depuis la connexion
new Database(\PDO::connect('pgsql:host=localhost;dbname=app'), __DIR__.'/var/eyrie');
```

Avec une closure, rien ne change : le driver est toujours `pgsql` par défaut, et une closure qui ouvre une connexion d'un autre driver lève `Eyrie\Exception\LogicException` à la première instruction.

### Écritures de plusieurs entités dans une transaction

`insert()`, `update()`, `delete()`, `softDelete()` et `restore()` recevant plusieurs entités, ainsi que `Tracker::save()`, s'exécutent dans une transaction : toutes les entités sont écrites, ou aucune. Auparavant, sur PostgreSQL et MySQL, un échec dans une instruction ultérieure pouvait laisser une partie des entités écrites.

- Le code qui interceptait l'erreur pour conserver les entités déjà écrites doit désormais les écrire un appel à la fois.
- À l'intérieur de votre propre `$db->transaction()`, les écritures utilisent un savepoint : le comportement de votre transaction ne change pas.

Voir [Écrire des données](writes.md#transactions).

### Constructeurs internes

Les constructeurs de `Query` et de `Tracker`, ainsi que `UntranslatableExpression::at()`, sont internes. Créez une requête avec `$db->from()` et un tracker avec `$db->track()`. Le code qui appelait `new Query(...)` ou `new Tracker(...)` doit utiliser ces méthodes.

### `wherePath()` avec un opérateur inconnu

`wherePath()` avec un opérateur qui n'existe pas lève `Eyrie\Exception\InvalidArgumentException`. Il levait une `\UnhandledMatchError`. Remplacez un éventuel `catch (\UnhandledMatchError $e)` placé autour.

## Au sein de la 0.12

Exigez `ostrel-php/eyrie:^1.0` : Composer accepte alors toutes les versions 1.x, sans rupture.

Depuis la 0.11, les versions 0.12 ont modifié ces comportements :

- **`upsert()` et `insertMissing()` refusent une entité portant `#[SoftDelete]`,** dont la ligne supprimée correspondrait à la clé. Un appel avec une seule entité s'exécute aussi dans une transaction.
- **Tenants :** les jointures de `orderByPath()`, de `wherePath()`, des filtres et des `include()` filtrés ont la condition du tenant. `orderByPath()` ou `wherePath()` à travers une entité filtrée lève une exception, comme le fait une closure. `link()` et `unlink()` refusent une entité ou une cible d'un autre tenant.
- **MySQL et MariaDB :** `update()` d'une entité inchangée portant un `#[Tenant]` ne lève plus `Eyrie\Exception\StaleEntityException` sur une connexion ouverte sans `ATTR_FOUND_ROWS`.
- **`Database::$compiler`** est interne, comme sa classe : seules ses `stats` peuvent être lues.
- **Les closures compilées ont changé :** videz et préchauffez le cache au déploiement.

[adr-0014]: https://github.com/Ostrel-php/Eyrie/blob/main/docs/adr/0014-public-api-and-compatibility.md
[changelog]: https://github.com/Ostrel-php/Eyrie/blob/main/CHANGELOG.md
