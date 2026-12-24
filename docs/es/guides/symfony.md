---
title: Symfony
description: Usa Eyrie en una aplicación Symfony, con el precalentamiento de la caché, un comando de lint y un panel en el profiler.
source_blob: 6d8ec5825c91
---

Eyrie incluye un bundle de Symfony, para Symfony 8.2 y versiones posteriores.

## Instalación

Eyrie tiene su propio repositorio de recetas de [Symfony Flex][flex], ya que las recetas contribuidas de Symfony solo aceptan paquetes con licencia MIT o BSD. Decláralo una vez en el `composer.json` de tu aplicación. Si ya tiene una lista `endpoint`, para Ostrel por ejemplo, añádele la primera dirección:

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

La receta registra el bundle, crea `config/packages/eyrie.yaml` con todas las opciones y muestra en `.env` cómo definir `DATABASE_URL`.

### Sin Flex

Registra el bundle en `config/bundles.php`:

```php
return [
    // ...
    Eyrie\Bridge\Symfony\EyrieBundle::class => ['all' => true],
];
```

### Configuración

Por defecto, Eyrie se conecta a la base de datos PostgreSQL, [MySQL](mysql.md), MariaDB o [SQLite](sqlite.md) de `DATABASE_URL`. Para usar otra, o para cambiar dónde se buscan las consultas:

```yaml
# config/packages/eyrie.yaml
eyrie:
    url: '%env(EYRIE_DATABASE_URL)%'   # default: '%env(DATABASE_URL)%'
    persistent: false                  # true: keeps the connection on php-fpm
    paths: ['%kernel.project_dir%/src'] # where the warm-up searches the queries
    migrations: '%kernel.project_dir%/migrations'
    ignored_tables: ['messenger_*']
    ignored_columns: ['users.legacy_code']
    functions: '%kernel.project_dir%/database'
    ignored_functions: []
```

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

El servicio no guarda ningún estado ligado a una petición: se puede usar sin riesgo en el modo worker de FrankenPHP.

## Filtrar por el usuario actual

El [tenant](queries.md#soft-delete-y-tenants) y los [filtros](queries.md#filtros-para-todas-las-consultas) dependen de la petición: construye la base de datos de la petición cuando la necesites, a partir del usuario actual, en lugar de guardarla en un servicio.

```php
use Eyrie\Database;
use Symfony\Bundle\SecurityBundle\Security;

final readonly class TenantDatabase
{
    public function __construct(private Database $db, private Security $security)
    {
    }

    public function get(): Database
    {
        $user = $this->security->getUser() ?? throw new \LogicException('No user is logged in');

        return $this->db->forTenant($user->tenant);
    }
}
```

Cada llamada devuelve una copia nueva, que comparte la conexión: nada pasa de una petición a la siguiente en modo worker.

## Caché y entornos

- Las consultas traducidas se guardan en `var/cache/<env>/eyrie`.
- En modo debug, una consulta se vuelve a traducir cuando su archivo cambia. En los demás casos se confía en la caché, que se vacía junto con la caché de Symfony.
- `cache:warmup`, que se ejecuta con `cache:clear`, traduce todas las consultas de `paths`: la primera petición no paga su coste.

## Comprobar las consultas

`bin/console eyrie:lint` traduce todas las consultas de `paths` y enumera las que no se pueden traducir, con su archivo y su línea. Falla cuando encuentra alguna: ejecútalo en la CI.

## Profiler

En modo debug, el profiler web muestra un panel de Eyrie: las sentencias de la petición con sus parámetros y su duración, y cuántas closures de consulta se encontraron en memoria, se encontraron en la caché de archivos o se tradujeron.

## Migraciones

`eyrie:migrations:generate`, `eyrie:migrations:run`, `eyrie:migrations:status` y `eyrie:schema:check` gestionan las tablas de las entidades: véase [Migraciones](migrations.md).

[flex]: https://symfony.com/doc/current/setup/flex.html
