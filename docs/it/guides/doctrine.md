---
title: Venire da Doctrine
description: "Convertire le entità di Doctrine in entità di Eyrie con Rector, sulle stesse tabelle."
source_blob: 50101a44d7a6
---

Per confrontare i due ORM prima di scegliere, leggi [Eyrie vs Doctrine](eyrie-vs-doctrine.md).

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

Mantieni `doctrine/orm` installato mentre viene eseguita, e converti nello stesso momento le entità che fanno riferimento l'una all'altra. Poi esegui il tuo coding standard.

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

- **Colonne:** mantengono i loro nomi e i loro tipi. Una colonna senza un `name` esplicito riceve il nome che le dà Doctrine con la sua [strategia di denominazione][naming] `underscore`, impostata dalla ricetta Symfony di Doctrine: `createdAt` viene salvata in `created_at`, e la classe `BlogPost` nella tabella `blog_post`. Anche Eyrie nomina colonne e tabelle in snake case per impostazione predefinita, quindi questi nomi non richiedono alcun attributo. Un `name` fornito a `ORM\Column` o `ORM\Table` viene mantenuto.
- **Visibilità:** una closure legge le proprietà, quindi `private` diventa `public private(set)`. Solo la classe può ancora scriverle.
- **Null:** il tipo segue la colonna. Una proprietà obbligatoria che partiva da `null` è ora non inizializzata finché non ha un valore.
- **Collezioni:** diventano array, anche nel costruttore. `#[ORM\OrderBy]` e `indexBy` diventano gli argomenti [`orderBy:` e `indexBy:`](relations.md#collezioni-ordinate-e-indicizzate) della relazione.
- **Altre proprietà:** Eyrie mappa ogni proprietà. Quelle che Doctrine ignorava hanno `#[NotMapped]`.

## Cosa resta da fare

Ciò che non ha equivalente mantiene il suo attributo Doctrine, con gli argomenti da gestire. Cerca `ORM\`:

| Doctrine | Con Eyrie |
|---|---|
| `cascade: ['persist']` | passa ogni entità a [`insert()`](writes.md), che le ordina |
| `cascade: ['remove']`, `orphanRemoval`, `onDelete` | le chiavi esterne del database mantengono il loro `ON DELETE`; altrimenti, elimina tu le entità |
| `fetch` | [`include()`](relations.md#caricare-le-relazioni), in ogni query |
| `#[OrderBy]` su un'associazione, `indexBy` su un'associazione o su una colonna che può essere nulla | la collezione è ordinata per chiave primaria: ordina l'array, o scrivi una query |
| `repositoryClass` | una tua classe, che riceve il `Database` |
| `#[PrePersist]` e le altre callback | il costruttore, o un [trigger](database.md) |
| un generatore di identificatori | `Uuid::v7()` nel costruttore |
| `simple_array` e i tuoi tipi | un `array` salvato come [JSON](types.md#json), o un [oggetto valore](types.md#oggetti-valore) |
| ereditarietà (`#[InheritanceType]`) | nessun equivalente: queste entità non vengono convertite |

I metodi che usano una collezione, come `$this->comments->add($comment)`, non vengono modificati: PHPStan li segnala.

Una colonna la cui proprietà non ha tipo non viene convertita: esegui prima il set `doctrineCodeQuality` di Rector, che aggiunge i tipi.

## Connettersi allo stesso database

Eyrie legge lo stesso `DATABASE_URL` di Doctrine in Symfony. Un URL scritto per Doctrine, come `postgresql://app:secret@127.0.0.1:5432/app?serverVersion=16&charset=utf8`, viene accettato, ma la sua query string viene ignorata: `serverVersion` serve solo a riconoscere MariaDB, e `charset`, `sslmode` e le altre opzioni non hanno alcun effetto. Vedi [URL di connessione](configuration.md#url-di-connessione).

## Verificare il risultato

`eyrie:schema:check` confronta le entità con il database ([migrazioni](migrations.md)). Due differenze sono normali:

- **Un indice con una condizione** viene creato di nuovo: Eyrie lo riconosce dal proprio nome. Rimuovi quello precedente.
- **Una sequenza:** con DBAL 3, Doctrine leggeva gli identificatori da una sequenza, e la colonna non ha valore predefinito. Nulla lo segnala prima del primo `insert()`, che fallisce. Dichiara la sequenza:

```php
#[Column(default: "nextval('article_id_seq')")]
public private(set) int $id;
```

[naming]: https://www.doctrine-project.org/projects/doctrine-orm/en/current/reference/namingstrategy.html
[rector]: https://getrector.com
