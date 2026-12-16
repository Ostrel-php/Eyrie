---
title: Von Doctrine kommend
description: "Die Entitäten von Doctrine mit Rector in Entitäten von Eyrie umwandeln, auf denselben Tabellen."
source_blob: 966fd753017d
---

Eyrie arbeitet auf den Tabellen, die Doctrine angelegt hat. Eine Regel für [Rector][rector], 2.9.3 oder neuer, wandelt die mit Attributen gemappten Entitäten um:

```php
// rector.php
use Eyrie\Bridge\Rector\DoctrineEntityRector;
use Rector\Config\RectorConfig;

return RectorConfig::configure()
    ->withPaths([__DIR__.'/src/Entity'])
    ->withRules([DoctrineEntityRector::class])
    ->withImportNames(removeUnusedImports: true);
```

Lass `doctrine/orm` währenddessen installiert, und wandle Entitäten, die aufeinander verweisen, gleichzeitig um. Führe danach dein Formatierungswerkzeug aus.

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

- **Spalten:** Sie behalten ihren Namen und ihren Typ. Namen ohne Argument sind die der Strategie `underscore`, die das Symfony-Rezept von Doctrine einstellt.
- **Sichtbarkeit:** Eine Closure liest die Eigenschaften, deshalb wird aus `private` ein `public private(set)`. Schreiben kann sie weiterhin nur die Klasse.
- **Null:** Der Typ folgt der Spalte. Eine Pflichteigenschaft, die mit `null` begann, bleibt jetzt nicht initialisiert, bis sie einen Wert hat.
- **Collections:** Sie werden zu Arrays, auch im Konstruktor.
- **Andere Eigenschaften:** Eyrie mappt jede Eigenschaft. Die von Doctrine ignorierten erhalten `#[NotMapped]`.

## Was noch zu tun ist

Was kein Gegenstück hat, behält sein Doctrine-Attribut mit den noch offenen Argumenten. Suche nach `ORM\`:

| Doctrine | Mit Eyrie |
|---|---|
| `cascade: ['persist']` | übergib alle Entitäten an [`insert()`](writes.md), das sie sortiert |
| `cascade: ['remove']`, `orphanRemoval`, `onDelete` | die Fremdschlüssel der Datenbank behalten ihr `ON DELETE`; sonst lösche die Entitäten selbst |
| `fetch` | [`include()`](relations.md#relationen-laden), in jeder Abfrage |
| `#[OrderBy]` | eine Collection ist nach Primärschlüssel sortiert: sortiere das Array, oder schreibe eine Abfrage |
| `repositoryClass` | eine eigene Klasse, die die `Database` erhält |
| `#[PrePersist]` und die anderen Callbacks | der Konstruktor, oder ein [Trigger](database.md) |
| ein Generator für Schlüssel | `Uuid::v7()` im Konstruktor |
| `simple_array` und eigene Typen | ein als [JSON](types.md#json) gespeichertes `array`, oder ein [Wertobjekt](types.md#wertobjekte) |
| Vererbung (`#[InheritanceType]`) | kein Gegenstück: diese Entitäten werden nicht umgewandelt |

Methoden, die eine Collection verwenden, etwa `$this->comments->add($comment)`, werden nicht geändert: PHPStan meldet sie.

Eine Spalte, deren Eigenschaft keinen Typ hat, wird nicht umgewandelt: Führe zuerst das Set `doctrineCodeQuality` von Rector aus, das die Typen ergänzt.

## Das Ergebnis prüfen

`eyrie:schema:check` vergleicht die Entitäten mit der Datenbank ([Migrationen](migrations.md)). Zwei Unterschiede sind normal:

- **Ein Index mit einer Bedingung** wird neu angelegt: Eyrie erkennt ihn an dem Namen, den es ihm gibt. Entferne den alten.
- **Eine Sequenz:** Mit DBAL 3 las Doctrine die Schlüssel aus einer Sequenz, und die Spalte hat keinen Standardwert. Nichts meldet das vor dem ersten `insert()`, das fehlschlägt. Deklariere die Sequenz:

```php
#[Column(default: "nextval('article_id_seq')")]
public private(set) int $id;
```

[rector]: https://getrector.com
