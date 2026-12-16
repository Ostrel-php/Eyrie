---
title: Venire da Doctrine
description: "Convertire le entità di Doctrine in entità di Eyrie con Rector, sulle stesse tabelle."
source_blob: 966fd753017d
---

Eyrie funziona sulle tabelle create da Doctrine. Una regola per [Rector][rector], 2.9.3 o successiva, converte le entità mappate con gli attributi:

```php
// rector.php
use Eyrie\Bridge\Rector\DoctrineEntityRector;
use Rector\Config\RectorConfig;

return RectorConfig::configure()
    ->withPaths([__DIR__.'/src/Entity'])
    ->withRules([DoctrineEntityRector::class])
    ->withImportNames(removeUnusedImports: true);
```

Tieni `doctrine/orm` installato durante l'esecuzione, e converti insieme le entità collegate tra loro. Poi esegui il tuo strumento di formattazione.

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

- **Colonne:** mantengono il nome e il tipo. I nomi senza argomento sono quelli della strategia `underscore`, quella della ricetta Symfony di Doctrine.
- **Visibilità:** una closure legge le proprietà, quindi `private` diventa `public private(set)`. Solo la classe può ancora scriverle.
- **Null:** il tipo segue la colonna. Una proprietà obbligatoria che partiva da `null` resta ora non inizializzata finché non ha un valore.
- **Collezioni:** diventano array, anche nel costruttore.
- **Altre proprietà:** Eyrie mappa tutte le proprietà. Quelle che Doctrine ignorava hanno `#[NotMapped]`.

## Cosa resta da fare

Ciò che non ha un equivalente mantiene il suo attributo di Doctrine, con gli argomenti ancora da trattare. Cerca `ORM\`:

| Doctrine | Con Eyrie |
|---|---|
| `cascade: ['persist']` | passa tutte le entità a [`insert()`](writes.md), che le ordina |
| `cascade: ['remove']`, `orphanRemoval`, `onDelete` | le chiavi esterne del database mantengono il loro `ON DELETE`; altrimenti, elimina tu le entità |
| `fetch` | [`include()`](relations.md#caricare-le-relazioni), in ogni query |
| `#[OrderBy]` | una collezione è ordinata per chiave primaria: ordina l'array, o scrivi una query |
| `repositoryClass` | una tua classe, che riceve la `Database` |
| `#[PrePersist]` e gli altri callback | il costruttore, o un [trigger](database.md) |
| un generatore di identificatori | `Uuid::v7()` nel costruttore |
| `simple_array` e i tuoi tipi | un `array` salvato come [JSON](types.md#json), o un [oggetto valore](types.md#oggetti-valore) |
| l'ereditarietà (`#[InheritanceType]`) | nessun equivalente: queste entità non vengono convertite |

I metodi che usano una collezione, come `$this->comments->add($comment)`, non vengono modificati: PHPStan li segnala.

Una colonna la cui proprietà non ha un tipo non viene convertita: esegui prima l'insieme `doctrineCodeQuality` di Rector, che aggiunge i tipi.

## Verificare il risultato

`eyrie:schema:check` confronta le entità con il database ([migrazioni](migrations.md)). Due differenze sono normali:

- **Un indice con una condizione** viene creato di nuovo: Eyrie lo riconosce dal nome che gli dà. Rimuovi il precedente.
- **Una sequenza:** con DBAL 3, Doctrine leggeva gli identificatori da una sequenza, e la colonna non ha un valore predefinito. Nulla lo segnala prima del primo `insert()`, che fallisce. Dichiara la sequenza:

```php
#[Column(default: "nextval('article_id_seq')")]
public private(set) int $id;
```

[rector]: https://getrector.com
