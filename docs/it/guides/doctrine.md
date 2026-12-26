---
title: Venire da Doctrine
description: "Convertire un'applicazione da Doctrine a Eyrie: le entità, le query, i repository, flush() e i caricamenti lazy, sulle stesse tabelle."
source_blob: f774ed4eb560
---

Per confrontare i due ORM prima di scegliere, leggi [Eyrie vs Doctrine](eyrie-vs-doctrine.md).

Eyrie funziona sulle tabelle create da Doctrine. `eyrie-port` converte il codice di un'applicazione che usa Doctrine ORM 3 con gli attributi: svolge la parte meccanica della migrazione, ed elenca ciò che resta. Non dimostra che il risultato sia equivalente: rivedilo, ed esegui i tuoi test.

## Convertire l'applicazione

Fai prima un commit del tuo lavoro, poi installa gli strumenti, che servono solo per la conversione. Mantieni i pacchetti di Doctrine fino alla fine:

```bash
composer require ostrel-php/eyrie
composer require --dev phpstan/phpstan rector/rector

vendor/bin/eyrie-port analyse   # prints what would be converted, and changes nothing
vendor/bin/eyrie-port convert   # changes the files
vendor/bin/eyrie-port report    # lists what is left to do, by file and line
```

I comandi leggono le directory di `autoload` e `autoload-dev` in `composer.json`, i template di `templates/`, e il database di `DATABASE_URL`. Per indicarne altri: `vendor/bin/eyrie-port convert src lib --templates=views --database=mysql`. `convert` si rifiuta di partire quando ci sono modifiche senza commit, o quando Git non conosce uno dei file da convertire, in modo che `git diff` mostri la conversione, e nient'altro. Le directory `vendor/`, `var/` e `node_modules/` del progetto non vengono lette.

`phpstan/phpstan-doctrine` e `phpstan/phpstan-symfony` vengono usati quando sono installati: conoscono più tipi, come quelli di `$container->get()`.

