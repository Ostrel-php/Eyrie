---
title: Démarrage
description: Mapper une entité et écrire une première requête avec Eyrie.
source_blob: 5427d7ab6af2
---

Cette page installe Eyrie, mappe une classe sur une table, puis l'interroge.

:::caution
Eyrie en est à ses versions 0.x : son API peut changer entre deux versions mineures. Lisez le changelog avant de mettre à jour.
:::

## Prérequis

- PHP 8.4.28 ou supérieur sur la branche 8.4, 8.5.13 ou supérieur sur la branche 8.5, ou PHP 8.6
- PostgreSQL avec l'extension `pdo_pgsql`, [MySQL](guides/mysql.md) 8.4 ou MariaDB 10.11 avec `pdo_mysql`, ou [SQLite](guides/sqlite.md) 3.40 avec `pdo_sqlite`
- L'extension `mbstring`

## Installation

```bash
composer require ostrel-php/eyrie
```

Dans une application Symfony ou Laravel, suivez le guide [Symfony](guides/symfony.md) ou [Laravel](guides/laravel.md) plutôt que de créer l'objet `Database` ci-dessous : le framework le crée pour vous.

## Mapper une entité

Une entité est une classe portant l'attribut `#[Entity]`. Chaque propriété non statique est mappée sur une colonne nommée en snake case : `createdAt` est lue depuis `created_at`.

```php
use Eyrie\Mapping\Column;
use Eyrie\Mapping\Entity;

#[Entity(table: 'users')]
final class User
{
    public function __construct(
        public readonly int $id,
        public string $email,
        public int $age,
        public UserStatus $status,
        public ?string $nickname,
        #[Column(name: 'registered_at')]
        public \DateTimeImmutable $createdAt,
    ) {}
}
```

- Sans `table`, le nom de la table est le nom de la classe en snake case.
- `#[Column(name: ...)]` définit le nom d'une colonne qui ne suit pas la convention.
- Types pris en charge : `int`, `float`, `bool`, `string`, `DateTimeImmutable` et les backed enums. Un type nullable correspond à une colonne nullable.

Les entités sont créées sans appeler leur constructeur : les propriétés readonly et privées sont donc prises en charge.

## Créer l'objet base de données

`Database` prend une connexion PDO et un répertoire de cache, où sont stockées les requêtes traduites :

```php
use Eyrie\Database;

$db = new Database(
    new \PDO('pgsql:host=localhost;dbname=app', 'app', 'secret'),
    __DIR__ . '/var/cache/eyrie',
);
```

`Database` ne conserve aucun état lié à une requête : créez-le une seule fois, y compris en mode worker.

## Créer la table

Si la table n'existe pas encore, Eyrie l'écrit sous la forme d'une migration SQL, à partir de l'entité :

```bash
composer require symfony/console
vendor/bin/eyrie migrations:generate create_users
vendor/bin/eyrie migrations:run
```

Le guide [Migrations](guides/migrations.md) montre le fichier `eyrie.php` que lisent ces commandes, et comment adopter une base de données existante.

## Une première requête

```php
$adults = $db->from(User::class)
    ->where(fn(User $u) => $u->age >= 18)
    ->orderBy(fn(User $u) => $u->email)
    ->toList();
```

`toList()` retourne des objets `User`. La closure n'est jamais appelée : Eyrie lit son code et le traduit en SQL.

Pour voir le SQL généré sans l'exécuter, appelez `toSql()` :

```php
[$sql, $parameters] = $db->from(User::class)
    ->where(fn(User $u) => $u->age >= $min)
    ->toSql();
// SELECT t0."id", ... FROM "users" t0 WHERE (t0."age" >= ?)   [18]
```

## Étapes suivantes

- [Écrire des requêtes](guides/queries.md) : filtres, tri, pagination et projections.
- [Relations](guides/relations.md) : mapper, parcourir et charger les relations.
- [Écrire des données](guides/writes.md) : insérer, mettre à jour, supprimer et transactions.
- [Migrations](guides/migrations.md) : créer et modifier les tables à partir des entités.
- [Symfony](guides/symfony.md), [Laravel](guides/laravel.md) et [Ostrel](guides/ostrel.md) : utiliser Eyrie dans votre framework.
- [Règles de traduction](guides/translation.md) : ce qu'on peut écrire dans une closure.
- [Cache et runtimes](guides/runtimes.md) : php-fpm, FrankenPHP et le mode worker.
