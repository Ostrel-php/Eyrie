---
title: Migrar desde Doctrine
description: "Convierte las entidades de Doctrine en las de Eyrie con Rector, sobre las mismas tablas."
source_blob: 50101a44d7a6
---

Para comparar los dos ORM antes de elegir, lee [Eyrie frente a Doctrine](eyrie-vs-doctrine.md).

Eyrie trabaja sobre las tablas que creó Doctrine. Una regla para [Rector][rector], 2.9.3 o posterior, convierte las entidades mapeadas con atributos:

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
- **Null:** el tipo sigue a la columna. Una propiedad obligatoria que empezaba en `null` queda ahora sin inicializar hasta que tiene un valor.
- **Colecciones:** se convierten en arrays, también en el constructor. `#[ORM\OrderBy]` e `indexBy` se convierten en los argumentos [`orderBy:` e `indexBy:`](relations.md#colecciones-ordenadas-e-indexadas) de la relación.
- **Otras propiedades:** Eyrie mapea cada propiedad. Las que Doctrine ignoraba tienen `#[NotMapped]`.

## Lo que queda por hacer

Lo que no tiene equivalente conserva su atributo de Doctrine, con los argumentos que quedan por tratar. Busca `ORM\`:

| Doctrine | Con Eyrie |
|---|---|
| `cascade: ['persist']` | pasa todas las entidades a [`insert()`](writes.md), que las ordena |
| `cascade: ['remove']`, `orphanRemoval`, `onDelete` | las claves foráneas de la base de datos conservan su `ON DELETE`; si no, elimina las entidades tú mismo |
| `fetch` | [`include()`](relations.md#cargar-relaciones), en cada consulta |
| `#[OrderBy]` por una asociación, `indexBy` por una asociación o una columna que puede ser nula | la colección se ordena por clave primaria: ordena el array, o escribe una consulta |
| `repositoryClass` | una clase tuya, que recibe el `Database` |
| `#[PrePersist]` y los demás callbacks | el constructor, o un [trigger](database.md) |
| un generador de identificadores | `Uuid::v7()` en el constructor |
| `simple_array` y tus propios tipos | un `array` almacenado como [JSON](types.md#json), o un [objeto de valor](types.md#objetos-de-valor) |
| herencia (`#[InheritanceType]`) | sin equivalente: estas entidades no se convierten |

Los métodos que usan una colección, como `$this->comments->add($comment)`, no se modifican: PHPStan los señala.

Una columna cuya propiedad no tiene tipo no se convierte: ejecuta antes el set `doctrineCodeQuality` de Rector, que añade los tipos.

## Conectarse a la misma base de datos

Eyrie lee la misma `DATABASE_URL` que Doctrine en Symfony. Una URL escrita para Doctrine, como `postgresql://app:secret@127.0.0.1:5432/app?serverVersion=16&charset=utf8`, se acepta, pero su query string se ignora: `serverVersion` solo sirve para reconocer MariaDB, y `charset`, `sslmode` y las demás opciones no tienen ningún efecto. Consulta [URLs de conexión](configuration.md#urls-de-conexión).

## Comprobar el resultado

`eyrie:schema:check` compara las entidades con la base de datos ([migraciones](migrations.md)). Dos diferencias son normales:

- **Un índice con una condición** se vuelve a crear: Eyrie lo reconoce por su propio nombre. Elimina el anterior.
- **Una secuencia:** con DBAL 3, Doctrine leía los identificadores de una secuencia, y la columna no tiene valor por defecto. Nada lo señala antes del primer `insert()`, que falla. Declara la secuencia:

```php
#[Column(default: "nextval('article_id_seq')")]
public private(set) int $id;
```

[naming]: https://www.doctrine-project.org/projects/doctrine-orm/en/current/reference/namingstrategy.html
[rector]: https://getrector.com
