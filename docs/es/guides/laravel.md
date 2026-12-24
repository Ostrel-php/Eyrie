---
title: Laravel
description: Usa Eyrie en una aplicación Laravel, incluido Octane, con el precalentamiento de la caché en php artisan optimize.
source_blob: 88591249c855
---

Eyrie incluye un service provider para Laravel 13. Laravel lo descubre al instalar el paquete.

## Configuración

Eyrie usa la conexión a la base de datos de `config/database.php`, que debe ser una conexión `pgsql`, [`mysql`](mysql.md), `mariadb` o [`sqlite`](sqlite.md): la conexión por defecto, o la indicada por `EYRIE_CONNECTION`. `EYRIE_DATABASE_URL` define en su lugar una URL.

Para cambiar los demás ajustes, publica la configuración:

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

## Usar la base de datos

Inyecta `Eyrie\Database`, u obtenlo con `app(Eyrie\Database::class)`:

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

`Database` es un singleton que no guarda ningún estado ligado a una petición: se puede usar sin riesgo con Octane.

## Filtrar por el usuario actual

El [tenant](queries.md#soft-delete-y-tenants) y los [filtros](queries.md#filtros-para-todas-las-consultas) dependen de la petición: construye la base de datos de la petición cuando la necesites, a partir del usuario actual, en lugar de guardarla en un singleton.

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

Cada llamada devuelve una copia nueva, que comparte la conexión: nada pasa de una petición a la siguiente con Octane.

## Caché

- Con `APP_DEBUG=true`, una consulta se vuelve a traducir cuando su archivo cambia. En los demás casos se confía en la caché.
- `php artisan eyrie:warm` traduce todas las consultas de `paths` y enumera las que no se pueden traducir, con su archivo y su línea. Falla cuando encuentra alguna: ejecútalo en la CI.
- `php artisan optimize` ejecuta `eyrie:warm`, y `php artisan optimize:clear` ejecuta `eyrie:clear`, que elimina las consultas traducidas.

## Migraciones

`eyrie:migrations:generate`, `eyrie:migrations:run`, `eyrie:migrations:status` y `eyrie:schema:check` gestionan las tablas de las entidades: véase [Migraciones](migrations.md).
