---
title: Laravel
description: Utiliser Eyrie dans une application Laravel, y compris avec Octane, avec le préchauffage du cache dans php artisan optimize.
source_blob: 1bd3cb49b14e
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
    'documents' => env('EYRIE_DOCUMENTS_URL'),             // MongoDB : voir Documents MongoDB plus bas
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
use App\Entities\User;
use Eyrie\Database;
use Illuminate\Support\Facades\Auth;

final readonly class TenantDatabase
{
    public function __construct(private Database $db)
    {
    }

    public function get(): Database
    {
        $user = Auth::user(); // null quand personne n'est connecté

        return $user instanceof User ? $this->db->forTenant($user->tenant) : $this->db;
    }
}
```

`User` est la classe du `model` de `config/auth.php`, ici une entité du [driver `eyrie`](#authentification), qui charge sa relation marquée par `#[Tenant]`. Sans utilisateur, c'est la base de données sans tenant : les pages publiques fonctionnent, et une requête sur une entité portant un `#[Tenant]` lève une exception, sans jamais retourner les lignes de tous les tenants.

Chaque appel retourne une nouvelle copie, qui partage la connexion : rien ne passe d'une requête HTTP à la suivante avec Octane.

## Les entités dans les routes

Laravel résout de lui-même les modèles Eloquent d'une route, pas les entités. Indiquez-lui comment en trouver une :

```php
// app/Providers/AppServiceProvider.php, dans boot()
use App\Entities\Post;
use Eyrie\Database;
use Illuminate\Support\Facades\Route;

Route::bind('post', fn(string $id) => app(Database::class)
    ->from(Post::class)
    ->where(fn(Post $p) => $p->id === (int) $id)
    ->first() ?? abort(404));
```

```php
// routes/web.php
Route::get('/posts/{post}', fn(Post $post) => $post->title);
```

