---
title: Démarrage
description: Installer Eyrie, mapper une entité, créer sa table, insérer une ligne et écrire une première requête.
source_blob: 82355b056b46
---

Cette page construit un petit projet à partir de zéro : elle installe Eyrie, mappe une classe sur une table, crée la table, insère une ligne, puis l'interroge. Suivie dans l'ordre, chaque étape fonctionne telle qu'elle est écrite. Les exemples utilisent PostgreSQL ; les guides [MySQL](guides/mysql.md) et [SQLite](guides/sqlite.md) donnent les différences des autres bases de données.

:::note
Eyrie suit le versionnage sémantique depuis la 1.0 : une version mineure ou corrective ne casse pas l'API publique. Si vous venez de la 0.12, lisez le [guide de mise à jour](guides/upgrading.md).
:::

## Prérequis

- PHP 8.4.28 ou supérieur sur la branche 8.4, 8.5.13 ou supérieur sur la branche 8.5, ou PHP 8.6
- PostgreSQL avec l'extension `pdo_pgsql`, [MySQL](guides/mysql.md) 8.4 ou MariaDB 10.11 avec `pdo_mysql`, ou [SQLite](guides/sqlite.md) 3.40 avec `pdo_sqlite`
- L'extension `mbstring`

## Installation

```bash
composer require ostrel-php/eyrie
```

Dans une application Symfony ou Laravel, suivez plutôt le guide [Symfony](guides/symfony.md) ou [Laravel](guides/laravel.md) au lieu de créer l'objet `Database` ci-dessous : le framework le crée pour vous, et fournit les commandes sous la forme `bin/console eyrie:...` ou `php artisan eyrie:...`.

Les entités doivent être chargées par l'autoloader de Composer : Eyrie les trouve par leur nom de classe. Cette page les place dans `src/`, sous le namespace `App\`. Si votre `composer.json` n'a pas encore de section `autoload`, ajoutez-en une, puis exécutez `composer dump-autoload` :

```json
{
    "autoload": {
        "psr-4": {
            "App\\": "src/"
        }
    }
}
```

À la fin de cette page, le projet contient ces fichiers :

```
composer.json
bootstrap.php            crée l'objet Database
eyrie.php                configure les commandes de migration
index.php                votre code
src/Entity/User.php
src/Entity/UserStatus.php
migrations/              les migrations SQL, générées
var/eyrie/               le cache des requêtes traduites, généré
```

## Mapper une entité

Une entité est une classe portant l'attribut `#[Entity]`. Ses propriétés sont mappées sur des colonnes nommées en snake case : `createdAt` est lue depuis `created_at`.

```php
<?php

// src/Entity/User.php
namespace App\Entity;

use Eyrie\Mapping\Column;
use Eyrie\Mapping\Entity;

#[Entity(table: 'users')]
final class User
{
    public private(set) int $id;

    public function __construct(
        public string $email,
        public int $age,
        public UserStatus $status,
        public ?string $nickname,
        #[Column(name: 'registered_at')]
        public \DateTimeImmutable $createdAt,
    ) {}
}
```

Le statut est une backed enum. Eyrie stocke la valeur de ses cas, ici une chaîne, et la reconvertit en cas lorsqu'il lit la ligne :

```php
<?php

// src/Entity/UserStatus.php
namespace App\Entity;

enum UserStatus: string
{
    case Active = 'active';
    case Banned = 'banned';
}
```

- Sans `table`, le nom de la table est le nom de la classe en snake case : `OrderLine` lit la table `order_line`.
- `#[Column(name: ...)]` définit le nom d'une colonne qui ne suit pas la convention.
- La clé primaire est la propriété `id`, sauf si d'autres propriétés portent l'attribut `#[PrimaryKey]`.
- L'`id` est généré par la base de données. Il est déclaré en dehors du constructeur, avec la visibilité asymétrique de PHP 8.4 : votre code peut le lire, et Eyrie l'affecte après l'insertion.
- Chaque propriété non statique est mappée, sauf une propriété portant l'attribut `#[NotMapped]`, et une propriété virtuelle (une propriété avec des hooks qui ne stocke aucune valeur, comme `public string $label { get => ...; }`).
- Les principaux types sont `int`, `float`, `bool`, `string`, `array` (stocké en JSON), `\DateTimeImmutable` et les backed enums. Un type nullable, comme `?string`, mappe une colonne nullable. Les objets valeur, comme une classe `Uuid` ou `Money`, sont décrits dans [Types des propriétés](guides/types.md).

