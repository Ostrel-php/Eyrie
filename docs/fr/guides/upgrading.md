---
title: Mise à jour
description: "Que faire après chaque mise à jour d'Eyrie, et les changements à vérifier lors d'une mise à jour depuis la 0.12."
source_blob: be84e19f4352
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

- **Avant la 1.0,** une version mineure, comme la 0.13, peut casser l'API publique. Chaque rupture est listée dans le changelog sous « Changed » ou « Removed ».
- **À partir de la 1.0,** une version mineure ou corrective ne casse rien. Une fonctionnalité est dépréciée pendant au moins une version mineure avant d'être supprimée dans une version majeure, et chaque version majeure est accompagnée d'un fichier `UPGRADE-x.0.md`.

Pour rester sur une version mineure avant la 1.0, exigez-la avec un tilde : `composer require ostrel-php/eyrie:~0.12.2` accepte la 0.12.x et refuse la 0.13.

## De 0.12 à la version suivante

Ces changements sont dans la section `[Unreleased]` du changelog, et feront partie de la prochaine version.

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

Les versions 0.12.0 et 0.12.1 sont retirées : leurs tags pointaient vers des commits supprimés de l'historique. La 0.12.2 contient le même code que la 0.12.1. Exigez `~0.12.2`.

Depuis la 0.11, les versions 0.12 ont modifié ces comportements :

- **`upsert()` et `insertMissing()` refusent une entité portant `#[SoftDelete]`,** dont la ligne supprimée correspondrait à la clé. Un appel avec une seule entité s'exécute aussi dans une transaction.
- **Tenants :** les jointures de `orderByPath()`, de `wherePath()`, des filtres et des `include()` filtrés ont la condition du tenant. `orderByPath()` ou `wherePath()` à travers une entité filtrée lève une exception, comme le fait une closure. `link()` et `unlink()` refusent une entité ou une cible d'un autre tenant.
- **MySQL et MariaDB :** `update()` d'une entité inchangée portant un `#[Tenant]` ne lève plus `Eyrie\Exception\StaleEntityException` sur une connexion ouverte sans `ATTR_FOUND_ROWS`.
- **`Database::$compiler`** est interne, comme sa classe : seules ses `stats` peuvent être lues.
- **Les closures compilées ont changé :** videz et préchauffez le cache au déploiement.

[adr-0014]: https://github.com/Ostrel-php/Eyrie/blob/main/docs/adr/0014-public-api-and-compatibility.md
[changelog]: https://github.com/Ostrel-php/Eyrie/blob/main/CHANGELOG.md
