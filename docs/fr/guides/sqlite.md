---
title: SQLite
description: "Utiliser Eyrie sur SQLite, pour une petite application ou pour des tests sans serveur."
source_blob: f87954639da4
---

Eyrie fonctionne sur SQLite 3.40 ou plus, avec l'extension `pdo_sqlite`. Les entités et les closures sont les mêmes que sur PostgreSQL, et ont la même signification :

```php
use Eyrie\Database;

$db = new Database(\PDO::connect('sqlite::memory:'), __DIR__.'/var/eyrie');
$db = new Database(\PDO::connect('sqlite:'.__DIR__.'/var/app.db'), __DIR__.'/var/eyrie');
```

Lorsqu'une closure ouvre la connexion, nommez le driver :

```php
$db = new Database(fn() => \PDO::connect('sqlite:'.__DIR__.'/var/app.db'), __DIR__.'/var/eyrie', driver: 'sqlite');
```

Sans `driver: 'sqlite'`, la closure est lue comme une connexion PostgreSQL, et la première instruction lève `Eyrie\Exception\LogicException`. Construisez le chemin du fichier à partir de `__DIR__` : un chemin relatif comme `sqlite:app.db` est résolu depuis le répertoire de travail courant du processus, qui diffère entre une requête web, une commande et un test.

Dans un framework, le driver vient de la configuration : une URL `sqlite:///%kernel.project_dir%/var/app.db` pour [Symfony](symfony.md), une connexion `sqlite` pour [Laravel](laravel.md). Une URL avec trois barres obliques contient un chemin relatif, et une avec quatre barres obliques un chemin absolu : voir [URL de connexion](configuration.md#url-de-connexion).

## Des tests sans serveur

`createTables()` crée les tables des entités, sans migrations. Elle fonctionne aussi sur PostgreSQL, MySQL et MariaDB. Elle lève `Eyrie\Exception\LogicException` lorsqu'aucune entité n'est trouvée dans les chemins donnés :

```php
use Eyrie\Database;
use PHPUnit\Framework\TestCase;

final class UserRepositoryTest extends TestCase
{
    private Database $db;

    protected function setUp(): void
    {
        $this->db = new Database(\PDO::connect('sqlite::memory:'), sys_get_temp_dir().'/eyrie-tests');
        $this->db->createTables([__DIR__.'/../src/Entity']);
    }
}
```

Dans Symfony, définissez l'URL de l'environnement de test :

```yaml
# config/packages/eyrie.yaml
when@test:
    eyrie:
        url: 'sqlite:///:memory:'
```

Une base de données en mémoire disparaît avec sa connexion. Le client de test de Symfony en ouvre une nouvelle pour chaque requête : appelez `$client->disableReboot()`, ou utilisez un fichier.

Ces tests sont une première étape rapide. Gardez-en certains sur la base de données de production, comme l'indique la section suivante. [Tests](testing.md) décrit les autres options, comme une transaction annulée après chaque test.

## Ce qui diffère de PostgreSQL

- **Les fonctions :** ce qui manque à SQLite est fait par PHP, appelé depuis la requête : `mb_strtolower()`, `format()`, `modify()`. Une telle condition n'utilise pas d'index.
- **`#[SqlFunction]` :** la requête exécute le corps PHP de la [fonction](database.md#fonctions-dans-les-closures), et non celui de la base de données. Un corps qui lève une exception fait échouer la requête.
- **Les dates** sont des textes en UTC, `2026-12-16 10:00:00.000000+00:00`, afin qu'elles se trient dans l'ordre chronologique. Écrivez-les de cette manière si vous insérez des lignes sans Eyrie.
- **Les colonnes `NUMERIC`** sont des nombres à virgule flottante : stockez un montant exact sous forme d'`int` de centimes.
- **Les tailles** ne sont pas vérifiées : un `VARCHAR(50)` accepte un texte plus long.
- **Les tris de textes** suivent les codes des caractères, comme en PHP, et non l'alphabet d'une langue.
- **Une division par zéro** donne `null`, là où PostgreSQL lève une erreur.
- **`forUpdate()` et `forShare()`** n'ont aucun effet : une seule connexion écrit à la fois, et une transaction qui a lu une valeur modifiée depuis ne peut pas écrire. `skipLocked: true` et `noWait: true` lèvent une exception.
- **`insert()`** exécute une instruction pour chaque entité, dans une transaction : environ 50 ms pour 1 000 entités.

SQLite n'a pas de code stocké. Les [triggers](database.md), les procédures, les fonctions qui retournent des lignes, `#[Generated]` sans expression et l'option `using` d'un index sont refusés.

## Modifier les tables

Les [migrations](migrations.md) sont générées et vérifiées comme sur PostgreSQL. SQLite ne peut pas modifier la plupart des colonnes : la migration crée la table sous un autre nom, copie ses lignes, puis remplace la précédente. Les colonnes, index, triggers et clés étrangères que l'entité ne connaît pas sont conservés.

- **`-- eyrie: foreign-keys-off`,** au début d'un tel fichier, désactive les clés étrangères pendant son exécution. Sinon, SQLite supprimerait les lignes qui font référence à la table. Elles sont vérifiées à la fin : une ligne qui ne fait référence à rien annule la migration. Conservez cette ligne, et ajoutez-la à vos propres fichiers qui suppriment une table.
- **Une contrainte qu'Eyrie n'a pas écrite,** comme un `CHECK` sans [`#[Check]`](migrations.md#contraintes-de-vérification), est signalée, et les instructions restent en commentaire : complétez-les.
- **Les tables d'un autre outil,** comme [Doctrine](doctrine.md), sont converties de la même manière. Leurs dates sont lues dans le fuseau horaire de PHP.
