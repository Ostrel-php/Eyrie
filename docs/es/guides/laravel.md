---
title: Laravel
description: Usa Eyrie en una aplicación Laravel, incluido Octane, con el precalentamiento de la caché en php artisan optimize.
source_blob: 1bd3cb49b14e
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
    'documents' => env('EYRIE_DOCUMENTS_URL'),             // MongoDB: consulta Documentos de MongoDB más abajo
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
        $user = Auth::user(); // null cuando nadie ha iniciado sesión

        return $user instanceof User ? $this->db->forTenant($user->tenant) : $this->db;
    }
}
```

`User` es la clase del `model` de `config/auth.php`, aquí una entidad del [driver `eyrie`](#autenticación), que carga su relación marcada con `#[Tenant]`. Sin usuario, es la base de datos sin tenant: las páginas públicas funcionan, y una consulta sobre una entidad con `#[Tenant]` lanza una excepción, sin devolver nunca las filas de todos los tenants.

Cada llamada devuelve una nueva copia, que comparte la conexión: con Octane no pasa nada de una petición a la siguiente.

## Entidades en las rutas

Laravel resuelve por sí mismo los modelos Eloquent de una ruta, no las entidades. Indícale cómo encontrar una:

```php
// app/Providers/AppServiceProvider.php, en boot()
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

Para una entidad con un [`#[Tenant]`](soft-delete-and-tenants.md#tenants), usa la base de datos de la petición: `app(TenantDatabase::class)->get()`.

## Validación

Las reglas `Unique` y `Exists` de Eyrie leen una propiedad de una entidad, con los mensajes de las reglas `unique` y `exists` de Laravel:

```php
use Eyrie\Bridge\Laravel\Rules\Exists;
use Eyrie\Bridge\Laravel\Rules\Unique;

$request->validate([
    'email' => ['required', 'email', new Unique(User::class, 'email')],
    'category' => ['required', new Exists(Category::class, 'id')],
]);
```

- `ignore:` da la entidad que se está actualizando, que puede conservar su valor: `new Unique(User::class, 'email', ignore: $user)`.
- `Unique` lee las mismas filas que la clave única de la base de datos: las que un filtro oculta, y las borradas con un [`#[SoftDelete]`](soft-delete-and-tenants.md#soft-delete), salvo que el `#[Unique]` las excluya, con `where: 'deleted_at IS NULL'`.
- Un valor que la propiedad no puede contener, como `abc` para un `int`, no existe en ninguna parte: `Exists` lo rechaza, y `Unique` lo deja a las demás reglas.
- `db:` da la base de datos de la petición, para un tenant o unos [filtros](queries.md#filtros-para-todas-las-consultas): `new Unique(User::class, 'email', db: $tenantDatabase->get())`. El valor es entonces único en ese tenant, o en todos los tenants con `$db->allTenants()`.
- Conserva el [`#[Unique]`](migrations.md#describir-las-tablas) de la base de datos: dos peticiones pueden ejecutar la regla al mismo tiempo, antes de que ninguna escriba.

## Autenticación

El driver `eyrie` carga los usuarios desde una entidad:

```php
// config/auth.php
'providers' => [
    'users' => [
        'driver' => 'eyrie',
        'model' => App\Entities\User::class,
    ],
],
```

La entidad implementa `Illuminate\Contracts\Auth\Authenticatable`. Sus nombres son los de las propiedades, y `getAuthIdentifier()` devuelve el valor de la que nombra `getAuthIdentifierName()`:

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

`Auth::attempt(['email' => $email, 'password' => $password])` encuentra al usuario por las propiedades indicadas, aparte de la contraseña. El token de «recuérdame», y una contraseña cuyo hash se recalcula cuando cambia la configuración, se escriben solos, en su columna. Una contraseña `readonly` conserva su hash anterior: declárala `private(set)`. El usuario se carga con la relación marcada con `#[Tenant]`, y ninguna otra.

El proveedor lee los usuarios de **todos los tenants**, ya que el tenant suele venir del usuario. La dirección debe ser entonces única entre todos ellos: dos usuarios encontrados lanzan una `Eyrie\Exception\LogicException`.

## Caché

- Con `APP_DEBUG=true`, una consulta se vuelve a traducir cuando cambia su archivo. Si no, se confía en la caché.
- `php artisan eyrie:warm` traduce cada consulta de `paths` en `cache_path`, y enumera las que no se pueden traducir, con su archivo y su línea. Termina con un código distinto de cero cuando encuentra una: ejecútalo en la CI y en el despliegue.
- `php artisan optimize` ejecuta `eyrie:warm`, y `php artisan optimize:clear` ejecuta `eyrie:clear`, que elimina las consultas traducidas. `optimize` puede mostrar el precalentamiento como terminado aunque una consulta no se pueda traducir: en CI y en los scripts de despliegue, ejecuta `php artisan eyrie:warm` solo, que sí falla.
- Laravel no tiene `eyrie:lint`: `eyrie:warm` también comprueba las consultas. La [referencia de configuración](configuration.md#comandos) relaciona los comandos de cada integración.

El service provider no define ningún [`QueryLogger`](../api/extension.md#querylogger).

## Migraciones

`eyrie:migrations:generate`, `eyrie:migrations:run`, `eyrie:migrations:status` y `eyrie:schema:check` gestionan las tablas de las entidades: consulta [Migraciones](migrations.md). Son independientes de las migraciones de Laravel, `php artisan migrate`, y guardan sus archivos en `database/eyrie` por defecto.

El service provider también registra `Eyrie\Schema\Migrations` como singleton, construido a partir de la configuración: resuélvelo para ejecutar las migraciones desde PHP, con `app(Eyrie\Schema\Migrations::class)->run()`.

## Documentos de MongoDB

El [mapper de documentos](documents.md), todavía experimental, tiene su propia conexión. Su URL nombra la base de datos:

```bash
# .env
EYRIE_DOCUMENTS_URL="mongodb://user:password@mongodb:27017/shop?replicaSet=rs0"
```

Inyecta `Eyrie\Document\DocumentStore` donde lo necesites: un singleton, como `Database`.

- El driver `eyrie` de `config/auth.php` y las reglas `Unique` y `Exists` leen el atributo de la clase, `#[Entity]` o `#[Document]`, para elegir la base de datos. Su `db:` acepta un `DocumentStore`, como el de un tenant.
- `eyrie:warm` incluye las consultas sobre los documentos.
- `eyrie:indexes:check` y `eyrie:indexes:create` reemplazan a las migraciones: consulta [Índices](documents.md#índices).

El usuario y la contraseña de la URL son los de la base de datos que nombra. Cuando están definidos en `admin`, como en la imagen Docker de MongoDB, añade `authSource=admin` a sus opciones.
