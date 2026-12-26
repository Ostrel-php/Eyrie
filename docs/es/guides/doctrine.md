---
title: Migrar desde Doctrine
description: "Convierte una aplicación de Doctrine a Eyrie: las entidades, las consultas, los repositorios, flush() y las cargas diferidas, sobre las mismas tablas."
source_blob: f774ed4eb560
---

Para comparar los dos ORM antes de elegir, lee [Eyrie frente a Doctrine](eyrie-vs-doctrine.md).

Eyrie trabaja sobre las tablas que creó Doctrine. `eyrie-port` convierte el código de una aplicación que usa Doctrine ORM 3 con atributos: hace la parte mecánica de la migración, y enumera lo que queda. No demuestra que el resultado sea equivalente: revísalo, y ejecuta tus pruebas.

## Convertir la aplicación

Haz primero un commit de tu trabajo, y después instala las herramientas, que solo hacen falta para la conversión. Conserva los paquetes de Doctrine hasta el final:

```bash
composer require ostrel-php/eyrie
composer require --dev phpstan/phpstan rector/rector

vendor/bin/eyrie-port analyse   # prints what would be converted, and changes nothing
vendor/bin/eyrie-port convert   # changes the files
vendor/bin/eyrie-port report    # lists what is left to do, by file and line
```

Los comandos leen los directorios de `autoload` y `autoload-dev` en `composer.json`, las plantillas de `templates/`, y la base de datos de `DATABASE_URL`. Para indicar otros: `vendor/bin/eyrie-port convert src lib --templates=views --database=mysql`. `convert` se niega a ejecutarse cuando hay cambios sin commit, o cuando Git no conoce uno de los archivos que hay que convertir, para que `git diff` muestre la conversión, y nada más. Los directorios `vendor/`, `var/` y `node_modules/` del proyecto no se leen.

`phpstan/phpstan-doctrine` y `phpstan/phpstan-symfony` se usan cuando están instalados: conocen más tipos, como los de `$container->get()`.

