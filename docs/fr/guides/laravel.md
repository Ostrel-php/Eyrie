---
title: Laravel
description: Utiliser Eyrie dans une application Laravel, y compris avec Octane, avec le préchauffage du cache dans php artisan optimize.
source_blob: 88591249c855
---

Eyrie fournit un service provider pour Laravel 13. Laravel le découvre à l'installation du paquet.

## Configuration

Eyrie utilise la connexion à la base de données de `config/database.php`, qui doit être une connexion `pgsql`, [`mysql`](mysql.md), `mariadb` ou [`sqlite`](sqlite.md) : celle par défaut, ou celle nommée par `EYRIE_CONNECTION`. `EYRIE_DATABASE_URL` définit à la place une URL.

Pour modifier les autres réglages, publiez la configuration :

```bash
php artisan vendor:publish --tag=eyrie-config
```

```php
// config/eyrie.php
return [
    'url' => env('EYRIE_DATABASE_URL'),
    'connection' => env('EYRIE_CONNECTION'),
    'persistent' => env('EYRIE_PERSISTENT', false),        // keeps the connection on php-fpm
    'paths' => [app_path()],                              // where the warm-up searches the queries
    'cache_path' => storage_path('framework/cache/eyrie'), // translated queries
    'migrations' => database_path('eyrie'),
    'ignored_tables' => ['telescope_*'],
    'ignored_columns' => ['users.legacy_code'],
    'functions' => database_path('functions'),
    'ignored_functions' => [],
];
```

## Utiliser la base de données

Injectez `Eyrie\Database`, ou résolvez-le avec `app(Eyrie\Database::class)` :

```php
use Eyrie\Database;

final class UserController
{
    public function index(Database $db): array
    {
        return $db->from(User::class)->where(fn(User $u) => $u->age >= 18)->select(fn(User $u) => ['email' => $u->email])->toList();
    }
}
```

`Database` est un singleton qui ne conserve aucun état lié à une requête : il peut être utilisé sans risque avec Octane.

## Filtrer selon l'utilisateur courant

Le [tenant](queries.md#soft-delete-et-tenants) et les [filtres](queries.md#filtres-pour-toutes-les-requêtes) dépendent de la requête HTTP : construisez la base de données de la requête HTTP quand vous en avez besoin, à partir de l'utilisateur courant, au lieu de la stocker dans un singleton.

```php
use Eyrie\Database;
use Illuminate\Support\Facades\Auth;

final readonly class TenantDatabase
{
    public function __construct(private Database $db)
    {
    }

    public function get(): Database
    {
        $user = Auth::user() ?? throw new \LogicException('No user is logged in');

        return $this->db->forTenant($user->tenant);
    }
}
```

Chaque appel retourne une nouvelle copie, qui partage la connexion : rien ne passe d'une requête HTTP à la suivante avec Octane.

## Cache

- Avec `APP_DEBUG=true`, une requête est traduite à nouveau quand son fichier change. Sinon, le cache est considéré comme fiable.
- `php artisan eyrie:warm` traduit toutes les requêtes de `paths`, et liste celles qui ne peuvent pas être traduites, avec leur fichier et leur ligne. La commande échoue dès qu'elle en trouve une : lancez-la en CI.
- `php artisan optimize` lance `eyrie:warm`, et `php artisan optimize:clear` lance `eyrie:clear`, qui supprime les requêtes traduites.

## Migrations

`eyrie:migrations:generate`, `eyrie:migrations:run`, `eyrie:migrations:status` et `eyrie:schema:check` gèrent les tables des entités : voir [Migrations](migrations.md).
