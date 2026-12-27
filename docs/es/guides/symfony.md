---
title: Symfony
description: Usa Eyrie en una aplicación Symfony, con el precalentamiento de la caché, un comando de lint y un panel del profiler.
source_blob: ca70129dc1b9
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

Por defecto, Eyrie se conecta a la base de datos PostgreSQL, [MySQL](mysql.md), MariaDB o [SQLite](sqlite.md) de `DATABASE_URL`. Todas las claves son opcionales; los valores de abajo son los valores por defecto, salvo los ejemplos de `url`, `documents`, `ignored_tables` e `ignored_columns`:

```yaml
# config/packages/eyrie.yaml
eyrie:
    url: '%env(EYRIE_DATABASE_URL)%'             # default: '%env(resolve:DATABASE_URL)%'
    persistent: false                            # true: keeps the connection of each php-fpm process
    request_database: Eyrie\Database             # la base de datos de los argumentos de controlador y de UniqueEntity
    documents: '%env(MONGODB_URL)%'              # por defecto: null, consulta Documentos de MongoDB más abajo
    request_documents: Eyrie\Document\DocumentStore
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
        $user = $this->security->getUser(); // null cuando nadie ha iniciado sesión

        return $user instanceof User ? $this->db->forTenant($user->tenant) : $this->db;
    }
}
```