| Doctrine | Convertito in |
|---|---|
| Le entità mappate con gli attributi | [quelle di Eyrie](#le-entità) |
| `createQueryBuilder()`, `createQuery()`, anche quando una query è costruita in più metodi | [closure](queries.md) |
| Un repository | una classe che riceve il `Database`, con il trait `FindsEntities` quando si usano i suoi `find()`, `findBy()` o `findOneBy()` |
| Un `EntityManagerInterface` o un `ManagerRegistry` iniettato | il `Database` |
| `persist()`, `remove()` e `flush()` | `insert()`, `delete()`, e [`track()`](writes.md) con `save()` per un'entità caricata e poi modificata |
| Una relazione letta in PHP, in Twig, da un voter o dal serializer | [`include()`](relations.md#caricare-le-relazioni) nella query che carica l'entità, o `#[MapEntity(include: [...])]` in un controller |
| `Collection` | un array |
| `$post->getAuthor() === $user` | un confronto delle chiavi primarie: ogni query fornisce i propri oggetti |
| `catch (OptimisticLockException $e)` | `catch (StaleEntityException $e)` |

## Rivedere il risultato

Il codice originale resta sopra quello convertito, in un commento:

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

- **`@doctrine`** contrassegna ogni originale: confronta, poi rimuovi il commento. Le entità non ne hanno, `git diff` le mostra.
- **`TODO eyrie:`** contrassegna ciò che può essere diverso, o ciò che è stato lasciato com'era, con il motivo. Un `flush()` che non viene compreso resta al suo posto; quello per cui non è stata trovata alcuna modifica viene rimosso, con questo commento.
- **Più entity manager:** il codice che ne nomina uno, come `getManager('archive')`, resta al suo posto. Un manager iniettato tramite il nome del suo argomento, come `$archiveEntityManager`, somiglia a quello predefinito: controlla che riceva la `Database` giusta.
- **`eyrie-port report`** elenca questi commenti, le classi di Doctrine ancora importate, e la configurazione da cambiare.

Poi esegui il tuo coding standard, PHPStan con [le regole di Eyrie](code-tools.md), e i tuoi test.

## Registrare i caricamenti lazy

Una relazione che non è in `include()` lancia un `Error` quando viene letta. La conversione trova le relazioni lette dal codice e dai template, ma non quelle dietro a un nome di template in una variabile, per esempio. Registrale mentre i test dell'applicazione girano con Doctrine, prima di convertire. `LazyLoadRecorder` è un [middleware][middleware] di DBAL, che DoctrineBundle registra:

```yaml
# config/services.yaml
when@test:
    services:
        Eyrie\Bridge\Doctrine\LazyLoadRecorder:
            autoconfigure: true
            arguments: ['%kernel.project_dir%/var/eyrie-lazy-loads.jsonl']
```

`eyrie-port` legge `var/eyrie-lazy-loads.jsonl`, o il file indicato con `--recorded`. Il file contiene i percorsi del tuo codice: registra e converti sulla stessa macchina, o nello stesso container. Né l'SQL né i valori vengono registrati. Rimuovi il servizio prima di convertire.

## Le entità

`eyrie-port` converte le entità con una regola per [Rector][rector], 2.9.3 o successiva. Può anche essere eseguita da sola, per convertire solo le entità:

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
- **Null:** il tipo segue la colonna. Una proprietà obbligatoria che partiva da `null` è ora non inizializzata finché non ha un valore. `eyrie-port` modifica il codice dell'entità che si aspetta ancora `null` prima di allora, come i getter: `return $this->title ?? null;`.
- **Collezioni:** diventano array, anche nel costruttore. `#[ORM\OrderBy]` e `indexBy` diventano gli argomenti [`orderBy:` e `indexBy:`](relations.md#collezioni-ordinate-e-indicizzate) della relazione.
- **Altre proprietà:** Eyrie mappa ogni proprietà. Quelle che Doctrine ignorava hanno `#[NotMapped]`.

## Cosa resta da fare

Nelle entità, ciò che non ha equivalente mantiene il suo attributo Doctrine, con gli argomenti da gestire. Cerca `ORM\`:

| Doctrine | Con Eyrie |
|---|---|
| `cascade: ['persist']` | passa ogni entità a [`insert()`](writes.md), che le ordina: `eyrie-port` lo fa, poi l'argomento può essere rimosso |
| `cascade: ['remove']`, `orphanRemoval`, `onDelete` | le chiavi esterne del database mantengono il loro `ON DELETE`; altrimenti, elimina tu le entità: `eyrie-port` lo fa dove converte `remove()` |
| `fetch` | [`include()`](relations.md#caricare-le-relazioni), in ogni query |
| `#[OrderBy]` su un'associazione, `indexBy` su un'associazione o su una colonna che può essere nulla | la collezione è ordinata per chiave primaria: ordina l'array, o scrivi una query |
| `repositoryClass` | una tua classe, che riceve il `Database`. `eyrie-port` rimuove l'argomento |
| `#[PrePersist]` e le altre callback | il costruttore, o un [trigger](database.md) |
| un generatore di identificatori | `Uuid::v7()` nel costruttore |
| `simple_array` e i tuoi tipi | un `array` salvato come [JSON](types.md#json), o un [oggetto valore](types.md#oggetti-valore) |
| ereditarietà (`#[InheritanceType]`) | nessun equivalente: queste entità non vengono convertite |

Nel resto dell'applicazione:

| Doctrine | Con Eyrie |
|---|---|
| I listener e le callback del ciclo di vita | il codice che scrive l'entità, o un [trigger](database.md) |
| `EntityType` in un form | un `ChoiceType` che riceve le entità, o un data transformer |
| Le fixture di DoctrineFixturesBundle | un comando che chiama `insert()` |
| DAMADoctrineTestBundle | una [transazione annullata dopo ogni test](testing.md#annullare-ogni-test) |
| SQL nativo | [`fetchAll()`, `execute()` e `fromSql()`](database.md#sql-grezzo) |
| Le eccezioni di DBAL, come `UniqueConstraintViolationException` | una `\PDOException`, il cui `errorInfo` permette di distinguerle |
| `DATE_DIFF()`, `INSTANCE OF`, una funzione DQL dell'applicazione | un'altra query, o [`fromSql()`](queries.md#entità-da-sql-grezzo) |

La regola da sola non modifica i metodi che usano una collezione, come `$this->comments->add($comment)`: PHPStan li segnala.

Una colonna la cui proprietà non ha tipo non viene convertita: esegui prima il set `doctrineCodeQuality` di Rector, che aggiunge i tipi.

## La configurazione di Symfony

`eyrie-port` non modifica la configurazione. A mano:

- Installa il [bundle](symfony.md), che legge `DATABASE_URL`.
- In `security.yaml`, chiama il provider `eyrie` invece di `entity`: ha gli stessi `class` e `property`.
- Con `auto_mapping` nella validazione, una relazione che non è caricata è `null` per il validatore, che la rifiuta. Aggiungi `#[Assert\DisableAutoMapping]` alle relazioni delle entità.
- Alla fine, rimuovi `doctrine.yaml`, i bundle e i pacchetti di Doctrine, poi PHPStan e Rector se non li usavi prima.

## Connettersi allo stesso database

Eyrie legge lo stesso `DATABASE_URL` di Doctrine in Symfony. Un URL scritto per Doctrine, come `postgresql://app:secret@127.0.0.1:5432/app?serverVersion=16&charset=utf8`, viene accettato, ma la sua query string viene ignorata: `serverVersion` serve solo a riconoscere MariaDB, e `charset`, `sslmode` e le altre opzioni non hanno alcun effetto. Vedi [URL di connessione](configuration.md#url-di-connessione).

## Verificare il risultato

`eyrie:schema:check` confronta le entità con il database ([migrazioni](migrations.md)). Tre differenze sono normali:

- **Un indice con una condizione** viene creato di nuovo: Eyrie lo riconosce dal proprio nome. Rimuovi quello precedente.
- **Le date di SQLite** sono salvate in un altro formato: esegui la migrazione scritta da `eyrie:migrations:generate`, che le converte.
- **Una sequenza:** con DBAL 3, Doctrine leggeva gli identificatori da una sequenza, e la colonna non ha valore predefinito. Nulla lo segnala prima del primo `insert()`, che fallisce. Dichiara la sequenza:

```php
#[Column(default: "nextval('article_id_seq')")]
public private(set) int $id;
```

## Cosa aspettarsi

Due applicazioni sono state convertite per provare lo strumento, il 26 dicembre 2026:

| | [Symfony Demo][demo] | [Il negozio del benchmark][shop] |
|---|---|---|
| File PHP | 46 | 9 |
| Parti convertite | 28 | 17 |
| Punti rimasti | 21, di cui 5 nella configurazione | 10, di cui 2 nella configurazione |
| Risultato, una volta gestiti i punti | i suoi 54 test passano senza i bundle di Doctrine | le stesse risposte a 156 chiamate, e le stesse righe scritte, che con Doctrine su PostgreSQL |

I punti di Symfony Demo erano le sue fixture, un transformer di un form, un controllo della piattaforma di DBAL, un paginatore, le cascade, un test, e l'estensione che isola i suoi test. Nel negozio, una query con una funzione DQL dell'applicazione è stata lasciata, e non è stata confrontata.

[demo]: https://github.com/symfony/demo
[middleware]: https://www.doctrine-project.org/projects/doctrine-dbal/en/current/reference/architecture.html#middlewares
[naming]: https://www.doctrine-project.org/projects/doctrine-orm/en/current/reference/namingstrategy.html
[rector]: https://getrector.com
[shop]: https://github.com/Ostrel-php/Eyrie/tree/main/bench/shop
