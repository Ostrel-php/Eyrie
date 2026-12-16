---
title: SQLite
description: "Utiliser Eyrie sur SQLite, pour une petite application ou pour des tests sans serveur."
source_blob: e27cfe3ab46a
---

Eyrie fonctionne sur SQLite 3.40 ou plus, avec l'extension `pdo_sqlite`. Les entités et les closures sont les mêmes que sur PostgreSQL, et ont le même sens :

```php
use Eyrie\Database;

$db = new Database(\PDO::connect('sqlite::memory:'), __DIR__.'/var/eyrie');
$db = new Database(\PDO::connect('sqlite:'.__DIR__.'/var/app.db'), __DIR__.'/var/eyrie');
```

Quand une closure ouvre la connexion, indiquez le driver :

```php
$db = new Database(fn() => \PDO::connect('sqlite:app.db'), __DIR__.'/var/eyrie', driver: 'sqlite');
```

Dans un framework, le driver vient de la configuration : une URL `sqlite:///%kernel.project_dir%/var/app.db` pour [Symfony](symfony.md), une connexion `sqlite` pour [Laravel](laravel.md).

## Des tests sans serveur

`createTables()` crée les tables des entités, sans migrations. Cette méthode fonctionne aussi sur PostgreSQL :

```php
protected function setUp(): void
{
    $this->db = new Database(\PDO::connect('sqlite::memory:'), sys_get_temp_dir().'/eyrie-tests');
    $this->db->createTables([__DIR__.'/../src/Entity']);
}
```

Dans Symfony, définissez l'URL de l'environnement de test :

```yaml
# config/packages/eyrie.yaml
when@test:
    eyrie:
        url: 'sqlite:///:memory:'
```

Une base en mémoire disparaît avec sa connexion. Le client de test de Symfony en ouvre une nouvelle à chaque requête : appelez `$client->disableReboot()`, ou utilisez un fichier.

Ces tests sont une première étape rapide. Gardez-en quelques-uns sur la base de production, comme l'explique la section suivante.

## Ce qui diffère de PostgreSQL

- **Fonctions :** ce qui manque à SQLite est fait par PHP, appelé depuis la requête : `mb_strtolower()`, `format()`, `modify()`. Une telle condition n'utilise pas d'index.
- **`#[SqlFunction]` :** la requête exécute le corps PHP de la [fonction](database.md#fonctions-dans-les-closures), et non celle de la base de données. Un corps qui lève une exception fait échouer la requête.
- **Les dates** sont des textes en UTC, `2026-12-16 10:00:00.000000+00:00`, pour être triées dans l'ordre du temps. Écrivez-les de cette façon si vous insérez des lignes sans Eyrie.
- **Les colonnes `NUMERIC`** sont des nombres à virgule flottante : stockez un montant exact dans un `int` de centimes.
- **Les tailles** ne sont pas vérifiées : un `VARCHAR(50)` accepte un texte plus long.
- **Les tris de textes** suivent les codes des caractères, comme en PHP, et non l'alphabet d'une langue.
- **Une division par zéro** donne `null`, là où PostgreSQL lève une erreur.
- **`forUpdate()`** n'a pas d'effet : une seule connexion écrit à la fois, et une transaction qui a lu une valeur modifiée depuis ne peut pas écrire. `forUpdate(skipLocked: true)` lève une exception.
- **`insert()`** exécute une requête par entité, dans une transaction : environ 50 ms pour 1 000 entités.

SQLite n'a pas de code stocké. Les [triggers](database.md), les procédures, les fonctions qui renvoient des lignes, `#[Generated]` sans expression et l'option `using` d'un index sont refusés.

## Modifier les tables

Les migrations ne sont pas générées pour SQLite, qui modifie la plupart des colonnes en recréant la table. `eyrie:schema:check` indique ce qui manque à la base de données, et `eyrie:migrations:run` exécute les fichiers que vous écrivez dans le dossier des [migrations](migrations.md).
