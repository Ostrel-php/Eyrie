---
title: Venir de Doctrine
description: "Convertir las entidades de Doctrine en entidades de Eyrie con Rector, sobre las mismas tablas."
source_blob: 966fd753017d
---

Eyrie funciona sobre las tablas que creó Doctrine. Una regla para [Rector][rector], 2.9.3 o posterior, convierte las entidades mapeadas con atributos:

```php
// rector.php
use Eyrie\Bridge\Rector\DoctrineEntityRector;
use Rector\Config\RectorConfig;

return RectorConfig::configure()
    ->withPaths([__DIR__.'/src/Entity'])
    ->withRules([DoctrineEntityRector::class])
    ->withImportNames(removeUnusedImports: true);
```

Mantén `doctrine/orm` instalado mientras se ejecuta, y convierte a la vez las entidades relacionadas entre sí. Después, ejecuta tu herramienta de formato.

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

- **Columnas:** conservan su nombre y su tipo. Los nombres sin argumento son los de la estrategia `underscore`, la de la receta de Symfony para Doctrine.
- **Visibilidad:** una closure lee las propiedades, así que `private` pasa a ser `public private(set)`. Solo la clase puede seguir escribiéndolas.
- **Null:** el tipo sigue a la columna. Una propiedad obligatoria que empezaba en `null` queda ahora sin inicializar hasta que tiene un valor.
- **Colecciones:** se convierten en arrays, también en el constructor.
- **Otras propiedades:** Eyrie mapea todas las propiedades. Las que Doctrine ignoraba llevan `#[NotMapped]`.

## Lo que queda por hacer

Lo que no tiene equivalente conserva su atributo de Doctrine, con los argumentos que faltan por tratar. Busca `ORM\`:

| Doctrine | Con Eyrie |
|---|---|
| `cascade: ['persist']` | pasa todas las entidades a [`insert()`](writes.md), que las ordena |
| `cascade: ['remove']`, `orphanRemoval`, `onDelete` | las claves foráneas de la base de datos conservan su `ON DELETE`; si no, borra tú las entidades |
| `fetch` | [`include()`](relations.md#cargar-relaciones), en cada consulta |
| `#[OrderBy]` | una colección se ordena por clave primaria: ordena el array, o escribe una consulta |
| `repositoryClass` | una clase tuya, que recibe la `Database` |
| `#[PrePersist]` y los demás callbacks | el constructor, o un [trigger](database.md) |
| un generador de identificadores | `Uuid::v7()` en el constructor |
| `simple_array` y tus propios tipos | un `array` guardado como [JSON](types.md#json), o un [objeto de valor](types.md#objetos-de-valor) |
| la herencia (`#[InheritanceType]`) | sin equivalente: estas entidades no se convierten |

Los métodos que usan una colección, como `$this->comments->add($comment)`, no se modifican: PHPStan los señala.

Una columna cuya propiedad no tiene tipo no se convierte: ejecuta antes el conjunto `doctrineCodeQuality` de Rector, que añade los tipos.

## Comprobar el resultado

`eyrie:schema:check` compara las entidades con la base de datos ([migraciones](migrations.md)). Dos diferencias son normales:

- **Un índice con una condición** se crea de nuevo: Eyrie lo reconoce por el nombre que le da. Elimina el anterior.
- **Una secuencia:** con DBAL 3, Doctrine leía los identificadores de una secuencia, y la columna no tiene valor por defecto. Nada lo señala antes del primer `insert()`, que falla. Declara la secuencia:

```php
#[Column(default: "nextval('article_id_seq')")]
public private(set) int $id;
```

[rector]: https://getrector.com