Pour une entité portant un [`#[Tenant]`](soft-delete-and-tenants.md#tenants), utilisez la base de données de la requête : `app(TenantDatabase::class)->get()`.

## Validation

Les règles `Unique` et `Exists` d'Eyrie lisent une propriété d'une entité, avec les messages des règles `unique` et `exists` de Laravel :

```php
use Eyrie\Bridge\Laravel\Rules\Exists;
use Eyrie\Bridge\Laravel\Rules\Unique;

$request->validate([
    'email' => ['required', 'email', new Unique(User::class, 'email')],
    'category' => ['required', new Exists(Category::class, 'id')],
]);
```

- `ignore:` donne l'entité en cours de modification, qui peut garder sa valeur : `new Unique(User::class, 'email', ignore: $user)`.
- `Unique` lit les mêmes lignes que la clé unique de la base de données : celles qu'un filtre masque, et celles supprimées avec un [`#[SoftDelete]`](soft-delete-and-tenants.md#soft-delete), sauf si le `#[Unique]` les écarte, avec `where: 'deleted_at IS NULL'`.
- Une valeur que la propriété ne peut pas contenir, comme `abc` pour un `int`, n'existe nulle part : `Exists` la refuse, et `Unique` la laisse aux autres règles.
- `db:` donne la base de données de la requête, pour un tenant ou des [filtres](queries.md#filtres-pour-toutes-les-requêtes) : `new Unique(User::class, 'email', db: $tenantDatabase->get())`. La valeur est alors unique dans ce tenant, ou dans tous les tenants avec `$db->allTenants()`.
- Gardez le [`#[Unique]`](migrations.md#décrire-les-tables) de la base de données : deux requêtes peuvent exécuter la règle en même temps, avant que l'une ou l'autre n'écrive.

## Authentification

Le driver `eyrie` charge les utilisateurs depuis une entité :

```php
// config/auth.php
'providers' => [
    'users' => [
        'driver' => 'eyrie',
        'model' => App\Entities\User::class,
    ],
],
```

L'entité implémente `Illuminate\Contracts\Auth\Authenticatable`. Ses noms sont ceux des propriétés, et `getAuthIdentifier()` retourne la valeur de celle que nomme `getAuthIdentifierName()` :

```php
use Eyrie\Mapping\Entity;
use Eyrie\Mapping\Unique;
use Illuminate\Contracts\Auth\Authenticatable;

#[Entity(table: 'users')]
final class User implements Authenticatable
{
    public private(set) int $id;

    public ?string $rememberToken = null;

    public function __construct(#[Unique] public string $email, public string $password)
    {
    }

    public function getAuthIdentifierName(): string { return 'id'; }
    public function getAuthIdentifier(): int { return $this->id; }
    public function getAuthPasswordName(): string { return 'password'; }
    public function getAuthPassword(): string { return $this->password; }
    public function getRememberTokenName(): string { return 'rememberToken'; }
    public function getRememberToken(): ?string { return $this->rememberToken; }
    public function setRememberToken($value): void { $this->rememberToken = $value; }
}
```

`Auth::attempt(['email' => $email, 'password' => $password])` trouve l'utilisateur par les propriétés données, à part le mot de passe. Le jeton « se souvenir de moi », et un mot de passe haché de nouveau quand la configuration change, sont écrits seuls, dans leur colonne. Un mot de passe `readonly` garde son hash précédent : déclarez-le `private(set)`. L'utilisateur est chargé avec la relation marquée par `#[Tenant]`, et aucune autre.

Le fournisseur lit les utilisateurs de **tous les tenants**, car le tenant vient en général de l'utilisateur. L'adresse doit alors être unique parmi eux tous : deux utilisateurs trouvés lèvent une `Eyrie\Exception\LogicException`.

## Cache

- Avec `APP_DEBUG=true`, une requête est traduite de nouveau lorsque son fichier change. Sinon, le cache est considéré comme fiable.
- `php artisan eyrie:warm` traduit chaque requête de `paths` dans `cache_path`, et liste celles qui ne peuvent pas être traduites, avec leur fichier et leur ligne. Il se termine avec un code non nul lorsqu'il en trouve une : exécutez-le en CI et au déploiement.
- `php artisan optimize` exécute `eyrie:warm`, et `php artisan optimize:clear` exécute `eyrie:clear`, qui supprime les requêtes traduites. `optimize` peut afficher le préchauffage comme réussi même quand une requête ne peut pas être traduite : en CI et dans les scripts de déploiement, lancez `php artisan eyrie:warm` seul, qui échoue.
- Laravel n'a pas de `eyrie:lint` : `eyrie:warm` vérifie aussi les requêtes. La [référence de configuration](configuration.md#commandes) fait la correspondance entre les commandes de chaque intégration.

Le service provider ne définit aucun [`QueryLogger`](../api/extension.md#querylogger).

## Migrations

`eyrie:migrations:generate`, `eyrie:migrations:run`, `eyrie:migrations:status` et `eyrie:schema:check` gèrent les tables des entités : voir [Migrations](migrations.md). Elles sont distinctes des migrations de Laravel, `php artisan migrate`, et conservent leurs fichiers dans `database/eyrie` par défaut.

Le service provider enregistre aussi `Eyrie\Schema\Migrations` comme singleton, construit à partir de la configuration : résolvez-le pour exécuter les migrations depuis PHP, avec `app(Eyrie\Schema\Migrations::class)->run()`.

## Documents MongoDB

Le [mapper de documents](documents.md), encore expérimental, a sa propre connexion. Son URL nomme la base de données :

```bash
# .env
EYRIE_DOCUMENTS_URL="mongodb://user:password@mongodb:27017/shop?replicaSet=rs0"
```

Injectez `Eyrie\Document\DocumentStore` là où vous en avez besoin : un singleton, comme `Database`.

- Le driver `eyrie` de `config/auth.php` et les règles `Unique` et `Exists` lisent l'attribut de la classe, `#[Entity]` ou `#[Document]`, pour choisir la base de données. Leur `db:` accepte un `DocumentStore`, comme celui d'un tenant.
- `eyrie:warm` inclut les requêtes sur les documents.
- `eyrie:indexes:check` et `eyrie:indexes:create` remplacent les migrations : voir [Index](documents.md#index).

L'utilisateur et le mot de passe de l'URL sont ceux de la base de données qu'elle nomme. Quand ils sont définis dans `admin`, comme dans l'image Docker de MongoDB, ajoutez `authSource=admin` à ses options.
