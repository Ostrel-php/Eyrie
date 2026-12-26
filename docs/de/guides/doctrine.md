---
title: Von Doctrine kommend
description: "Die Entitäten von Doctrine mit Rector in die von Eyrie umwandeln, auf denselben Tabellen."
source_blob: 50101a44d7a6
---

Um die beiden ORMs vor der Wahl zu vergleichen, lies [Eyrie im Vergleich zu Doctrine](eyrie-vs-doctrine.md).

Eyrie arbeitet mit den Tabellen, die Doctrine erstellt hat. Eine Regel für [Rector][rector], 2.9.3 oder neuer, wandelt die mit Attributen gemappten Entitäten um:

```php
// rector.php
use Eyrie\Bridge\Rector\DoctrineEntityRector;
use Rector\Config\RectorConfig;

return RectorConfig::configure()
    ->withPaths([__DIR__.'/src/Entity'])
    ->withRules([DoctrineEntityRector::class])
    ->withImportNames(removeUnusedImports: true);
```

Lass `doctrine/orm` installiert, während sie läuft, und wandle die Entitäten, die aufeinander verweisen, gleichzeitig um. Führe danach deinen Coding Standard aus.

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

- **Spalten:** Sie behalten ihre Namen und ihre Typen. Eine Spalte ohne explizites `name` erhält den Namen, den Doctrine ihr mit seiner [Benennungsstrategie][naming] `underscore` gibt, die das Symfony-Recipe von Doctrine setzt: `createdAt` wird in `created_at` gespeichert und die Klasse `BlogPost` in der Tabelle `blog_post`. Eyrie benennt Spalten und Tabellen standardmäßig ebenfalls in Snake Case, daher benötigen diese Namen kein Attribut. Ein an `ORM\Column` oder `ORM\Table` übergebenes `name` bleibt erhalten.
- **Sichtbarkeit:** Eine Closure liest die Eigenschaften, daher wird `private` zu `public private(set)`. Nur die Klasse kann sie noch schreiben.
- **Null:** Der Typ folgt der Spalte. Eine erforderliche Eigenschaft, die mit `null` begann, ist nun uninitialisiert, bis sie einen Wert hat.
- **Collections:** Sie werden zu Arrays, auch im Konstruktor. `#[ORM\OrderBy]` und `indexBy` werden zu den Argumenten [`orderBy:` und `indexBy:`](relations.md#sortierte-und-indizierte-collections) der Relation.
- **Andere Eigenschaften:** Eyrie mappt jede Eigenschaft. Diejenigen, die Doctrine ignorierte, erhalten `#[NotMapped]`.

## Was noch zu tun ist

Was keine Entsprechung hat, behält sein Doctrine-Attribut mit den noch zu behandelnden Argumenten. Suche nach `ORM\`:

| Doctrine | Mit Eyrie |
|---|---|
| `cascade: ['persist']` | übergib jede Entität an [`insert()`](writes.md), das sie sortiert |
| `cascade: ['remove']`, `orphanRemoval`, `onDelete` | die Fremdschlüssel der Datenbank behalten ihr `ON DELETE`; andernfalls lösche die Entitäten selbst |
| `fetch` | [`include()`](relations.md#relationen-laden), in jeder Abfrage |
| `#[OrderBy]` nach einer Assoziation, `indexBy` nach einer Assoziation oder einer Spalte, die null sein kann | die Collection ist nach Primärschlüssel sortiert: Sortiere das Array oder schreibe eine Abfrage |
| `repositoryClass` | eine eigene Klasse, die die `Database` erhält |
| `#[PrePersist]` und die anderen Callbacks | der Konstruktor oder ein [Trigger](database.md) |
| ein Identifier-Generator | `Uuid::v7()` im Konstruktor |
| `simple_array` und deine eigenen Typen | ein als [JSON](types.md#json) gespeichertes `array` oder ein [Wertobjekt](types.md#wertobjekte) |
| Vererbung (`#[InheritanceType]`) | keine Entsprechung: Diese Entitäten werden nicht umgewandelt |

Die Methoden, die eine Collection verwenden, etwa `$this->comments->add($comment)`, werden nicht geändert: PHPStan meldet sie.

Eine Spalte, deren Eigenschaft keinen Typ hat, wird nicht umgewandelt: Führe zuerst das Set `doctrineCodeQuality` von Rector aus, das die Typen hinzufügt.

## Mit derselben Datenbank verbinden

Eyrie liest in Symfony dieselbe `DATABASE_URL` wie Doctrine. Eine für Doctrine geschriebene URL, etwa `postgresql://app:secret@127.0.0.1:5432/app?serverVersion=16&charset=utf8`, wird akzeptiert, aber ihr Query-String wird ignoriert: `serverVersion` dient nur zur Erkennung von MariaDB, und `charset`, `sslmode` und die anderen Optionen haben keine Wirkung. Siehe [Verbindungs-URLs](configuration.md#verbindungs-urls).

## Das Ergebnis prüfen

`eyrie:schema:check` vergleicht die Entitäten mit der Datenbank ([Migrationen](migrations.md)). Zwei Unterschiede sind normal:

- **Ein Index mit einer Bedingung** wird neu erstellt: Eyrie erkennt ihn an seinem eigenen Namen. Entferne den vorherigen.
- **Eine Sequenz:** Mit DBAL 3 las Doctrine die Identifier aus einer Sequenz, und die Spalte hat keinen Standardwert. Nichts meldet das vor dem ersten `insert()`, das fehlschlägt. Deklariere die Sequenz:

```php
#[Column(default: "nextval('article_id_seq')")]
public private(set) int $id;
```

[naming]: https://www.doctrine-project.org/projects/doctrine-orm/en/current/reference/namingstrategy.html
[rector]: https://getrector.com
