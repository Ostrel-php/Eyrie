---
title: Eyrie vs Doctrine
description: Cosa offre ciascun ORM, funzionalità per funzionalità, con le differenze misurate.
source_blob: 0e37ddc08627
---

Eyrie e Doctrine ORM mappano entrambi oggetti PHP su tabelle, con progettazioni diverse. Eyrie scrive le query come closure PHP, scrive in modo esplicito e versiona le procedure memorizzate, le funzioni e i trigger insieme allo schema. Doctrine offre una unit of work, l'ereditarietà, gli eventi e più database. Entrambi seguono il versionamento semantico: Eyrie dalla 1.0, Doctrine ORM nelle sue versioni 3.x. Questa pagina li confronta per aiutarti a scegliere; [Venire da Doctrine](doctrine.md) mostra come convertire un'applicazione.

Il confronto è fatto rispetto a Doctrine ORM 3.8, DBAL 4.6 e Migrations 3.9, a partire dal loro codice sorgente e dalla loro documentazione. Un punto marcato *Non verificato* non è stato verificato sul lato Doctrine.

## In sintesi

**Solo in Eyrie:** query come closure PHP verificate dall'IDE e da PHPStan, semantica null di PHP, una sola `INSERT` multiriga per classe, upsert su quattro database, soft delete e tenant verificati in scrittura, procedure memorizzate, funzioni e trigger generati dalle migrazioni, risultati di `groupBy()` tipizzati.

**Solo in Doctrine:** unit of work, identity map, lazy loading e cascate, ereditarietà delle entità, eventi del ciclo di vita e listener, cache dei risultati e di secondo livello, migrazioni down, SQL Server, Oracle e Db2.

## In immagini

Il micro-benchmark è stato misurato con `make bench` il 25 dicembre 2026; il negozio di `bench/shop` con il workflow Benchmark, su un runner di GitHub Actions. La [pagina del benchmark][benchmark] fornisce il metodo.

![Scrivere una query: una closure contro una stringa DQL](../../assets/comparison/eyrie-vs-doctrine-1-writing-queries.webp)