Eyrie crée les entités qu'il lit sans appeler leur constructeur, puis affecte leurs propriétés : les propriétés readonly et privées sont prises en charge.

## Créer l'objet Database

`Database` est le point d'entrée d'Eyrie. Il prend une connexion et un répertoire de cache, où sont stockées les requêtes traduites. Créez-le dans un fichier que le reste du code inclut :

```php
<?php

// bootstrap.php
use Eyrie\Database;

require_once __DIR__.'/vendor/autoload.php';

return new Database(
    new \PDO('pgsql:host=localhost;dbname=app', 'app', 'secret'),
    __DIR__.'/var/eyrie',
);
```

`Database` ne conserve aucun état lié à une requête HTTP : créez-le une seule fois par processus, y compris en mode worker.

Eyrie compte sur PDO pour lever une `\PDOException` lorsque la base de données refuse une instruction. C'est le mode d'erreur par défaut de PDO depuis PHP 8.0 (`PDO::ERRMODE_EXCEPTION`) : ne le modifiez pas.

### Options du constructeur

| Argument | Défaut | Description |
|---|---|---|
| `pdo` | obligatoire | Un objet `\PDO`, ou une closure qui en retourne un. Avec une closure, la connexion est ouverte par la première instruction, et rouverte dans un worker de longue durée lorsque la base de données l'a fermée. Voir [Cache et runtimes](guides/runtimes.md#mode-worker). |
| `cacheDir` | obligatoire | Le répertoire des requêtes traduites, créé s'il n'existe pas. Videz-le à chaque déploiement, puis préchauffez-le : voir [Cache et runtimes](guides/runtimes.md#préchauffer-le-cache). |
| `autoReload` | `true` | Vérifie la date de modification des fichiers sources, et traduit de nouveau une closure lorsque son fichier a changé. Passez-le à `false` en production. |
| `logger` | `null` | Un `Eyrie\QueryLogger`, qui reçoit chaque instruction avec ses paramètres et sa durée. |
| `driver` | `null` | La base de données, nécessaire seulement avec une closure, car la connexion n'est pas encore ouverte : `pgsql` (par défaut), `mysql`, `mariadb` ou `sqlite`. Avec un objet `\PDO`, le driver est lu depuis celui-ci, et une valeur différente lève une `Eyrie\Exception\InvalidArgumentException`. |

Chaque méthode de `Database` est décrite dans la [référence de l'API](api/database.md).

## Créer la table

Eyrie écrit la table sous forme de migration SQL, à partir des entités. Les commandes de migration sont exécutées par `vendor/bin/eyrie`, qui a besoin du composant console de Symfony et d'un fichier `eyrie.php`.

`eyrie.php` retourne un objet `Eyrie\Schema\Migrations` : la base de données, le répertoire des migrations, et les répertoires des entités :

```php
<?php

// eyrie.php
use Eyrie\Schema\Migrations;

$db = require __DIR__.'/bootstrap.php';

return new Migrations($db, __DIR__.'/migrations', [__DIR__.'/src']);
```

`vendor/bin/eyrie` lit `eyrie.php` dans le répertoire courant : exécutez les commandes depuis le répertoire qui le contient, ici la racine du projet.

```bash
composer require symfony/console
vendor/bin/eyrie migrations:generate create_users
vendor/bin/eyrie migrations:run
```

La première commande écrit un fichier comme `migrations/20261224101558_create_users.sql`, à relire et à commiter avec le code :

```sql
-- Generated by Eyrie from the entities: review it before running it.

CREATE TABLE "users" (
    "id" BIGINT GENERATED BY DEFAULT AS IDENTITY PRIMARY KEY,
    "email" TEXT NOT NULL,
    "age" BIGINT NOT NULL,
    "status" TEXT NOT NULL,
    "nickname" TEXT,
    "registered_at" TIMESTAMPTZ NOT NULL
);
```

La seconde l'exécute. Le guide [Migrations](guides/migrations.md) décrit les autres commandes et options, et comment adopter une base de données existante.

## Insérer une ligne

`insert()` écrit l'entité immédiatement. Après l'appel, l'`id` généré par la base de données est affecté à l'entité :

```php
<?php

// index.php
use App\Entity\User;
use App\Entity\UserStatus;

$db = require __DIR__.'/bootstrap.php';

$user = new User('ada@example.com', 36, UserStatus::Active, null, new \DateTimeImmutable());
$db->insert($user);      // INSERT INTO "users" (...) VALUES (...) RETURNING "id"

echo $user->id;          // 1
```

Il n'y a ni unit of work ni `flush()` : chaque méthode d'écriture exécute ses instructions au moment où elle est appelée. Le guide [Écrire des données](guides/writes.md) couvre les mises à jour, les suppressions et les transactions.

## Une première requête

Ajoutez la requête à `index.php` :

```php
$min = 18;

$adults = $db->from(User::class)
    ->where(fn(User $u) => $u->age >= $min)
    ->orderBy(fn(User $u) => $u->email)
    ->toList();
```

`toList()` retourne une liste d'objets `User`. La closure n'est jamais appelée : Eyrie lit son code, le traduit en SQL, et envoie la valeur de `$min` comme paramètre. [Comment fonctionne Eyrie](guides/concepts.md) explique cette traduction, et à quel moment elle a lieu.

Pour voir le SQL généré sans l'exécuter, appelez `toSql()`. Elle retourne le SQL et la liste de ses paramètres :

```php
[$sql, $parameters] = $db->from(User::class)
    ->where(fn(User $u) => $u->age >= $min)
    ->toSql();

// $sql:        SELECT t0."id", t0."email", t0."age", t0."status", t0."nickname", t0."registered_at" FROM "users" t0 WHERE (t0."age" >= ?)
// $parameters: [18]
```

Une closure qui ne peut pas être traduite, comme une closure qui appelle une méthode de l'entité, lève une `Eyrie\Exception\UntranslatableExpression` avec son fichier et sa ligne. Les [Règles de traduction](guides/translation.md) listent ce qu'une closure peut contenir.

## Étapes suivantes

Commencez ici :

- [Comment fonctionne Eyrie](guides/concepts.md) : la traduction des closures, le cache, le moment où les requêtes s'exécutent, les écritures et le chargement.

Guides :

- [Écrire des requêtes](guides/queries.md) : filtres, tri, pagination, projections, regroupement et verrous.
- [Règles de traduction](guides/translation.md) : les opérateurs et les fonctions qu'une closure peut utiliser.
- [Relations](guides/relations.md) : mapper, parcourir et charger les relations.
- [Écrire des données](guides/writes.md) : insertion, mise à jour, suppression, upsert, suivi des modifications et transactions.
- [Soft delete et tenants](guides/soft-delete-and-tenants.md) : masquer les lignes supprimées, et isoler les lignes de chaque tenant.
- [Types des propriétés](guides/types.md) : JSON, objets valeur et types personnalisés.
- [Migrations](guides/migrations.md) : créer et modifier les tables à partir des entités, et vérifier la base de données en CI.
- [Fonctions et triggers](guides/database.md) : conserver le code de la base de données avec l'application.
- [Cache et runtimes](guides/runtimes.md) : php-fpm, FrankenPHP, le mode worker et le préchauffage du cache.
- [Tests](guides/testing.md) : tester le code qui utilise Eyrie.
- [MySQL et MariaDB](guides/mysql.md) et [SQLite](guides/sqlite.md) : les différences de ces bases de données.
- [Outils de qualité du code](guides/code-tools.md) : PHPStan, PHP-CS-Fixer et Rector.
- [Venir de Doctrine](guides/doctrine.md) : convertir une application de Doctrine.
- [Eyrie face à Doctrine](guides/eyrie-vs-doctrine.md) : les deux ORM comparés, fonctionnalité par fonctionnalité, avec des mesures.
- [Erreurs et dépannage](guides/errors.md) : les exceptions d'Eyrie, et comment les résoudre.
- [Référence de configuration](guides/configuration.md) : chaque option, avec et sans framework.
- [Mise à jour](guides/upgrading.md) : les modifications à apporter entre deux versions.

Intégrations :

- [Symfony](guides/symfony.md), [Laravel](guides/laravel.md) et [Ostrel](guides/ostrel.md) : utiliser Eyrie dans votre framework.

Référence :

- [Référence de l'API](api/index.md) : chaque classe et méthode publique d'Eyrie.
