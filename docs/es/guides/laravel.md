---
title: Laravel
description: Usa Eyrie en una aplicación Laravel, incluido Octane, con el precalentamiento de la caché en php artisan optimize.
source_blob: 12145fe61314
---

Eyrie incluye un service provider para Laravel 13.

## Instalación

```bash
composer require ostrel-php/eyrie
```

Laravel descubre el service provider, `Eyrie\Bridge\Laravel\EyrieServiceProvider`, a través de la entrada `extra.laravel.providers` del `composer.json` de Eyrie: no hay nada que registrar. Si tu aplicación desactiva el descubrimiento de paquetes, añade el provider a `bootstrap/providers.php`.

## Configuración

Eyrie usa una conexión de base de datos de `config/database.php`, que debe ser una conexión `pgsql`, [`mysql`](mysql.md), `mariadb` o [`sqlite`](sqlite.md). Se elige en este orden:

1. `EYRIE_DATABASE_URL`, una URL como `postgresql://app:secret@localhost:5432/app`, cuando está definida.
2. Si no, la conexión nombrada por `EYRIE_CONNECTION`, o la conexión por defecto de Laravel. Cuando esta conexión tiene una `url`, se usa la URL.
3. Si no, su `driver`, `host`, `port`, `database`, `username` y `password`. Sus demás claves, como `charset` u `options`, no se leen.

Una URL acepta los esquemas `postgresql://`, `mysql://`, `mariadb://` y `sqlite://`. Su query string se ignora, salvo para la detección de MariaDB por `serverVersion`: `?sslmode=require` no tiene ningún efecto. Consulta [URLs de conexión](configuration.md#urls-de-conexión).

Para cambiar los demás ajustes, publica la configuración:

```bash
php artisan vendor:publish --tag=eyrie-config
```

```php
// config/eyrie.php
return [
    'url' => env('EYRIE_DATABASE_URL'),
    'connection' => env('EYRIE_CONNECTION'),
    'persistent' => env('EYRIE_PERSISTENT', false),        // keeps the connection of each php-fpm process
    'paths' => [app_path()],                              // the entities, and the queries to warm up
    'cache_path' => storage_path('framework/cache/eyrie'), // translated queries
    'migrations' => database_path('eyrie'),               // directory of the SQL migrations
    'ignored_tables' => ['telescope_*'],                  // default: []
    'ignored_columns' => ['users.legacy_code'],           // default: []
    'functions' => database_path('functions'),            // functions and procedures, one .sql file each
    'ignored_functions' => [],
];
```

- **`paths`** es donde `eyrie:warm` busca las consultas, y también donde las migraciones y `eyrie:schema:check` encuentran las entidades. Una entidad fuera de estas rutas es invisible para las migraciones: su tabla nunca se crea.
- **`EYRIE_PERSISTENT=true`** en `.env` activa las conexiones persistentes: Laravel lee `true` y `false` como booleanos. Consulta [Conexiones persistentes](runtimes.md#conexiones-persistentes).
- **`APP_DEBUG`** decide si una consulta se vuelve a traducir cuando cambia su archivo: consulta [Caché](#caché).

La [referencia de configuración](configuration.md#service-provider-de-laravel) da el tipo y el valor por defecto de cada clave.

## Usar la base de datos

Inyecta `Eyrie\Database`, o resuélvelo con `app(Eyrie\Database::class)`:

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

`Database` es un singleton que no guarda ningún estado ligado a una petición: es seguro con Octane.

En `php artisan tinker`, una consulta lanza `Eyrie\Exception\UntranslatableExpression`: Eyrie lee las closures desde su archivo, y las de tinker no tienen, porque vienen de `eval()`. Llama en su lugar a un método de una clase de la aplicación, como `app(UserRepository::class)->adults()`.

## Filtrar por el usuario actual

El [tenant](soft-delete-and-tenants.md#tenants) y los [filtros](queries.md#filtros-para-todas-las-consultas) dependen de la petición: construye la base de datos de la petición cuando se necesite, a partir del usuario actual, en lugar de guardarla en un singleton.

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
        if (!$user instanceof User) { // Auth::user() returns an Authenticatable, or null when nobody is logged in
            throw new \LogicException('No user of the application is logged in');
        }

        return $this->db->forTenant($user->tenant);
    }
}
```

Cada llamada devuelve una nueva copia, que comparte la conexión: con Octane no pasa nada de una petición a la siguiente.

## Caché

- Con `APP_DEBUG=true`, una consulta se vuelve a traducir cuando cambia su archivo. Si no, se confía en la caché.
- `php artisan eyrie:warm` traduce cada consulta de `paths` en `cache_path`, y enumera las que no se pueden traducir, con su archivo y su línea. Termina con un código distinto de cero cuando encuentra una: ejecútalo en la CI y en el despliegue.
- `php artisan optimize` ejecuta `eyrie:warm`, y `php artisan optimize:clear` ejecuta `eyrie:clear`, que elimina las consultas traducidas. `optimize` puede mostrar el precalentamiento como terminado aunque una consulta no se pueda traducir: en CI y en los scripts de despliegue, ejecuta `php artisan eyrie:warm` solo, que sí falla.
- Laravel no tiene `eyrie:lint`: `eyrie:warm` también comprueba las consultas. La [referencia de configuración](configuration.md#comandos) relaciona los comandos de cada integración.

El service provider no define ningún [`QueryLogger`](../api/extension.md#querylogger).

## Migraciones

`eyrie:migrations:generate`, `eyrie:migrations:run`, `eyrie:migrations:status` y `eyrie:schema:check` gestionan las tablas de las entidades: consulta [Migraciones](migrations.md). Son independientes de las migraciones de Laravel, `php artisan migrate`, y guardan sus archivos en `database/eyrie` por defecto.

El service provider también registra `Eyrie\Schema\Migrations` como singleton, construido a partir de la configuración: resuélvelo para ejecutar las migraciones desde PHP, con `app(Eyrie\Schema\Migrations::class)->run()`.