![L'SQL inviato a PostgreSQL per inserire 1.000 entità](../../assets/comparison/eyrie-vs-doctrine-2-sql.webp)

![Tempi mediani del micro-benchmark](../../assets/comparison/eyrie-vs-doctrine-3-micro-benchmark.webp)

![Lo stesso negozio Symfony scritto con ciascun ORM](../../assets/comparison/eyrie-vs-doctrine-4-symfony-app.webp)

![Filtri opzionali: closure contro il QueryBuilder](../../assets/comparison/eyrie-vs-doctrine-5-query-builder-filters.webp)

![Raggruppamento: closure contro il QueryBuilder](../../assets/comparison/eyrie-vs-doctrine-6-query-builder-group-by.webp)

![Tenant e soft delete: attributi contro un SQLFilter](../../assets/comparison/eyrie-vs-doctrine-7-soft-delete-and-tenants.webp)

![Importare un feed: upsert() contro find, persist e flush](../../assets/comparison/eyrie-vs-doctrine-8-upsert.webp)

## Funzionalità per funzionalità

*Sì*: supportato. *Con limiti*: supportato, con i limiti indicati. *Solo SQL grezzo*: possibile con SQL scritto a mano. *Estensione*: in un pacchetto separato. *No*: non supportato. *Pianificato*: deciso in un ADR, non rilasciato. *Non verificato*: non verificato.

### Scrivere query

| Funzionalità | Eyrie | Doctrine |
|---|---|---|
| Query come closure PHP | **Sì**: Il cuore della progettazione: autocompletamento, refactoring, verifica dei tipi | **No**: Stringhe DQL o un QueryBuilder di stringhe |
| Linguaggio di query in stringhe | **No**: Rifiutato per scelta progettuale (ADR 0003) | **Sì**: DQL: SELECT, UPDATE, DELETE (nessuna INSERT) |
| Query builder fluente | **Sì**: `Query` immutabile, riutilizzabile come base | **Sì**: QueryBuilder dell'ORM con `Expr`; QueryBuilder di DBAL a livello SQL |
| Repository, `findBy()`, Criteria | **Con limiti**: Nessuna classe base: una tua classe che riceve `Database` | **Sì**: `find`, `findBy`, `findOneBy`, finder magici, `matching()` |
| Errori in una query | **Sì**: Il codice non traducibile lancia un'eccezione con il suo file e la sua riga; regola PHPStan | **Con limiti**: DQL analizzato quando la query viene eseguita; phpstan-doctrine lo verifica staticamente |
| Confronti con NULL | **Sì**: Semantica di PHP: `!==` trova anche `NULL` | **Con limiti**: Semantica SQL: scrivi tu `IS NULL` |
| Funzioni sui testi | **Sì**: `str_contains`, `str_starts_with`, `strtolower`, `mb_substr`, `trim`... | **Sì**: `CONCAT`, `LOWER`, `SUBSTRING`, `LOCATE`, `TRIM`... |
| Escape di `LIKE` | **Sì**: `%` e `_` sottoposti a escape automaticamente | **Con limiti**: A mano, con `LIKE ... ESCAPE` |
| Funzioni sulle date | **Sì**: `modify()`, `diff()->days`, `format()`, `setTimezone()` | **Con limiti**: `DATE_ADD`, `DATE_SUB`, `DATE_DIFF`; la formattazione richiede una funzione personalizzata |
| Funzioni SQL personalizzate nelle query | **Sì**: `#[SqlFunction]` su un metodo PHP | **Sì**: Funzioni DQL personalizzate: una classe `FunctionNode`, poi la registrazione |
| Operatore pipe, applicazione parziale | **Sì**: `\|>` di PHP 8.5 e applicazione parziale di PHP 8.6 | **No** |
| Proiezione in DTO | **Sì**: `select(fn => new Dto(...))`, argomenti con nome | **Sì**: `SELECT NEW Dto(...)`, `NEW NAMED`, annidati |
| Aggregazioni | **Sì**: `count`, `any`, `sum`, `average`, `min`, `max` | **Sì**: `COUNT`, `SUM`, `AVG`, `MIN`, `MAX`, `BIT_AND`, `BIT_OR` |
| Group by | **Sì**: `groupBy(key, fn)` verso oggetti tipizzati; `HAVING` tramite `where()` | **Sì**: `GROUP BY`, `HAVING`; le righe vengono restituite come array |
| Condizioni sulle collezioni | **Sì**: `array_any`, `array_all`, `count()` sulle relazioni | **Sì**: `EXISTS`, `MEMBER OF`, `SIZE`, `IS EMPTY` |
| Sottoquery | **Sì**: Nelle condizioni: `any()`, aggregazioni, `IN (SELECT ...)` | **Sì**: In `WHERE`, `HAVING`, `SELECT`; non in `FROM` |
| Join senza relazione | **No**: Solo sottoquery correlate | **Sì**: Join di entità con `ON` |
| UNION, CTE, funzioni finestra | **Con limiti**: nell'SQL di `fromSql()`, che restituisce entità | **Con limiti**: non in DQL; `UNION` e CTE nel QueryBuilder di DBAL |
| Filtri e ordinamento per percorso | **Sì**: `wherePath()`, `orderByPath()`, verificati rispetto al mapping | **Sì**: Stringhe del QueryBuilder |
| Mostrare l'SQL | **Sì**: `toSql()` | **Sì**: `getSQL()` |
| SQL grezzo | **Sì**: `fromSql()`: una query su entità, filtrata come le altre; `fetchAll()`, `iterate()`, `execute()`: righe | **Sì**: `NativeQuery` con `ResultSetMapping` idrata entità; connessione DBAL |
| Modalità di idratazione | **Con limiti**: Entità, DTO, scalari o array, scelti da `select()` | **Sì**: Oggetto, array, scalare, scalare singolo, colonna scalare, idratatori personalizzati |

### Lettura

| Funzionalità | Eyrie | Doctrine |
|---|---|---|
| Streaming di risultati di grandi dimensioni | **Sì**: `foreach` a blocchi di 1.000 con un cursore PostgreSQL, relazioni incluse per blocco | **Con limiti**: `toIterable()`: nessuna collezione caricata con fetch join, il driver può bufferizzare |
| Paginazione per offset | **Sì**: `skip()`, `take()` | **Sì**: `OffsetPaginator` (3.7), `setFirstResult()` |
| Paginazione keyset | **Sì**: `page(20, $cursor)`, cursori successivo e precedente | **Sì**: `CursorPaginator` (3.7) |
| Lock pessimistici | **Sì**: `forUpdate()`, `forShare()`, `skipLocked`, `noWait` con `LockNotAvailableException` | **Con limiti**: Lock in lettura e scrittura; `SKIP LOCKED` solo nel QueryBuilder di DBAL |
| Lock ottimistici | **Sì**: `#[Version]` (intero) | **Sì**: `#[Version]` |
| Filtri globali | **Sì**: `filtered()` con una closure `Filter`, anche nei join e nelle sottoquery | **Sì**: `SQLFilter`, stringhe SQL aggiunte a ogni query |
| Soft delete | **Sì**: `#[SoftDelete]`: nascoste nelle query, nelle collezioni e nelle sottoquery, `withDeleted()`, `restore()` | **Estensione**: Un `SQLFilter`, o l'estensione SoftDeleteable di Gedmo |
| Multi-tenancy | **Sì**: `#[Tenant]`, `forTenant()`: query, join e scritture verificati; un tenant dimenticato lancia un'eccezione | **Con limiti**: Un `SQLFilter` sulle query; `persist()` e `flush()` non vengono verificati |

### Mapping

| Funzionalità | Eyrie | Doctrine |
|---|---|---|
| Attributi PHP | **Sì** | **Sì** |
| Mapping XML o PHP | **No** | **Sì**: XML e PHP; YAML e annotazioni rimossi nella 3.0 |
| Proprietà mappate per impostazione predefinita | **Sì**: `#[NotMapped]` per escluderne una | **No**: Ogni campo dichiara la sua `#[Column]` |
| Tipi dai tipi PHP | **Sì**: Nessun registro dei tipi | **Sì**: `TypedFieldMapper` |
| Backed enum | **Sì** | **Sì**: Colonna `ENUM` nativa anche su MySQL e MariaDB |
| Tipi personalizzati | **Con limiti**: Oggetti valore: `fromString()`/`__toString()` o `#[ValueObject]` | **Sì**: Tipi DBAL personalizzati |
| JSON | **Sì**: `array` verso `JSONB` o `JSON`; modifiche interne tracciate | **Sì**: `json`, `jsonb`, `json_object`; nessun operatore JSON in DQL |
| Embeddable | **Sì**: `#[ValueObject]` su più colonne, annidato, nullable, confrontato per intero | **Sì**: `#[Embeddable]` |
| Ereditarietà delle entità | **No**: Nessuna single table, joined o mapped superclass | **Sì**: Single table, joined, mapped superclass |
| Chiavi primarie composte | **Sì**: Una relazione può far parte della chiave | **Sì** |
| Generazione degli identificatori | **Con limiti**: Identity, valore predefinito SQL o un valore impostato in PHP | **Sì**: `AUTO`, `IDENTITY`, `SEQUENCE`, `CUSTOM` |
| Colonne generate | **Sì**: `#[Generated]`, rilette dopo ogni scrittura | **Sì**: `generated`, `insertable`, `updatable`, rilette |
| Lazy object di PHP 8.4 | **Sì**: Per `reference()` | **Sì**: `enableNativeLazyObjects()` |
| Property hook | **Con limiti**: Non eseguiti al caricamento e alla scrittura: viene usato il valore grezzo | **Con limiti**: Solo con i lazy object nativi |

### Relazioni

| Funzionalità | Eyrie | Doctrine |
|---|---|---|
| Many-to-one, one-to-many, one-to-one, many-to-many | **Sì** | **Sì**: Unidirezionali o bidirezionali |
| Lazy loading | **No**: Una relazione non caricata è non inizializzata e lancia un'eccezione quando viene letta | **Sì**: Lazy ghost, collezioni `EXTRA_LAZY` |
| Eager loading | **Sì**: `include()` per query, concatenato; collezioni in una seconda query | **Sì**: Fetch join, `fetch: EAGER` a blocchi |
| Cascata, rimozione degli orfani | **No**: `insert()` ordina le entità correlate; il database mantiene il suo `ON DELETE` | **Sì**: `persist`, `remove`, `refresh`, `detach`, `orphanRemoval` |
| Collezioni ordinate | **Sì**: `orderBy:` su `#[ReferencedBy]` e `#[LinkedBy]` | **Sì**: `#[OrderBy]` |
| Collezioni indicizzate | **Sì**: `indexBy:` su `#[ReferencedBy]` e `#[LinkedBy]` | **Sì**: `indexBy`, `INDEX BY` |

### Scrittura

| Funzionalità | Eyrie | Doctrine |
|---|---|---|
| Unit of work, identity map | **No**: Per scelta progettuale: le letture non vengono tracciate | **Sì** |
| Come vengono salvate le modifiche | **Sì**: `insert()`, `update()`, `delete()` espliciti | **Sì**: `persist()`, `remove()`, poi `flush()` |
| Più entità in una volta | **Sì**: Una chiamata le scrive tutte o nessuna, in una transazione | **Sì**: `flush()` viene eseguito in una transazione |
| Tracciamento delle modifiche | **Sì**: Facoltativo: `track()` poi `save()` scrive solo le colonne modificate | **Sì**: Ogni entità gestita confrontata al `flush()`, o politica esplicita |
| Inserire molte righe | **Sì**: Una sola `INSERT` multiriga per classe | **No**: Un'istruzione per entità |
| Aggiornamento ed eliminazione su insiemi | **Sì**: Closure, una sola istruzione | **Sì**: `UPDATE`, `DELETE` in DQL; aggirano la unit of work e gli eventi |
| Upsert | **Sì**: `upsert()` e `insertMissing()` sui quattro database, per chiave primaria o `#[Unique]` | **No**: Limitazione nota |
| Riferimento senza query | **Sì**: `reference()` | **Sì**: `getReference()` |
| Collegamenti many-to-many | **Sì**: `link()`, `unlink()`, idempotenti | **Sì**: Tramite le collezioni e `flush()` |
| Transazioni, savepoint | **Sì**: `transaction()`, savepoint annidati | **Sì**: `wrapInTransaction()`, savepoint annidati |
| Refresh, detach, merge | **No**: Ricarica l'entità | **Con limiti**: `refresh()`, `detach()`; `merge()` rimosso nella 3.0 |

### Eventi e cache

| Funzionalità | Eyrie | Doctrine |
|---|---|---|
| Callback del ciclo di vita | **No**: Il costruttore, o un trigger del database | **Sì**: `PrePersist`, `PostLoad`, `PreFlush`... |
| Listener e subscriber | **No**: Solo `QueryLogger` | **Sì**: Event manager, entity listener, `onFlush` |
| Cache della traduzione delle query | **Sì**: Closure tradotte una sola volta: memoria, poi file opcache | **Sì**: Cache dei metadati e delle query (PSR-6) |
| Cache dei risultati | **No** | **Sì** |
| Cache di secondo livello | **No** | **Estensione**: `doctrine/orm-plugin-second-level-cache` dalla 3.8 |

### Schema e migrazioni

| Funzionalità | Eyrie | Doctrine |
|---|---|---|
| Schema dalle entità | **Sì** | **Sì** |
| Generare una migrazione | **Sì**: Una bozza `.sql`, confrontata con il database; i passaggi distruttivi lasciati come commenti | **Sì**: `migrations:diff`: una classe PHP con `up()` e `down()` |
| Migrazioni down | **No**: Solo in avanti | **Sì**: `execute --down` |
| Eseguire le migrazioni | **Sì**: Una transazione per file, checksum, advisory lock per i deploy concorrenti | **Sì**: `migrate`, `status`, `rollup`, dry run |
| Migrazione non transazionale | **Sì**: `-- eyrie: no-transaction` | **Sì**: `isTransactional()` |
| Verificare lo schema in CI | **Sì**: `eyrie:schema:check` | **Sì**: `orm:validate-schema` |
| Tabelle nei test | **Sì**: `createTables()`, SQLite in memoria | **Sì**: `SchemaTool` |

### Codice memorizzato e oggetti del database

| Funzionalità | Eyrie | Doctrine |
|---|---|---|
| Procedure memorizzate: creare e versionare | **Sì**: File `.sql` eseguiti e confrontati dalle migrazioni: PostgreSQL, MySQL, MariaDB | **Solo SQL grezzo**: SQL grezzo in una migrazione, non confrontato |
| Chiamare una procedura memorizzata | **Sì**: `call()`: argomenti posizionali o con nome, `OUT` e `INOUT` per nome | **Solo SQL grezzo**: `executeQuery('CALL ...')` o una `NativeQuery` |
| Funzioni memorizzate | **Sì**: Stessi file; `DROP` generato quando il tipo restituito cambia | **Solo SQL grezzo**: SQL grezzo in una migrazione |
| Interrogare una funzione che restituisce righe | **Con limiti**: Solo PostgreSQL: `from(Class, function: ...)` | **Solo SQL grezzo**: `NativeQuery` |
| Trigger | **Sì**: `#[Trigger]` sull'entità; MySQL e MariaDB senza `when`, per istruzione o truncate | **Solo SQL grezzo**: SQL grezzo in una migrazione |
| Viste | **No**: Ignorate dalle migrazioni | **Con limiti**: Create ed elencate dallo schema manager, mai confrontate |
| Sequenze | **No**: Solo come valore predefinito di una colonna | **Sì**: Create, confrontate e differenziate |
| Indici parziali | **Sì**: PostgreSQL e SQLite | **Con limiti**: Solo PostgreSQL |
| Indici su espressioni, metodi di indice | **Sì**: Espressioni su PostgreSQL e MySQL; `using` su PostgreSQL | **Non verificato** |
| Indice per soft delete e tenant | **Sì**: `(tenant, deleted_at)` aggiunto dalle migrazioni | **No** |
| Vincoli di controllo | **Sì**: `#[Check]`, creati ed eliminati dalle migrazioni | **No**: SQL grezzo in una migrazione |
| Commenti delle colonne | **Sì**: `comment:` sulle colonne e sulla tabella | **Sì**: a seconda della piattaforma |
| Charset e collation per colonna | **Con limiti**: Tramite il tipo SQL | **Sì** |
| Schemi del database (namespace) | **No** | **Con limiti**: PostgreSQL e SQL Server |

### Database

| Funzionalità | Eyrie | Doctrine |
|---|---|---|
| PostgreSQL | **Sì**: Il database di riferimento; i trigger richiedono 14+ | **Sì**: 10 e successivi |
| MySQL | **Sì**: 8.4 e 9.x | **Sì**: 5.7.9 e successivi |
| MariaDB | **Sì**: Da 10.11 a 12.x | **Sì**: 10.4.3 e successivi |
| SQLite | **Sì**: 3.40 e successivi, tabelle STRICT; nessun codice memorizzato | **Sì**: 3.37.2 e successivi |
| SQL Server, Oracle, Db2 | **No** | **Sì** |
| MongoDB | **Previsto**: mapper di documenti previsto per la 1.3 (ADR 0025) | **Estensione**: Doctrine MongoDB ODM, un progetto separato |

### Runtime e strumenti

| Funzionalità | Eyrie | Doctrine |
|---|---|---|
| Modalità worker di FrankenPHP | **Sì**: Nessuno stato per richiesta; si riconnette dopo inattività o errore | **Sì**: Misurato in bench/shop; entity manager reimpostato a ogni richiesta |
| Symfony | **Sì**: bundle, ricetta Flex, pannello del profiler, preriscaldamento della cache, entità nei controller, `UniqueEntity`, provider di utenti | **Sì**: DoctrineBundle, DoctrineMigrationsBundle |
| Laravel | **Sì**: service provider, compatibile con Octane, provider di utenti, regole `Unique` ed `Exists` | **Estensione**: laravel-doctrine/orm, di terze parti |
| PHPStan | **Sì**: Estensione che usa il vero traduttore | **Estensione**: phpstan/phpstan-doctrine |
| Migrare dall'uno all'altro | **Sì**: `eyrie-port` converte le entità, le query, i repository e `flush()`; funziona sulle tabelle di Doctrine | **Non verificato** |
| Un'unica interfaccia per ogni eccezione | **Sì**: `EyrieException` | **Non verificato** |
| Stabilità dell'API | **Sì**: 1.x: versionamento semantico dalla 1.0, deprecazioni prima delle rimozioni | **Sì**: 3.x, versionamento semantico |
| Licenza | **Sì**: MPL-2.0 | **Sì**: MIT |

[benchmark]: https://github.com/Ostrel-php/Eyrie/blob/main/docs/benchmark.md
