---
title: Referencia de configuración
description: "Cada ajuste de Eyrie en un solo lugar: los constructores de Database y Migrations, las claves de Symfony y Laravel, las URLs de conexión y los comandos."
source_blob: f5c02a75bc5f
---

Esta página enumera cada ajuste de Eyrie, con su tipo y su valor por defecto, para las tres formas de usarlo: PHP simple, el bundle de Symfony y el service provider de Laravel. Las guías explican cuándo cambiarlos: [Symfony](symfony.md), [Laravel](laravel.md), [Migraciones](migrations.md), [Caché y runtimes](runtimes.md).

## El objeto Database

`new Database()` envuelve una conexión. El bundle y el service provider lo crean por ti a partir de su configuración.

```php
use Eyrie\Database;

$db = new Database(
    pdo: static fn (): \PDO => \PDO::connect('pgsql:host=localhost;dbname=app', 'app', 'secret'),
    cacheDir: __DIR__.'/var/eyrie',
    autoReload: false,
    logger: null,
    driver: 'pgsql',
);
```

| Parámetro | Tipo | Por defecto | Descripción |
|---|---|---|---|
| `pdo` | `\PDO` o `\Closure(): \PDO` | obligatorio | La conexión, o una closure que la abre. La closure se llama para la primera sentencia, y de nuevo cuando un worker detecta que la conexión se ha perdido: consulta [Caché y runtimes](runtimes.md#modo-worker). Un objeto `\PDO` nunca se reemplaza. |
| `cacheDir` | `string` | obligatorio | Directorio de las closures traducidas, creado si no existe: un archivo PHP por closure, leído por opcache. Vacíalo en cada despliegue. |
| `autoReload` | `bool` | `true` | Vuelve a traducir una closure cuando cambia su archivo fuente. Usa `true` en desarrollo y `false` en producción. |
| `logger` | `?QueryLogger` | `null` | Recibe cada sentencia que ha tenido éxito, con sus parámetros y su duración: consulta [QueryLogger](../api/extension.md#querylogger). |
| `driver` | `?string` | `null` | `pgsql`, `mysql`, `mariadb` o `sqlite`. Necesario con una closure, que se interpreta como `pgsql` sin él. Con un objeto `\PDO`, el driver se lee de la conexión: omítelo. |

El driver decide el dialecto SQL antes de abrir la conexión. Dos errores lanzan una excepción:

- Un `driver` distinto del de un objeto `\PDO` lanza `Eyrie\Exception\InvalidArgumentException` en el constructor.
- Una closure que abre una conexión de un driver distinto del declarado (por ejemplo una conexión MySQL sin `driver: 'mysql'`) lanza `Eyrie\Exception\LogicException` cuando la primera sentencia la abre.

Crear un `Database` con una closure no envía nada a la base de datos: la conexión la abre la primera sentencia. Consulta la [referencia de la API](../api/database.md#constructor).

## El objeto Migrations

`new Migrations()` describe dónde están las entidades y las migraciones. El bundle y el service provider lo construyen a partir de las claves de las secciones siguientes; sin framework, el archivo `eyrie.php` lo devuelve (consulta [Migraciones](migrations.md#sin-framework)).

| Parámetro | Tipo | Por defecto | Clave de Symfony | Clave de Laravel |
|---|---|---|---|---|
| `db` | `Database` | obligatorio | (el servicio `Database`) | (el singleton `Database`) |
| `directory` | `string` | obligatorio | `migrations` | `migrations` |
| `paths` | `list<string>` | obligatorio | `paths` | `paths` |
| `ignoredTables` | `list<string>` | `[]` | `ignored_tables` | `ignored_tables` |
| `ignoredColumns` | `list<string>` | `[]` | `ignored_columns` | `ignored_columns` |
| `functions` | `?string` | `null` | `functions` | `functions` |
| `ignoredFunctions` | `list<string>` | `[]` | `ignored_functions` | `ignored_functions` |

- **`directory`:** donde se escriben y se leen las migraciones `.sql`. Se crea si no existe.
- **`paths`:** los archivos o directorios que contienen las entidades. Las migraciones y la comprobación del esquema solo conocen las entidades que se encuentran ahí: una entidad fuera de estas rutas es invisible para ellas, y su tabla nunca se crea.
- **`ignoredTables`:** tablas que nunca se comparan, aunque una entidad las use. Nombres, o patrones con `*`, como `messenger_*`.
- **`ignoredColumns`:** columnas que nunca se comparan, escritas `table.column`, o un patrón como `*.legacy_*`. Un valor sin punto lanza `Eyrie\Exception\InvalidArgumentException`.
- **`functions`:** el directorio de las funciones y los procedimientos de la base de datos, uno por cada archivo `.sql`: consulta [Funciones y triggers](database.md).
- **`ignoredFunctions`:** funciones y triggers cuya eliminación nunca se propone. Nombres o patrones.

Consulta la [referencia de la API](../api/migrations.md#constructor).

## Bundle de Symfony

Las claves de `config/packages/eyrie.yaml`. `bin/console config:dump-reference eyrie` imprime la misma referencia a partir de tu versión instalada.

| Clave | Tipo | Por defecto | Descripción |
|---|---|---|---|
| `url` | `string` | `'%env(resolve:DATABASE_URL)%'` | URL de conexión: consulta [URLs de conexión](#urls-de-conexión). No puede estar vacía. |
| `persistent` | `bool` | `false` | Conserva la conexión de un proceso php-fpm para sus siguientes peticiones: consulta [Conexiones persistentes](runtimes.md#conexiones-persistentes). |
| `request_database` | `string` | `Eyrie\Database` | El servicio que da la base de datos de una petición a los argumentos de los controladores y a `#[UniqueEntity]`: un `Eyrie\Database` con `shared: false`. Consulta [La base de datos de una petición](symfony.md#la-base-de-datos-de-una-petición). |
| `documents` | `?string` | `null` | URL de MongoDB, que nombra la base de datos, para el [mapper de documentos](documents.md). Sin ella, no hay servicio `DocumentStore`. |
| `request_documents` | `string` | `Eyrie\Document\DocumentStore` | Lo mismo que `request_database`, para los documentos. |
| `paths` | `list<string>` | `['%kernel.project_dir%/src']` | Dónde están las entidades, para las migraciones y la comprobación del esquema, y dónde buscan las consultas el precalentamiento de la caché y `eyrie:lint`. |
| `migrations` | `string` | `'%kernel.project_dir%/migrations'` | Directorio de las migraciones SQL. No puede estar vacío. |
| `ignored_tables` | `list<string>` | `[]` | Consulta `ignoredTables` más arriba. |
| `ignored_columns` | `list<string>` | `[]` | Consulta `ignoredColumns` más arriba. |
| `functions` | `string` | `'%kernel.project_dir%/database'` | Consulta `functions` más arriba. |
| `ignored_functions` | `list<string>` | `[]` | Consulta `ignoredFunctions` más arriba. |

Algunos ajustes no son claves: siguen a `kernel.debug`.

| Ajuste | Con `kernel.debug: true` | Con `kernel.debug: false` |
|---|---|---|
| `autoReload` | `true` | `false` |
| `logger` | el logger del panel del profiler | ninguno |
| `cacheDir` | `%kernel.cache_dir%/eyrie` | `%kernel.cache_dir%/eyrie` |

El bundle no tiene ninguna clave para tu propio `QueryLogger`.

## Service provider de Laravel

Las claves de `config/eyrie.php`, publicado con `php artisan vendor:publish --tag=eyrie-config`.

| Clave | Tipo | Por defecto | Variable de entorno | Descripción |
|---|---|---|---|---|
| `url` | `?string` | `env('EYRIE_DATABASE_URL')` | `EYRIE_DATABASE_URL` | URL de conexión: consulta [URLs de conexión](#urls-de-conexión). Cuando está vacía, se usa la conexión de abajo. |
| `connection` | `?string` | `env('EYRIE_CONNECTION')` | `EYRIE_CONNECTION` | Nombre de una conexión de `config/database.php`. Cuando está vacío, se usa la conexión por defecto (`database.default`). |
| `persistent` | `bool` | `env('EYRIE_PERSISTENT', false)` | `EYRIE_PERSISTENT` | Conserva la conexión de un proceso php-fpm para sus siguientes peticiones. `EYRIE_PERSISTENT=true` la activa: Laravel lee `true` y `false` de un archivo `.env` como booleanos. |
| `documents` | `?string` | `env('EYRIE_DOCUMENTS_URL')` | `EYRIE_DOCUMENTS_URL` | URL de MongoDB, que nombra la base de datos, para el [mapper de documentos](documents.md). |
| `paths` | `list<string>` | `[app_path()]` | | Dónde están las entidades, para las migraciones y la comprobación del esquema, y dónde busca las consultas `eyrie:warm`. |
| `cache_path` | `string` | `storage_path('framework/cache/eyrie')` | | El `cacheDir` del `Database`. |
| `migrations` | `string` | `database_path('eyrie')` | | Directorio de las migraciones SQL. |
| `ignored_tables` | `list<string>` | `[]` | | Consulta `ignoredTables` más arriba. |
| `ignored_columns` | `list<string>` | `[]` | | Consulta `ignoredColumns` más arriba. |
| `functions` | `?string` | `database_path('functions')` | | Consulta `functions` más arriba. |
| `ignored_functions` | `list<string>` | `[]` | | Consulta `ignoredFunctions` más arriba. |

`autoReload` sigue a `app.debug` (`APP_DEBUG`). El service provider no define ningún logger.

La conexión se elige en este orden:

1. `eyrie.url`, cuando no está vacía.
2. Si no, la conexión nombrada por `eyrie.connection`, o la conexión por defecto. Si esta conexión tiene una `url` no vacía, se usa la URL.
3. Si no, su `driver`, `host`, `port`, `database`, `username` y `password`. El driver debe ser `pgsql`, `mysql`, `mariadb` o `sqlite`; cualquier otro lanza `Eyrie\Exception\InvalidArgumentException` cuando se abre la conexión. Las demás claves de la conexión, como `charset`, `sslmode` u `options`, no se leen.

## URLs de conexión

La `url` de Symfony, la `url` de Laravel y `Eyrie\Bridge\ConnectionFactory::fromUrl()` aceptan estas URLs:

| Base de datos | URL | Notas |
|---|---|---|
| PostgreSQL | `postgresql://user:password@host:5432/database` | Los esquemas `postgres://` y `pgsql://` también funcionan. El puerto es 5432 por defecto. |
| MySQL | `mysql://user:password@host:3306/database` | El puerto es 3306 por defecto. |
| MariaDB | `mariadb://user:password@host:3306/database` | O una URL `mysql://` cuya query string tiene un `serverVersion` que contiene `mariadb`, como `?serverVersion=11.8.10-MariaDB`, tal como lo escribe Doctrine. |
| SQLite, archivo relativo | `sqlite:///var/app.db` | Tres barras: la ruta `var/app.db` es relativa al directorio de trabajo actual del proceso. |
| SQLite, archivo absoluto | `sqlite:////srv/app/var/app.db` | Cuatro barras: la ruta es `/srv/app/var/app.db`. En Symfony, `sqlite:///%kernel.project_dir%/var/app.db` también da una ruta absoluta: el valor por defecto `%env(resolve:DATABASE_URL)%` sustituye el parámetro, que empieza por una barra. |
| SQLite, en memoria | `sqlite:///:memory:` | La base de datos termina con su conexión. |

- **El host** es `localhost` cuando la URL no tiene ninguno.
- **El usuario y la contraseña** se codifican para URL: escribe `%40` para `@`, `%2F` para `/`, `%3A` para `:`.
- **La query string se ignora.** Su único uso es la detección de MariaDB por `serverVersion`. Opciones como `?sslmode=require`, `?charset=utf8` o `?serverVersion=16` no tienen ningún efecto. Una `DATABASE_URL` escrita para Doctrine se acepta tal cual, pero sus opciones no se aplican.
- **Otro esquema** lanza `Eyrie\Exception\InvalidArgumentException` cuando se abre la conexión. Una conexión fallida lanza `\PDOException`.

## Opciones de PDO definidas por las integraciones

`ConnectionFactory`, usado por el bundle y el service provider, abre la conexión con estos ajustes. Sin framework, defínelos tú mismo cuando importen (consulta [MySQL y MariaDB](mysql.md)).

| Ajuste | Bases de datos | Por qué |
|---|---|---|
| `\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION` | todas | PDO lanza `\PDOException` en caso de error. PHP 8 ya lo hace por defecto. |
| `\PDO::ATTR_PERSISTENT` | todas | El valor de `persistent`. |
| `charset=utf8mb4` en el DSN | MySQL, MariaDB | Eyrie rechaza una conexión con otro conjunto de caracteres. |
| `\Pdo\Mysql::ATTR_FOUND_ROWS => true` | MySQL, MariaDB | `update()` cuenta las filas encontradas, como hacen las demás bases de datos, y no solo las filas cuyos valores cambian. |
| `\Pdo\Mysql::ATTR_MULTI_STATEMENTS => false` | MySQL, MariaDB | Con varias sentencias en un mismo texto, PDO solo informaría de los errores de la primera. |

Consulta la [referencia de la API](../api/bridges.md#connectionfactory).

## Comandos

Las mismas tareas tienen nombres distintos en cada integración. Sin framework, `vendor/bin/eyrie` solo proporciona los comandos de las migraciones y de los índices, y necesita `symfony/console`.

| Tarea | Symfony | Laravel | Sin framework |
|---|---|---|---|
| Generar una migración | `bin/console eyrie:migrations:generate [name]` | `php artisan eyrie:migrations:generate [name]` | `vendor/bin/eyrie migrations:generate [name]` |
| Ejecutar las migraciones pendientes | `bin/console eyrie:migrations:run` | `php artisan eyrie:migrations:run` | `vendor/bin/eyrie migrations:run` |
| Listar las migraciones y su estado | `bin/console eyrie:migrations:status` | `php artisan eyrie:migrations:status` | `vendor/bin/eyrie migrations:status` |
| Comprobar la base de datos frente a las entidades | `bin/console eyrie:schema:check` | `php artisan eyrie:schema:check` | `vendor/bin/eyrie schema:check` |
| Comprobar los índices de los [documentos](documents.md#índices) | `bin/console eyrie:indexes:check` | `php artisan eyrie:indexes:check` | `vendor/bin/eyrie indexes:check` |
| Crear los índices que faltan | `bin/console eyrie:indexes:create` | `php artisan eyrie:indexes:create` | `vendor/bin/eyrie indexes:create` |
| Comprobar que cada consulta se puede traducir | `bin/console eyrie:lint` | `php artisan eyrie:warm` | `$db->warm()` en un script: consulta [Caché y runtimes](runtimes.md#sin-framework) |
| Traducir las consultas a la caché | `bin/console cache:warmup` (también lo ejecuta `cache:clear`) | `php artisan eyrie:warm` (también lo ejecuta `php artisan optimize`) | `$db->warm()` en un script |
| Vaciar las consultas traducidas | `bin/console cache:clear` | `php artisan eyrie:clear` (también lo ejecuta `php artisan optimize:clear`) | eliminar los archivos del directorio de caché |

- `eyrie:migrations:generate` y `eyrie:schema:check` aceptan la opción `--detect-removed-entities`: consulta [Migraciones](migrations.md#eliminar-o-renombrar-una-entidad).
- `eyrie:lint` solo comprueba: no escribe nada en la caché. `php artisan eyrie:warm` comprueba y escribe. Ambos terminan con un código distinto de cero cuando una consulta no se puede traducir.
- `cache:warmup` en Symfony omite las consultas que no se pueden traducir sin fallar: ejecuta `eyrie:lint` en la CI para encontrarlas.
