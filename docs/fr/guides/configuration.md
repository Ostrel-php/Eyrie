---
title: Référence de configuration
description: "Tous les réglages d'Eyrie en un seul endroit : les constructeurs de Database et de Migrations, les clés Symfony et Laravel, les URL de connexion et les commandes."
source_blob: f5c02a75bc5f
---

Cette page liste tous les réglages d'Eyrie, avec leur type et leur valeur par défaut, pour les trois manières de l'utiliser : PHP seul, le bundle Symfony et le service provider Laravel. Les guides expliquent quand les modifier : [Symfony](symfony.md), [Laravel](laravel.md), [Migrations](migrations.md), [Cache et runtimes](runtimes.md).

## L'objet Database

`new Database()` encapsule une connexion. Le bundle et le service provider le créent pour vous à partir de leur configuration.

```php
use Eyrie\Database;

$db = new Database(
    pdo: static fn (): \PDO => \PDO::connect('pgsql:host=localhost;dbname=app', 'app', 'secret'),
    cacheDir: __DIR__.'/var/eyrie',
    autoReload: false,
    logger: null,
    driver: 'pgsql',
);
```

| Paramètre | Type | Défaut | Description |
|---|---|---|---|
| `pdo` | `\PDO` ou `\Closure(): \PDO` | obligatoire | La connexion, ou une closure qui l'ouvre. La closure est appelée pour la première instruction, et de nouveau lorsqu'un worker constate que la connexion est perdue : voir [Cache et runtimes](runtimes.md#mode-worker). Un objet `\PDO` n'est jamais remplacé. |
| `cacheDir` | `string` | obligatoire | Répertoire des closures traduites, créé s'il n'existe pas : un fichier PHP pour chaque closure, lu par opcache. Videz-le à chaque déploiement. |
| `autoReload` | `bool` | `true` | Traduit de nouveau une closure lorsque son fichier source change. Utilisez `true` en développement et `false` en production. |
| `logger` | `?QueryLogger` | `null` | Reçoit chaque instruction qui a réussi, avec ses paramètres et sa durée : voir [QueryLogger](../api/extension.md#querylogger). |
| `driver` | `?string` | `null` | `pgsql`, `mysql`, `mariadb` ou `sqlite`. Nécessaire avec une closure, qui est lue comme `pgsql` sans lui. Avec un objet `\PDO`, le driver est lu depuis la connexion : ne le donnez pas. |

Le driver détermine le dialecte SQL avant l'ouverture de la connexion. Deux erreurs lèvent une exception :

- Un `driver` différent de celui d'un objet `\PDO` lève `Eyrie\Exception\InvalidArgumentException` dans le constructeur.
- Une closure qui ouvre une connexion d'un autre driver que celui déclaré (par exemple une connexion MySQL sans `driver: 'mysql'`) lève `Eyrie\Exception\LogicException` lorsque la première instruction l'ouvre.

Créer une `Database` avec une closure n'envoie rien à la base de données : la connexion est ouverte par la première instruction. Voir la [référence de l'API](../api/database.md#constructor).

## L'objet Migrations

`new Migrations()` décrit où se trouvent les entités et les migrations. Le bundle et le service provider le construisent à partir des clés des sections suivantes ; sans framework, le fichier `eyrie.php` le retourne (voir [Migrations](migrations.md#sans-framework)).

| Paramètre | Type | Défaut | Clé Symfony | Clé Laravel |
|---|---|---|---|---|
| `db` | `Database` | obligatoire | (le service `Database`) | (le singleton `Database`) |
| `directory` | `string` | obligatoire | `migrations` | `migrations` |
| `paths` | `list<string>` | obligatoire | `paths` | `paths` |
| `ignoredTables` | `list<string>` | `[]` | `ignored_tables` | `ignored_tables` |
| `ignoredColumns` | `list<string>` | `[]` | `ignored_columns` | `ignored_columns` |
| `functions` | `?string` | `null` | `functions` | `functions` |
| `ignoredFunctions` | `list<string>` | `[]` | `ignored_functions` | `ignored_functions` |

- **`directory` :** l'endroit où les migrations `.sql` sont écrites et lues. Il est créé s'il n'existe pas.
- **`paths` :** les fichiers ou répertoires qui contiennent les entités. Les migrations et la vérification du schéma ne connaissent que les entités qui s'y trouvent : une entité en dehors de ces chemins leur est invisible, et sa table n'est jamais créée.
- **`ignoredTables` :** des tables qui ne sont jamais comparées, même lorsqu'une entité les utilise. Des noms, ou des motifs avec `*`, comme `messenger_*`.
- **`ignoredColumns` :** des colonnes qui ne sont jamais comparées, écrites `table.column`, ou un motif comme `*.legacy_*`. Une valeur sans point lève `Eyrie\Exception\InvalidArgumentException`.
- **`functions` :** le répertoire des fonctions et procédures de la base de données, une pour chaque fichier `.sql` : voir [Fonctions et triggers](database.md).
- **`ignoredFunctions` :** des fonctions et triggers dont la suppression n'est jamais proposée. Des noms ou des motifs.

Voir la [référence de l'API](../api/migrations.md#constructor).

## Bundle Symfony

Les clés de `config/packages/eyrie.yaml`. `bin/console config:dump-reference eyrie` affiche la même référence pour votre version installée.

| Clé | Type | Défaut | Description |
|---|---|---|---|
| `url` | `string` | `'%env(resolve:DATABASE_URL)%'` | URL de connexion : voir [URL de connexion](#url-de-connexion). Elle ne peut pas être vide. |
| `persistent` | `bool` | `false` | Conserve la connexion d'un processus php-fpm pour ses requêtes suivantes : voir [Connexions persistantes](runtimes.md#connexions-persistantes). |
| `request_database` | `string` | `Eyrie\Database` | Le service qui donne la base de données d'une requête HTTP aux arguments des contrôleurs et à `#[UniqueEntity]` : un `Eyrie\Database` avec `shared: false`. Voir [La base de données d'une requête](symfony.md#la-base-de-données-dune-requête). |
| `documents` | `?string` | `null` | URL de MongoDB, qui nomme la base de données, pour le [mapper de documents](documents.md). Sans elle, il n'y a pas de service `DocumentStore`. |
| `request_documents` | `string` | `Eyrie\Document\DocumentStore` | Le même que `request_database`, pour les documents. |
| `paths` | `list<string>` | `['%kernel.project_dir%/src']` | L'emplacement des entités, pour les migrations et la vérification du schéma, et l'endroit où le préchauffage du cache et `eyrie:lint` cherchent les requêtes. |
| `migrations` | `string` | `'%kernel.project_dir%/migrations'` | Répertoire des migrations SQL. Il ne peut pas être vide. |
| `ignored_tables` | `list<string>` | `[]` | Voir `ignoredTables` ci-dessus. |
| `ignored_columns` | `list<string>` | `[]` | Voir `ignoredColumns` ci-dessus. |
| `functions` | `string` | `'%kernel.project_dir%/database'` | Voir `functions` ci-dessus. |
| `ignored_functions` | `list<string>` | `[]` | Voir `ignoredFunctions` ci-dessus. |

Certains réglages ne sont pas des clés : ils suivent `kernel.debug`.

| Réglage | Avec `kernel.debug: true` | Avec `kernel.debug: false` |
|---|---|---|
| `autoReload` | `true` | `false` |
| `logger` | le logger du panneau du profiler | aucun |
| `cacheDir` | `%kernel.cache_dir%/eyrie` | `%kernel.cache_dir%/eyrie` |

Le bundle n'a pas de clé pour votre propre `QueryLogger`.

## Service provider Laravel

Les clés de `config/eyrie.php`, publié avec `php artisan vendor:publish --tag=eyrie-config`.

| Clé | Type | Défaut | Variable d'environnement | Description |
|---|---|---|---|---|
| `url` | `?string` | `env('EYRIE_DATABASE_URL')` | `EYRIE_DATABASE_URL` | URL de connexion : voir [URL de connexion](#url-de-connexion). Lorsqu'elle est vide, la connexion ci-dessous est utilisée. |
| `connection` | `?string` | `env('EYRIE_CONNECTION')` | `EYRIE_CONNECTION` | Nom d'une connexion de `config/database.php`. Lorsqu'il est vide, la connexion par défaut (`database.default`) est utilisée. |
| `persistent` | `bool` | `env('EYRIE_PERSISTENT', false)` | `EYRIE_PERSISTENT` | Conserve la connexion d'un processus php-fpm pour ses requêtes suivantes. `EYRIE_PERSISTENT=true` l'active : Laravel lit `true` et `false` dans un fichier `.env` comme des booléens. |
| `documents` | `?string` | `env('EYRIE_DOCUMENTS_URL')` | `EYRIE_DOCUMENTS_URL` | URL de MongoDB, qui nomme la base de données, pour le [mapper de documents](documents.md). |
| `paths` | `list<string>` | `[app_path()]` | | L'emplacement des entités, pour les migrations et la vérification du schéma, et l'endroit où `eyrie:warm` cherche les requêtes. |
| `cache_path` | `string` | `storage_path('framework/cache/eyrie')` | | Le `cacheDir` de la `Database`. |
| `migrations` | `string` | `database_path('eyrie')` | | Répertoire des migrations SQL. |
| `ignored_tables` | `list<string>` | `[]` | | Voir `ignoredTables` ci-dessus. |
| `ignored_columns` | `list<string>` | `[]` | | Voir `ignoredColumns` ci-dessus. |
| `functions` | `?string` | `database_path('functions')` | | Voir `functions` ci-dessus. |
| `ignored_functions` | `list<string>` | `[]` | | Voir `ignoredFunctions` ci-dessus. |

`autoReload` suit `app.debug` (`APP_DEBUG`). Le service provider ne définit aucun logger.

La connexion est choisie dans cet ordre :

1. `eyrie.url`, lorsqu'elle n'est pas vide.
2. Sinon, la connexion nommée par `eyrie.connection`, ou la connexion par défaut. Si cette connexion a une `url` non vide, l'URL est utilisée.
3. Sinon, ses `driver`, `host`, `port`, `database`, `username` et `password`. Le driver doit être `pgsql`, `mysql`, `mariadb` ou `sqlite` ; un autre lève `Eyrie\Exception\InvalidArgumentException` à l'ouverture de la connexion. Les autres clés de la connexion, comme `charset`, `sslmode` ou `options`, ne sont pas lues.

## URL de connexion

L'`url` de Symfony, l'`url` de Laravel et `Eyrie\Bridge\ConnectionFactory::fromUrl()` acceptent ces URL :

| Base de données | URL | Remarques |
|---|---|---|
| PostgreSQL | `postgresql://user:password@host:5432/database` | Les schémas `postgres://` et `pgsql://` fonctionnent aussi. Le port est 5432 par défaut. |
| MySQL | `mysql://user:password@host:3306/database` | Le port est 3306 par défaut. |
| MariaDB | `mariadb://user:password@host:3306/database` | Ou une URL `mysql://` dont la query string a un `serverVersion` qui contient `mariadb`, comme `?serverVersion=11.8.10-MariaDB`, tel que Doctrine l'écrit. |
| SQLite, fichier relatif | `sqlite:///var/app.db` | Trois barres obliques : le chemin `var/app.db` est relatif au répertoire de travail courant du processus. |
| SQLite, fichier absolu | `sqlite:////srv/app/var/app.db` | Quatre barres obliques : le chemin est `/srv/app/var/app.db`. Dans Symfony, `sqlite:///%kernel.project_dir%/var/app.db` donne aussi un chemin absolu : la valeur par défaut `%env(resolve:DATABASE_URL)%` remplace le paramètre, qui commence par une barre oblique. |
| SQLite, en mémoire | `sqlite:///:memory:` | La base de données disparaît avec sa connexion. |

- **L'hôte** est `localhost` lorsque l'URL n'en a pas.
- **L'utilisateur et le mot de passe** sont encodés pour une URL : écrivez `%40` pour `@`, `%2F` pour `/`, `%3A` pour `:`.
- **La query string est ignorée.** Son seul usage est la détection de MariaDB par `serverVersion`. Des options comme `?sslmode=require`, `?charset=utf8` ou `?serverVersion=16` n'ont aucun effet. Une `DATABASE_URL` écrite pour Doctrine est acceptée telle quelle, mais ses options ne sont pas appliquées.
- **Un autre schéma** lève `Eyrie\Exception\InvalidArgumentException` à l'ouverture de la connexion. Une connexion qui échoue lève `\PDOException`.

## Options PDO définies par les intégrations

`ConnectionFactory`, utilisée par le bundle et le service provider, ouvre la connexion avec ces réglages. Sans framework, définissez-les vous-même lorsqu'ils comptent (voir [MySQL et MariaDB](mysql.md)).

| Réglage | Bases de données | Pourquoi |
|---|---|---|
| `\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION` | toutes | PDO lève `\PDOException` en cas d'erreur. PHP 8 le fait déjà par défaut. |
| `\PDO::ATTR_PERSISTENT` | toutes | La valeur de `persistent`. |
| `charset=utf8mb4` dans le DSN | MySQL, MariaDB | Eyrie refuse une connexion avec un autre jeu de caractères. |
| `\Pdo\Mysql::ATTR_FOUND_ROWS => true` | MySQL, MariaDB | `update()` compte les lignes trouvées, comme le font les autres bases de données, et pas seulement les lignes dont les valeurs changent. |
| `\Pdo\Mysql::ATTR_MULTI_STATEMENTS => false` | MySQL, MariaDB | Avec plusieurs instructions dans un même texte, PDO ne signalerait que les erreurs de la première. |

Voir la [référence de l'API](../api/bridges.md#connectionfactory).

## Commandes

Les mêmes tâches portent des noms différents dans chaque intégration. Sans framework, `vendor/bin/eyrie` ne fournit que les commandes des migrations et des index, et a besoin de `symfony/console`.

| Tâche | Symfony | Laravel | Sans framework |
|---|---|---|---|
| Générer une migration | `bin/console eyrie:migrations:generate [name]` | `php artisan eyrie:migrations:generate [name]` | `vendor/bin/eyrie migrations:generate [name]` |
| Exécuter les migrations en attente | `bin/console eyrie:migrations:run` | `php artisan eyrie:migrations:run` | `vendor/bin/eyrie migrations:run` |
| Lister les migrations et leur état | `bin/console eyrie:migrations:status` | `php artisan eyrie:migrations:status` | `vendor/bin/eyrie migrations:status` |
| Vérifier la base de données par rapport aux entités | `bin/console eyrie:schema:check` | `php artisan eyrie:schema:check` | `vendor/bin/eyrie schema:check` |
| Vérifier les index des [documents](documents.md#index) | `bin/console eyrie:indexes:check` | `php artisan eyrie:indexes:check` | `vendor/bin/eyrie indexes:check` |
| Créer les index absents | `bin/console eyrie:indexes:create` | `php artisan eyrie:indexes:create` | `vendor/bin/eyrie indexes:create` |
| Vérifier que chaque requête peut être traduite | `bin/console eyrie:lint` | `php artisan eyrie:warm` | `$db->warm()` dans un script : voir [Cache et runtimes](runtimes.md#sans-framework) |
| Traduire les requêtes dans le cache | `bin/console cache:warmup` (exécuté aussi par `cache:clear`) | `php artisan eyrie:warm` (exécuté aussi par `php artisan optimize`) | `$db->warm()` dans un script |
| Vider les requêtes traduites | `bin/console cache:clear` | `php artisan eyrie:clear` (exécuté aussi par `php artisan optimize:clear`) | supprimer les fichiers du répertoire de cache |

- `eyrie:migrations:generate` et `eyrie:schema:check` acceptent l'option `--detect-removed-entities` : voir [Migrations](migrations.md#supprimer-ou-renommer-une-entité).
- `eyrie:lint` ne fait que vérifier : il n'écrit rien dans le cache. `php artisan eyrie:warm` vérifie et écrit. Les deux se terminent avec un code non nul lorsqu'une requête ne peut pas être traduite.
- `cache:warmup` dans Symfony ignore les requêtes qui ne peuvent pas être traduites, sans échouer : exécutez `eyrie:lint` en CI pour les trouver.
