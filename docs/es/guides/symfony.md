---
title: Symfony
description: Usa Eyrie en una aplicación Symfony, con el precalentamiento de la caché, un comando de lint y un panel del profiler.
source_blob: db2b1f348256
---

Eyrie incluye un bundle de Symfony, para Symfony 8.2 y posterior.

## Instalación

Eyrie tiene su propio repositorio de recetas de [Symfony Flex][flex], ya que las recetas contrib de Symfony solo aceptan paquetes con licencia MIT o BSD. Decláralo una vez en el `composer.json` de tu aplicación. Si ya tiene una lista `endpoint`, para Ostrel por ejemplo, añádele la primera dirección:

```json
{
    "extra": {
        "symfony": {
            "endpoint": [
                "https://api.github.com/repos/Ostrel-php/eyrie-recipes/contents/index.json",
                "flex://defaults"
            ]
        }
    }
}
```

Después instala Eyrie:

```bash
composer require ostrel-php/eyrie
```

La receta registra el bundle, crea `config/packages/eyrie.yaml` con todas las opciones, y muestra en `.env` cómo definir `DATABASE_URL`.

### Sin Flex

Registra el bundle en `config/bundles.php`:

```php
return [
    // ...
    Eyrie\Bridge\Symfony\EyrieBundle::class => ['all' => true],
];
```

### Configuración

Por defecto, Eyrie se conecta a la base de datos PostgreSQL, [MySQL](mysql.md), MariaDB o [SQLite](sqlite.md) de `DATABASE_URL`. Todas las claves son opcionales; los valores de abajo son los valores por defecto, salvo los ejemplos de `url`, `ignored_tables` e `ignored_columns`:

```yaml
# config/packages/eyrie.yaml
eyrie:
    url: '%env(EYRIE_DATABASE_URL)%'             # default: '%env(resolve:DATABASE_URL)%'
    persistent: false                            # true: keeps the connection of each php-fpm process
    paths: ['%kernel.project_dir%/src']          # the entities, and the queries to warm up and lint
    migrations: '%kernel.project_dir%/migrations' # directory of the SQL migrations
    ignored_tables: ['messenger_*']              # default: []
    ignored_columns: ['users.legacy_code']       # default: []
    functions: '%kernel.project_dir%/database'   # functions and procedures, one .sql file each
    ignored_functions: []
```

- **`paths`** es donde el precalentamiento de la caché y `eyrie:lint` buscan las consultas, y también donde las migraciones y `eyrie:schema:check` encuentran las entidades. Una entidad fuera de estas rutas es invisible para las migraciones: su tabla nunca se crea.
- **`url`** acepta URLs `postgresql://`, `mysql://`, `mariadb://` y `sqlite://`. Su query string se ignora, salvo para la detección de MariaDB por `serverVersion`: opciones como `?sslmode=require` o `?charset=utf8` de una `DATABASE_URL` de Doctrine no tienen ningún efecto. Consulta [URLs de conexión](configuration.md#urls-de-conexión).

`bin/console config:dump-reference eyrie` imprime cada clave con su descripción. La [referencia de configuración](configuration.md#bundle-de-symfony) da sus tipos y valores por defecto.

## Usar la base de datos

Inyecta `Eyrie\Database` donde lo necesites:

```php
use Eyrie\Database;

final readonly class UserRepository
{
    public function __construct(private Database $db)
    {
    }

    /** @return list<User> */
    public function adults(): array
    {
        return $this->db->from(User::class)->where(fn(User $u) => $u->age >= 18)->toList();
    }
}
```

El servicio no guarda ningún estado ligado a una petición: es seguro en el modo worker de FrankenPHP.

## Filtrar por el usuario actual

El [tenant](soft-delete-and-tenants.md#tenants) y los [filtros](queries.md#filtros-para-todas-las-consultas) dependen de la petición: construye la base de datos de la petición cuando se necesite, a partir del usuario actual, en lugar de guardarla en un servicio.

```php
use Eyrie\Database;
use App\Entity\User;
use Symfony\Bundle\SecurityBundle\Security;

final readonly class TenantDatabase
{
    public function __construct(private Database $db, private Security $security)
    {
    }

    public function get(): Database
    {
        $user = $this->security->getUser();
        if (!$user instanceof User) { // getUser() returns a UserInterface, or null when nobody is logged in
            throw new \LogicException('No user of the application is logged in');
        }

        return $this->db->forTenant($user->tenant);
    }
}
```

`forTenant()` lanza `Eyrie\Exception\InvalidArgumentException` cuando el objeto no es ni una entidad ni un valor almacenado como entero o como texto, como un `Uuid` o un backed enum. Cada llamada devuelve una nueva copia, que comparte la conexión: en modo worker no pasa nada de una petición a la siguiente.

## Caché y entornos

- Las consultas traducidas se almacenan en `var/cache/<env>/eyrie`.
- `autoReload` sigue a `kernel.debug`. En modo debug, una consulta se vuelve a traducir cuando cambia su archivo. Si no, se confía en la caché, que se vacía con la caché de Symfony (`cache:clear`).
- `cache:warmup`, que ejecuta `cache:clear`, traduce cada consulta de `paths`: la primera petición no lo paga. Una consulta que no se puede traducir se omite sin hacer fallar el precalentamiento: `eyrie:lint` la señala.
- El precalentamiento no abre la conexión: se ejecuta al construir la imagen de un contenedor, sin base de datos.

## Comprobar las consultas

`bin/console eyrie:lint` traduce cada consulta de `paths` y enumera las que no se pueden traducir, con su archivo y su línea. No escribe nada en la caché, y termina con un código distinto de cero cuando encuentra una: ejecútalo en la CI.

## Profiler

En modo debug, el web profiler muestra un panel de Eyrie: las sentencias de la petición con sus parámetros y su tiempo, y cuántas closures de consulta se han encontrado en memoria, encontrado en la caché de archivos, o traducido. Fuera del modo debug, no se registra ninguna sentencia.

El bundle no tiene ninguna opción para tu propio [`QueryLogger`](../api/extension.md#querylogger).

## Migraciones

`eyrie:migrations:generate`, `eyrie:migrations:run`, `eyrie:migrations:status` y `eyrie:schema:check` gestionan las tablas de las entidades: consulta [Migraciones](migrations.md).

El bundle también registra `Eyrie\Schema\Migrations` como servicio, construido a partir de la configuración anterior. Inyéctalo para ejecutar las migraciones desde PHP, en un script de despliegue o una prueba:

```php
use Eyrie\Schema\Migrations;

final readonly class Deployer
{
    public function __construct(private Migrations $migrations)
    {
    }

    /** @return list<string> the migrations that were run */
    public function migrate(): array
    {
        return $this->migrations->run();
    }
}
```

El servicio `Database` también está disponible como el servicio público `eyrie`, un alias de `Eyrie\Database`.

[flex]: https://symfony.com/doc/current/setup/flex.html
