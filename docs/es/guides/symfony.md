---
title: Symfony
description: Usa Eyrie en una aplicación Symfony, con el precalentamiento de la caché, un comando de lint y un panel en el profiler.
source_blob: 927135168b9b
---

Eyrie incluye un bundle de Symfony, para Symfony 8.2 y versiones posteriores.

## Instalación

Registra el bundle en `config/bundles.php`:

```php
return [
    // ...
    Eyrie\Bridge\Symfony\EyrieBundle::class => ['all' => true],
];
```

Por defecto, Eyrie se conecta a la base de datos PostgreSQL de `DATABASE_URL`. Para usar otra, o para cambiar dónde se buscan las consultas:

```yaml
# config/packages/eyrie.yaml
eyrie:
    url: '%env(EYRIE_DATABASE_URL)%'   # default: '%env(DATABASE_URL)%'
    paths: ['%kernel.project_dir%/src'] # where the warm-up searches the queries
    migrations: '%kernel.project_dir%/migrations'
    ignored_tables: ['messenger_*']
    ignored_columns: ['users.legacy_code']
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
