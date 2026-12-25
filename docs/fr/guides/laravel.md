---
title: Laravel
description: Utiliser Eyrie dans une application Laravel, y compris avec Octane, avec le préchauffage du cache dans php artisan optimize.
source_blob: 12145fe61314
---

Eyrie fournit un service provider pour Laravel 13.

## Installation

```bash
composer require ostrel-php/eyrie
```

Laravel découvre le service provider, `Eyrie\Bridge\Laravel\EyrieServiceProvider`, grâce à l'entrée `extra.laravel.providers` du `composer.json` d'Eyrie : il n'y a rien à enregistrer. Si votre application désactive la découverte des paquets, ajoutez le provider à `bootstrap/providers.php`.

## Configuration

Eyrie utilise une connexion à la base de données de `config/database.php`, qui doit être une connexion `pgsql`, [`mysql`](mysql.md), `mariadb` ou [`sqlite`](sqlite.md). Elle est choisie dans cet ordre :

1. `EYRIE_DATABASE_URL`, une URL comme `postgresql://app:secret@localhost:5432/app`, lorsqu'elle est définie.
2. Sinon, la connexion nommée par `EYRIE_CONNECTION`, ou la connexion par défaut de Laravel. Lorsque cette connexion a une `url`, l'URL est utilisée.
3. Sinon, ses `driver`, `host`, `port`, `database`, `username` et `password`. Ses autres clés, comme `charset` ou `options`, ne sont pas lues.

Une URL accepte les schémas `postgresql://`, `mysql://`, `mariadb://` et `sqlite://`. Sa query string est ignorée, à part pour la détection de MariaDB par `serverVersion` : `?sslmode=require` n'a aucun effet. Voir [URL de connexion](configuration.md#url-de-connexion).

Pour modifier les autres réglages, publiez la configuration :

```bash
php artisan vendor:publish --tag=eyrie-config
```

```php
// config/eyrie.php
return [
    'url' => env('EYRIE_DATABASE_URL'),
    'connection' => env('EYRIE_CONNECTION'),
    'persistent' => env('EYRIE_PERSISTENT', false),        // conserve la connexion de chaque processus php-fpm
    'paths' => [app_path()],                              // les entités, et les requêtes à préchauffer
    'cache_path' => storage_path('framework/cache/eyrie'), // requêtes traduites
    'migrations' => database_path('eyrie'),               // répertoire des migrations SQL
    'ignored_tables' => ['telescope_*'],                  // par défaut : []
    'ignored_columns' => ['users.legacy_code'],           // par défaut : []
    'functions' => database_path('functions'),            // fonctions et procédures, un fichier .sql chacune
    'ignored_functions' => [],
];
```

- **`paths`** est l'endroit où `eyrie:warm` cherche les requêtes, et aussi celui où les migrations et `eyrie:schema:check` trouvent les entités. Une entité en dehors de ces chemins est invisible pour les migrations : sa table n'est jamais créée.
- **`EYRIE_PERSISTENT=true`** dans `.env` active les connexions persistantes : Laravel lit `true` et `false` comme des booléens. Voir [Connexions persistantes](runtimes.md#connexions-persistantes).
- **`APP_DEBUG`** détermine si une requête est traduite de nouveau lorsque son fichier change : voir [Cache](#cache).

La [référence de configuration](configuration.md#service-provider-laravel) donne le type et la valeur par défaut de chaque clé.

## Utiliser la base de données

Injectez `Eyrie\Database`, ou résolvez-la avec `app(Eyrie\Database::class)` :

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

`Database` est un singleton qui ne conserve aucun état lié à une requête HTTP : il peut être utilisé sans risque avec Octane.

Dans `php artisan tinker`, une requête lève `Eyrie\Exception\UntranslatableExpression` : Eyrie lit les closures depuis leur fichier, et celles de tinker n'en ont pas, puisqu'elles viennent de `eval()`. Appelez plutôt une méthode d'une classe de l'application, comme `app(UserRepository::class)->adults()`.

## Filtrer selon l'utilisateur courant

Le [tenant](soft-delete-and-tenants.md#tenants) et les [filtres](queries.md#filtres-pour-toutes-les-requêtes) dépendent de la requête HTTP : construisez la base de données de la requête lorsqu'elle est nécessaire, à partir de l'utilisateur courant, au lieu de la stocker dans un singleton.

```php
use App\Models\User;
use Eyrie\Database;
use Illuminate\Support\Facades\Auth;

final readonly class TenantDatabase
{
    public function __construct(private Database $db)
    {
    }

    public function get(): Database
    {
        $user = Auth::user();
        if (!$user instanceof User) { // Auth::user() retourne un Authenticatable, ou null lorsque personne n'est connecté
            throw new \LogicException('No user of the application is logged in');
        }

        return $this->db->forTenant($user->tenant);
    }
}
```

Chaque appel retourne une nouvelle copie, qui partage la connexion : rien ne passe d'une requête HTTP à la suivante avec Octane.

## Cache

- Avec `APP_DEBUG=true`, une requête est traduite de nouveau lorsque son fichier change. Sinon, le cache est considéré comme fiable.
- `php artisan eyrie:warm` traduit chaque requête de `paths` dans `cache_path`, et liste celles qui ne peuvent pas être traduites, avec leur fichier et leur ligne. Il se termine avec un code non nul lorsqu'il en trouve une : exécutez-le en CI et au déploiement.
- `php artisan optimize` exécute `eyrie:warm`, et `php artisan optimize:clear` exécute `eyrie:clear`, qui supprime les requêtes traduites. `optimize` peut afficher le préchauffage comme réussi même quand une requête ne peut pas être traduite : en CI et dans les scripts de déploiement, lancez `php artisan eyrie:warm` seul, qui échoue.
- Laravel n'a pas de `eyrie:lint` : `eyrie:warm` vérifie aussi les requêtes. La [référence de configuration](configuration.md#commandes) fait la correspondance entre les commandes de chaque intégration.

Le service provider ne définit aucun [`QueryLogger`](../api/extension.md#querylogger).

## Migrations

`eyrie:migrations:generate`, `eyrie:migrations:run`, `eyrie:migrations:status` et `eyrie:schema:check` gèrent les tables des entités : voir [Migrations](migrations.md). Elles sont distinctes des migrations de Laravel, `php artisan migrate`, et conservent leurs fichiers dans `database/eyrie` par défaut.

Le service provider enregistre aussi `Eyrie\Schema\Migrations` comme singleton, construit à partir de la configuration : résolvez-le pour exécuter les migrations depuis PHP, avec `app(Eyrie\Schema\Migrations::class)->run()`.