| Doctrine | Convertido en |
|---|---|
| Las entidades mapeadas con atributos | [las de Eyrie](#las-entidades) |
| `createQueryBuilder()`, `createQuery()`, también cuando una consulta se construye en varios métodos | [closures](queries.md) |
| Un repositorio | una clase que recibe el `Database`, con el trait `FindsEntities` cuando se usan su `find()`, `findBy()` o `findOneBy()` |
| Un `EntityManagerInterface` o un `ManagerRegistry` inyectado | el `Database` |
| `persist()`, `remove()` y `flush()` | `insert()`, `delete()`, y [`track()`](writes.md) con `save()` para una entidad que se cargó y después cambió |
| Una relación leída en PHP, en Twig, por un voter o por el serializer | [`include()`](relations.md#cargar-relaciones) en la consulta que carga la entidad, o `#[MapEntity(include: [...])]` en un controlador |
| `Collection` | un array |
| `$post->getAuthor() === $user` | una comparación de las claves primarias: cada consulta da sus propios objetos |
| `catch (OptimisticLockException $e)` | `catch (StaleEntityException $e)` |

## Revisar el resultado

El código original se queda encima del convertido, en un comentario:

```php
/* @doctrine
return $this->createQueryBuilder('a')
    ->andWhere('a.status = :status')->setParameter('status', $status)
    ->orderBy('a.publishedAt', 'DESC')
    ->getQuery()->getResult();
*/
return $this->db->from(Article::class)
    ->where(fn(Article $a) => $a->status === $status)
    ->orderByDescending(fn(Article $a) => $a->publishedAt)
    ->toList();
```

- **`@doctrine`** marca cada original: compara, y después elimina el comentario. Las entidades no tienen ninguno, `git diff` las muestra.
- **`TODO eyrie:`** marca lo que puede ser distinto, o lo que se dejó como estaba, con el motivo. Un `flush()` que no se entiende se deja; uno para el que no se encontró ningún cambio se elimina, con este comentario.
- **Varios gestores de entidades:** el código que nombra uno, como `getManager('archive')`, se deja. Un gestor inyectado por el nombre de su argumento, como `$archiveEntityManager`, se parece al predeterminado: comprueba que recibe la `Database` correcta.
- **`eyrie-port report`** enumera estos comentarios, las clases de Doctrine que aún se importan, y la configuración que hay que cambiar.

Después ejecuta tu estándar de código, PHPStan con [las reglas de Eyrie](code-tools.md), y tus pruebas.

## Registrar las cargas diferidas

Una relación que no está en `include()` lanza un `Error` cuando se lee. La conversión encuentra las relaciones que leen el código y las plantillas, pero no las que están detrás de un nombre de plantilla en una variable, por ejemplo. Regístralas mientras las pruebas de la aplicación se ejecutan con Doctrine, antes de convertir. `LazyLoadRecorder` es un [middleware][middleware] de DBAL, que DoctrineBundle registra:

```yaml
# config/services.yaml
when@test:
    services:
        Eyrie\Bridge\Doctrine\LazyLoadRecorder:
            autoconfigure: true
            arguments: ['%kernel.project_dir%/var/eyrie-lazy-loads.jsonl']
```

`eyrie-port` lee `var/eyrie-lazy-loads.jsonl`, o el archivo indicado con `--recorded`. El archivo contiene las rutas de tu código: registra y convierte en la misma máquina, o en el mismo contenedor. No se registran ni el SQL ni los valores. Elimina el servicio antes de convertir.

## Las entidades

`eyrie-port` convierte las entidades con una regla para [Rector][rector], 2.9.3 o posterior. También puede ejecutarse sola, para convertir únicamente las entidades:

```php
// rector.php
use Eyrie\Bridge\Rector\DoctrineEntityRector;
use Rector\Config\RectorConfig;

return RectorConfig::configure()
    ->withPaths([__DIR__.'/src/Entity'])
    ->withRules([DoctrineEntityRector::class])
    ->withImportNames(removeUnusedImports: true);
```

Mantén `doctrine/orm` instalado mientras se ejecuta, y convierte al mismo tiempo las entidades que se hacen referencia entre sí. Después ejecuta tu estándar de código.

```diff
-#[ORM\Entity(repositoryClass: ArticleRepository::class)]
+#[Entity]
+#[ORM\Entity(repositoryClass: ArticleRepository::class)]
 class Article
 {
-    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
-    private ?int $id = null;
+    public private(set) int $id;

-    #[ORM\Column(length: 180, unique: true)]
-    private ?string $slug = null;
+    #[Column(type: 'VARCHAR(180)')]
+    #[Unique]
+    public private(set) string $slug;

-    #[ORM\ManyToOne(inversedBy: 'articles')]
-    #[ORM\JoinColumn(nullable: false)]
-    private ?User $author = null;
+    public private(set) User $author;

-    /** @var Collection<int, Comment> */
-    #[ORM\OneToMany(targetEntity: Comment::class, mappedBy: 'article')]
-    private Collection $comments;
+    /** @var list<Comment> */
+    #[ReferencedBy(Comment::class, 'article')]
+    public private(set) array $comments;

+    #[NotMapped]
     private ?string $preview = null;
 }
```

- **Columnas:** conservan sus nombres y sus tipos. Una columna sin `name` explícito recibe el nombre que le da Doctrine con su [estrategia de nombres][naming] `underscore`, que define la receta Symfony de Doctrine: `createdAt` se almacena en `created_at`, y la clase `BlogPost` en la tabla `blog_post`. Eyrie también nombra por defecto las columnas y las tablas en snake case, así que estos nombres no necesitan ningún atributo. Se conserva un `name` indicado en `ORM\Column` o `ORM\Table`.
- **Visibilidad:** una closure lee las propiedades, así que `private` se convierte en `public private(set)`. Solo la clase puede seguir escribiéndolas.
- **Null:** el tipo sigue a la columna. Una propiedad obligatoria que empezaba en `null` queda ahora sin inicializar hasta que tiene un valor. `eyrie-port` cambia el código de la entidad que aún espera `null` antes de eso, como los getters: `return $this->title ?? null;`.
- **Colecciones:** se convierten en arrays, también en el constructor. `#[ORM\OrderBy]` e `indexBy` se convierten en los argumentos [`orderBy:` e `indexBy:`](relations.md#colecciones-ordenadas-e-indexadas) de la relación.
- **Otras propiedades:** Eyrie mapea cada propiedad. Las que Doctrine ignoraba tienen `#[NotMapped]`.

## Lo que queda por hacer

En las entidades, lo que no tiene equivalente conserva su atributo de Doctrine, con los argumentos que quedan por tratar. Busca `ORM\`:

| Doctrine | Con Eyrie |
|---|---|
| `cascade: ['persist']` | pasa todas las entidades a [`insert()`](writes.md), que las ordena: `eyrie-port` lo hace, y después se puede eliminar el argumento |
| `cascade: ['remove']`, `orphanRemoval`, `onDelete` | las claves foráneas de la base de datos conservan su `ON DELETE`; si no, elimina las entidades tú mismo: `eyrie-port` lo hace donde convierte `remove()` |
| `fetch` | [`include()`](relations.md#cargar-relaciones), en cada consulta |
| `#[OrderBy]` por una asociación, `indexBy` por una asociación o una columna que puede ser nula | la colección se ordena por clave primaria: ordena el array, o escribe una consulta |
| `repositoryClass` | una clase tuya, que recibe el `Database`. `eyrie-port` elimina el argumento |
| `#[PrePersist]` y los demás callbacks | el constructor, o un [trigger](database.md) |
| un generador de identificadores | `Uuid::v7()` en el constructor |
| `simple_array` y tus propios tipos | un `array` almacenado como [JSON](types.md#json), o un [objeto de valor](types.md#objetos-de-valor) |
| herencia (`#[InheritanceType]`) | sin equivalente: estas entidades no se convierten |

En el resto de la aplicación:

| Doctrine | Con Eyrie |
|---|---|
| Los listeners y los callbacks del ciclo de vida | el código que escribe la entidad, o un [trigger](database.md) |
| `EntityType` en un formulario | un `ChoiceType` que recibe las entidades, o un data transformer |
| Las fixtures de DoctrineFixturesBundle | un comando que llama a `insert()` |
| DAMADoctrineTestBundle | una [transacción revertida después de cada prueba](testing.md#revertir-cada-prueba) |
| SQL nativo | [`fetchAll()`, `execute()` y `fromSql()`](database.md#sql-directo) |
| Las excepciones de DBAL, como `UniqueConstraintViolationException` | una `\PDOException`, cuyo `errorInfo` permite distinguirlas |
| `DATE_DIFF()`, `INSTANCE OF`, una función DQL de la aplicación | otra consulta, o [`fromSql()`](queries.md#entidades-a-partir-de-sql-en-bruto) |

La regla sola no modifica los métodos que usan una colección, como `$this->comments->add($comment)`: PHPStan los señala.

Una columna cuya propiedad no tiene tipo no se convierte: ejecuta antes el set `doctrineCodeQuality` de Rector, que añade los tipos.

## La configuración de Symfony

`eyrie-port` no cambia la configuración. A mano:

- Instala el [bundle](symfony.md), que lee `DATABASE_URL`.
- En `security.yaml`, llama al provider `eyrie` en lugar de `entity`: tiene los mismos `class` y `property`.
- Con `auto_mapping` en la validación, una relación que no está cargada es `null` para el validador, que la rechaza. Añade `#[Assert\DisableAutoMapping]` a las relaciones de las entidades.
- Al final, elimina `doctrine.yaml`, los bundles y los paquetes de Doctrine, y después PHPStan y Rector si no los usabas antes.

## Conectarse a la misma base de datos

Eyrie lee la misma `DATABASE_URL` que Doctrine en Symfony. Una URL escrita para Doctrine, como `postgresql://app:secret@127.0.0.1:5432/app?serverVersion=16&charset=utf8`, se acepta, pero su query string se ignora: `serverVersion` solo sirve para reconocer MariaDB, y `charset`, `sslmode` y las demás opciones no tienen ningún efecto. Consulta [URLs de conexión](configuration.md#urls-de-conexión).

## Comprobar el resultado

`eyrie:schema:check` compara las entidades con la base de datos ([migraciones](migrations.md)). Tres diferencias son normales:

- **Un índice con una condición** se vuelve a crear: Eyrie lo reconoce por su propio nombre. Elimina el anterior.
- **Las fechas de SQLite** se almacenan en otro formato: ejecuta la migración que escribe `eyrie:migrations:generate`, que las convierte.
- **Una secuencia:** con DBAL 3, Doctrine leía los identificadores de una secuencia, y la columna no tiene valor por defecto. Nada lo señala antes del primer `insert()`, que falla. Declara la secuencia:

```php
#[Column(default: "nextval('article_id_seq')")]
public private(set) int $id;
```

## Qué esperar

Se convirtieron dos aplicaciones para probar la herramienta, el 26 de diciembre de 2026:

| | [Symfony Demo][demo] | [La tienda del benchmark][shop] |
|---|---|---|
| Archivos PHP | 46 | 9 |
| Partes convertidas | 28 | 17 |
| Puntos restantes | 21, de los cuales 5 en la configuración | 10, de los cuales 2 en la configuración |
| Resultado, una vez tratados los puntos | sus 54 pruebas pasan sin los bundles de Doctrine | las mismas respuestas a 156 llamadas, y las mismas filas escritas, que con Doctrine en PostgreSQL |

Los puntos de Symfony Demo eran sus fixtures, un transformer de formulario, una comprobación de la plataforma de DBAL, un paginador, las cascadas, una prueba, y la extensión que aísla sus pruebas. En la tienda, se dejó una consulta con una función DQL de la aplicación, que no se comparó.

[demo]: https://github.com/symfony/demo
[middleware]: https://www.doctrine-project.org/projects/doctrine-dbal/en/current/reference/architecture.html#middlewares
[naming]: https://www.doctrine-project.org/projects/doctrine-orm/en/current/reference/namingstrategy.html
[rector]: https://getrector.com
[shop]: https://github.com/Ostrel-php/Eyrie/tree/main/bench/shop