Sin usuario, es la base de datos sin tenant: las páginas públicas funcionan, y una consulta sobre una entidad con `#[Tenant]` lanza una excepción, sin devolver nunca las filas de todos los tenants. `$user->tenant` debe estar cargado: el [proveedor `eyrie`](#autenticación) carga la relación marcada con `#[Tenant]`.

`forTenant()` lanza `Eyrie\Exception\InvalidArgumentException` cuando el objeto no es ni una entidad ni un valor almacenado como entero o como texto, como un `Uuid` o un backed enum. Cada llamada devuelve una nueva copia, que comparte la conexión: en modo worker no pasa nada de una petición a la siguiente.

## Entidades en los controladores

Un argumento de controlador tipado con una entidad recibe la que nombra la ruta. Su clave primaria es el parámetro de la ruta con el nombre del argumento, o `id`:

```php
use App\Entity\Post;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

#[Route('/posts/{id}')]
public function show(Post $post): Response
```

Otra propiedad se nombra en la ruta, antes del argumento, con la [sintaxis de Symfony][route-mapping]:

```php
#[Route('/blog/{slug:post}')]
public function read(Post $post): Response
```

El `#[MapEntity]` de Eyrie nombra otro parámetro, o varias propiedades:

```php
use Eyrie\Bridge\Symfony\Attribute\MapEntity;

#[Route('/posts/{post_id}/comments/{id}')]
public function comment(#[MapEntity(id: 'post_id')] Post $post, Comment $comment): Response

#[Route('/shops/{shop}/posts/{slug}')]
public function readInShop(#[MapEntity(mapping: ['shop' => 'shop', 'slug' => 'slug'])] Post $post): Response
```

- Una entidad que no se encuentra da un 404, cuyo texto en desarrollo es el `message:` de `#[MapEntity]`. Un argumento que puede ser nulo, `?Post $post`, recibe `null`.
- El comentario de arriba se lee por su propia clave primaria: nada comprueba que pertenece al artículo. Compáralos en el controlador cuando importe.
- Una entidad cuya clave primaria tiene varias columnas necesita un `mapping:`. Una relación, como `shop` arriba, se da por la clave primaria de su entidad.
- Tu propio resolver para una entidad va primero cuando la ruta solo tiene un `id`: tiene una prioridad de 0 por defecto, y el de Eyrie -10. Cuando la ruta nombra el argumento, como `{post}` o `{slug:post}`, o con `#[MapEntity]`, Eyrie va primero, con 110.
- Las relaciones no se cargan, salvo las de `include:`, como `#[MapEntity(include: ['author', 'comments.author'])]`. Consulta la entidad en el controlador cuando haga falta una closure de [`include()`](relations.md#cargar-relaciones), para cargar una parte de una colección.
- `#[MapEntity(disabled: true)]` deja el argumento a los demás resolvers. Una clase que no es una entidad de Eyrie siempre se les deja, como una entidad que aún mapea Doctrine.

## Valores únicos

`#[UniqueEntity]` comprueba, durante la [validación][validation], que ninguna otra entidad tiene el mismo valor. Necesita `symfony/validator`:

```php
use Eyrie\Bridge\Symfony\Validator\UniqueEntity;
use Eyrie\Mapping\Entity;
use Eyrie\Mapping\Unique;

#[Entity(table: 'users')]
#[UniqueEntity(['email'], message: 'The address {{ value }} is already used.')]
final class User
{
    public private(set) int $id;

    #[Unique]
    public string $email;
}
```

Varias propiedades son únicas en conjunto: `#[UniqueEntity(['shop', 'slug'], errorPath: 'slug')]`. Una entidad con un `null` en una de ellas es válida, salvo con `ignoreNull: false`. Una entidad leída de la base de datos puede conservar su propio valor: se reconoce por su clave primaria, que la restricción no puede comprobar por esta razón.

La comprobación lee las mismas filas que la clave única de la base de datos:

- las que oculta un [filtro](queries.md#filtros-para-todas-las-consultas);
- las borradas con un [`#[SoftDelete]`](soft-delete-and-tenants.md#soft-delete), salvo que el `#[Unique]` las excluya, con `where: 'deleted_at IS NULL'`;
- en el tenant de la petición, o en todos los tenants con `allTenants: true`.

Conserva el [`#[Unique]`](migrations.md#describir-las-tablas) de la base de datos: dos peticiones pueden ejecutar la comprobación al mismo tiempo, antes de que ninguna escriba.

## Autenticación

El proveedor `eyrie` carga los usuarios desde una entidad que implementa `UserInterface`, y `PasswordAuthenticatedUserInterface` cuando tiene contraseña. Necesita `symfony/security-bundle`:

```yaml
# config/packages/security.yaml
security:
    password_hashers:
        App\Entity\User: auto
    providers:
        users:
            eyrie:
                class: App\Entity\User
                property: email               # lo que devuelve getUserIdentifier()
                password_property: password   # opcional
```

- Con una sesión, el usuario se vuelve a leer en cada petición, por clave primaria.
- `password_property` nombra la propiedad que contiene el hash. Cuando cambia el algoritmo o su coste, Symfony vuelve a calcular el hash de la contraseña en el siguiente inicio de sesión, y Eyrie escribe solo esta columna. Sin ella, o cuando la propiedad es `readonly`, se conserva el hash anterior: declárala `private(set)`.
- El usuario se carga con la relación marcada con `#[Tenant]`, y ninguna otra. Una entidad con su propio `__serialize()` debe conservar su clave primaria en la sesión.
- El proveedor lee los usuarios de **todos los tenants**, ya que el tenant suele venir del usuario. `property` debe ser entonces única entre todos ellos: dos usuarios encontrados lanzan una `Eyrie\Exception\LogicException`. Pon un `#[Unique]` solo en esta propiedad, que `eyrie:schema:check` señala porque no contiene el tenant, y `#[UniqueEntity(['email'], allTenants: true)]`. Cuando varios tenants pueden usar la misma dirección, escribe un [proveedor propio][user-provider], que encuentre primero el tenant, por ejemplo a partir del host.

## La base de datos de una petición

`#[MapEntity]` y `#[UniqueEntity]` leen el servicio `Eyrie\Database`. Una entidad con un [`#[Tenant]`](soft-delete-and-tenants.md#tenants) lanza ahí una excepción, porque el tenant no está elegido. Dales la base de datos de la petición, aquí la del `TenantDatabase` [de arriba](#filtrar-por-el-usuario-actual):

```yaml
# config/services.yaml
services:
    app.request_database:
        class: Eyrie\Database
        factory: ['@App\TenantDatabase', 'get']
        shared: false   # una para cada uso: nunca se guarda para la siguiente petición

# config/packages/eyrie.yaml
eyrie:
    request_database: app.request_database
```

Un artículo de otro tenant es entonces un 404, y una dirección es única en su tenant. Los [filtros](queries.md#filtros-para-todas-las-consultas) de `filtered()` ocultan del mismo modo las entidades de los argumentos; `#[UniqueEntity]` lee las filas que ocultan.

## Entidades en los formularios

Un `ChoiceType` enumera entidades, sin un tipo propio:

```php
$builder->add('category', ChoiceType::class, [
    'choices' => $this->db->from(Category::class)->orderBy(fn(Category $c) => $c->name)->toList(),
    'choice_value' => 'id',
    'choice_label' => 'name',
]);
```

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

## Documentos de MongoDB

El [mapper de documentos](documents.md), todavía experimental, tiene su propia conexión. Su URL nombra la base de datos:

```yaml
# config/packages/eyrie.yaml
eyrie:
    documents: '%env(MONGODB_URL)%'   # mongodb://user:password@mongodb:27017/shop?replicaSet=rs0
```

Inyecta `Eyrie\Document\DocumentStore` donde lo necesites. Una aplicación que solo usa MongoDB no tiene que definir `DATABASE_URL`.

Lo que esta página describe para las entidades también se aplica a los documentos:

- `#[MapEntity]`, `#[UniqueEntity]` y el provider `eyrie` leen el atributo de la clase, `#[Entity]` o `#[Document]`, para elegir la base de datos. `request_documents` es el equivalente de `request_database`, con un servicio de la clase `Eyrie\Document\DocumentStore`.
- `cache:warmup`, `eyrie:lint` y el panel del profiler incluyen las consultas sobre los documentos.
- `eyrie:indexes:check` y `eyrie:indexes:create` reemplazan a las migraciones: consulta [Índices](documents.md#índices).

El usuario y la contraseña de la URL son los de la base de datos que nombra. Cuando están definidos en `admin`, como en la imagen Docker de MongoDB, añade `authSource=admin` a sus opciones.

[flex]: https://symfony.com/doc/current/setup/flex.html
[route-mapping]: https://symfony.com/doc/current/routing.html#parameter-conversion
[validation]: https://symfony.com/doc/current/validation.html
[user-provider]: https://symfony.com/doc/current/security/user_providers.html#creating-a-custom-user-provider
