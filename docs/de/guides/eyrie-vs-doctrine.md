---
title: Eyrie im Vergleich zu Doctrine
description: Was jedes ORM bietet, Funktion für Funktion, mit den gemessenen Unterschieden.
source_blob: 0e37ddc08627
---

Eyrie und Doctrine ORM mappen beide PHP-Objekte auf Tabellen, mit unterschiedlichen Designs. Eyrie schreibt Abfragen als PHP-Closures, schreibt explizit und versioniert die gespeicherten Prozeduren, Funktionen und Trigger mit dem Schema. Doctrine bringt eine Unit of Work, Vererbung, Events und mehr Datenbanken mit. Beide folgen der semantischen Versionierung: Eyrie seit 1.0, Doctrine ORM in seinen 3.x-Versionen. Diese Seite vergleicht sie, um dir bei der Wahl zu helfen; [Von Doctrine kommend](doctrine.md) zeigt, wie man eine Anwendung umwandelt.

Der Vergleich erfolgt mit Doctrine ORM 3.8, DBAL 4.6 und Migrations 3.9, anhand ihres Quellcodes und ihrer Dokumentation. Ein mit *Nicht geprüft* markierter Punkt wurde auf der Seite von Doctrine nicht überprüft.

## Auf einen Blick

**Nur in Eyrie:** Abfragen als PHP-Closures, geprüft von der IDE und PHPStan, PHP-Semantik für Null, ein mehrzeiliges `INSERT` pro Klasse, Upsert auf vier Datenbanken, Soft Delete und Mandanten, die bei Schreibvorgängen geprüft werden, gespeicherte Prozeduren, Funktionen und Trigger, die von den Migrationen generiert werden, typisierte Ergebnisse von `groupBy()`.

**Nur in Doctrine:** Unit of Work, Identity Map, Lazy Loading und Kaskaden, Vererbung von Entitäten, Lifecycle-Events und Listener, Ergebnis- und Second-Level-Caches, Down-Migrationen, SQL Server, Oracle und Db2.

## In Bildern

Der Mikro-Benchmark wurde am 25. Dezember 2026 mit `make bench` gemessen; der Shop aus `bench/shop` mit dem Workflow Benchmark auf einem Runner von GitHub Actions. Die [Benchmark-Seite][benchmark] beschreibt die Methode.

![Eine Abfrage schreiben: eine Closure gegenüber einem DQL-String](../../assets/comparison/eyrie-vs-doctrine-1-writing-queries.webp)

![Das an PostgreSQL gesendete SQL, um 1.000 Entitäten einzufügen](../../assets/comparison/eyrie-vs-doctrine-2-sql.webp)

![Mediane Zeiten des Mikro-Benchmarks](../../assets/comparison/eyrie-vs-doctrine-3-micro-benchmark.webp)

![Derselbe Symfony-Shop, mit jedem ORM geschrieben](../../assets/comparison/eyrie-vs-doctrine-4-symfony-app.webp)

![Optionale Filter: Closures gegenüber dem QueryBuilder](../../assets/comparison/eyrie-vs-doctrine-5-query-builder-filters.webp)

![Gruppieren: Closures gegenüber dem QueryBuilder](../../assets/comparison/eyrie-vs-doctrine-6-query-builder-group-by.webp)

![Mandanten und Soft Delete: Attribute gegenüber einem SQLFilter](../../assets/comparison/eyrie-vs-doctrine-7-soft-delete-and-tenants.webp)

![Einen Feed importieren: upsert() gegenüber find, persist und flush](../../assets/comparison/eyrie-vs-doctrine-8-upsert.webp)

## Funktion für Funktion

*Ja*: unterstützt. *Eingeschränkt*: unterstützt, mit den genannten Einschränkungen. *Nur rohes SQL*: mit von Hand geschriebenem SQL möglich. *Erweiterung*: in einem separaten Paket. *Nein*: nicht unterstützt. *Geplant*: in einem ADR beschlossen, nicht veröffentlicht. *Nicht geprüft*: nicht überprüft.

### Abfragen schreiben

| Funktion | Eyrie | Doctrine |
|---|---|---|
| Abfragen als PHP-Closures | **Ja**: Das Kerndesign: automatisch vervollständigt, refaktorierbar, typgeprüft | **Nein**: DQL-Strings oder ein QueryBuilder aus Strings |
| Abfragesprache in Strings | **Nein**: Bewusst abgelehnt (ADR 0003) | **Ja**: DQL: SELECT, UPDATE, DELETE (kein INSERT) |
| Fluent Query Builder | **Ja**: Unveränderliche `Query`, als Basis wiederverwendbar | **Ja**: ORM-QueryBuilder mit `Expr`; DBAL-QueryBuilder auf SQL-Ebene |
| Repositories, `findBy()`, Criteria | **Eingeschränkt**: Keine Basisklasse: eine eigene Klasse, die `Database` erhält | **Ja**: `find`, `findBy`, `findOneBy`, magische Finder, `matching()` |
| Fehler in einer Abfrage | **Ja**: Nicht übersetzbarer Code löst eine Exception mit Datei und Zeile aus; PHPStan-Regel | **Eingeschränkt**: DQL wird beim Ausführen der Abfrage geparst; phpstan-doctrine prüft es statisch |
| NULL-Vergleiche | **Ja**: PHP-Semantik: `!==` trifft auch auf `NULL` zu | **Eingeschränkt**: SQL-Semantik: `IS NULL` selbst schreiben |
| Textfunktionen | **Ja**: `str_contains`, `str_starts_with`, `strtolower`, `mb_substr`, `trim`... | **Ja**: `CONCAT`, `LOWER`, `SUBSTRING`, `LOCATE`, `TRIM`... |
| Escaping für `LIKE` | **Ja**: `%` und `_` werden automatisch maskiert | **Eingeschränkt**: Von Hand, mit `LIKE ... ESCAPE` |
| Datumsfunktionen | **Ja**: `modify()`, `diff()->days`, `format()`, `setTimezone()` | **Eingeschränkt**: `DATE_ADD`, `DATE_SUB`, `DATE_DIFF`; Formatierung erfordert eine eigene Funktion |
| Eigene SQL-Funktionen in Abfragen | **Ja**: `#[SqlFunction]` an einer PHP-Methode | **Ja**: Eigene DQL-Funktionen: eine Klasse `FunctionNode`, dann Registrierung |
| Pipe-Operator, partielle Anwendung | **Ja**: `\|>` aus PHP 8.5 und partielle Anwendung aus PHP 8.6 | **Nein** |
| Projektion in DTOs | **Ja**: `select(fn => new Dto(...))`, benannte Argumente | **Ja**: `SELECT NEW Dto(...)`, `NEW NAMED`, verschachtelt |
| Aggregate | **Ja**: `count`, `any`, `sum`, `average`, `min`, `max` | **Ja**: `COUNT`, `SUM`, `AVG`, `MIN`, `MAX`, `BIT_AND`, `BIT_OR` |
| Gruppieren | **Ja**: `groupBy(key, fn)` in typisierte Objekte; `HAVING` über `where()` | **Ja**: `GROUP BY`, `HAVING`; Zeilen kommen als Arrays zurück |
| Bedingungen auf Collections | **Ja**: `array_any`, `array_all`, `count()` auf Relationen | **Ja**: `EXISTS`, `MEMBER OF`, `SIZE`, `IS EMPTY` |
| Unterabfragen | **Ja**: In Bedingungen: `any()`, Aggregate, `IN (SELECT ...)` | **Ja**: In `WHERE`, `HAVING`, `SELECT`; nicht in `FROM` |
| Joins ohne Relation | **Nein**: Nur korrelierte Unterabfragen | **Ja**: Entity-Joins mit `ON` |
| UNION, CTE, Fensterfunktionen | **Mit Einschränkungen**: im SQL von `fromSql()`, das Entitäten zurückgibt | **Mit Einschränkungen**: nicht in DQL; `UNION` und CTE im QueryBuilder von DBAL |
| Filtern und Sortieren nach Pfad | **Ja**: `wherePath()`, `orderByPath()`, gegen das Mapping geprüft | **Ja**: Strings im QueryBuilder |
| Das SQL anzeigen | **Ja**: `toSql()` | **Ja**: `getSQL()` |
| Rohes SQL | **Ja**: `fromSql()`: eine Abfrage auf Entitäten, gefiltert wie die anderen; `fetchAll()`, `iterate()`, `execute()`: Zeilen | **Ja**: `NativeQuery` mit `ResultSetMapping` hydriert Entitäten; DBAL-Verbindung |
| Hydration-Modi | **Eingeschränkt**: Entitäten, DTOs, Skalare oder Arrays, gewählt über `select()` | **Ja**: Objekt, Array, Skalar, einzelner Skalar, Skalarspalte, eigene Hydratoren |

### Lesen

| Funktion | Eyrie | Doctrine |
|---|---|---|
| Streaming großer Ergebnisse | **Ja**: `foreach` in Blöcken von 1.000 mit einem PostgreSQL-Cursor, Relationen pro Block eingeschlossen | **Eingeschränkt**: `toIterable()`: keine per Fetch-Join geladenen Collections, der Treiber kann puffern |
| Offset-Paginierung | **Ja**: `skip()`, `take()` | **Ja**: `OffsetPaginator` (3.7), `setFirstResult()` |
| Keyset-Paginierung | **Ja**: `page(20, $cursor)`, Cursor für nächste und vorherige Seite | **Ja**: `CursorPaginator` (3.7) |
| Pessimistische Sperren | **Ja**: `forUpdate()`, `forShare()`, `skipLocked`, `noWait` mit `LockNotAvailableException` | **Eingeschränkt**: Lese- und Schreibsperren; `SKIP LOCKED` nur im DBAL-QueryBuilder |
| Optimistische Sperren | **Ja**: `#[Version]` (Integer) | **Ja**: `#[Version]` |
| Globale Filter | **Ja**: `filtered()` mit einer `Filter`-Closure, auch in Joins und Unterabfragen | **Ja**: `SQLFilter`, SQL-Strings, die jeder Abfrage hinzugefügt werden |
| Soft Delete | **Ja**: `#[SoftDelete]`: in Abfragen, Collections und Unterabfragen ausgeblendet, `withDeleted()`, `restore()` | **Erweiterung**: Ein `SQLFilter` oder die SoftDeleteable-Erweiterung von Gedmo |
| Mandantenfähigkeit | **Ja**: `#[Tenant]`, `forTenant()`: Abfragen, Joins und Schreibvorgänge geprüft; ein vergessener Mandant löst eine Exception aus | **Eingeschränkt**: Ein `SQLFilter` für Abfragen; `persist()` und `flush()` werden nicht geprüft |

### Mapping

| Funktion | Eyrie | Doctrine |
|---|---|---|
| PHP-Attribute | **Ja** | **Ja** |
| XML- oder PHP-Mapping | **Nein** | **Ja**: XML und PHP; YAML und Annotationen in 3.0 entfernt |
| Standardmäßig gemappte Eigenschaften | **Ja**: `#[NotMapped]`, um eine auszulassen | **Nein**: Jedes Feld deklariert seine `#[Column]` |
| Typen aus PHP-Typen | **Ja**: Keine Typregistrierung | **Ja**: `TypedFieldMapper` |
| Backed Enums | **Ja** | **Ja**: Native `ENUM`-Spalte auch unter MySQL und MariaDB |
| Eigene Typen | **Eingeschränkt**: Wertobjekte: `fromString()`/`__toString()` oder `#[ValueObject]` | **Ja**: Eigene DBAL-Typen |
| JSON | **Ja**: `array` zu `JSONB` oder `JSON`; innere Änderungen werden verfolgt | **Ja**: `json`, `jsonb`, `json_object`; keine JSON-Operatoren in DQL |
| Embeddables | **Ja**: Mehrspaltiges `#[ValueObject]`, verschachtelt, nullbar, als Ganzes verglichen | **Ja**: `#[Embeddable]` |
| Vererbung von Entitäten | **Nein**: Kein Single Table, Joined oder Mapped Superclass | **Ja**: Single Table, Joined, Mapped Superclass |
| Zusammengesetzte Primärschlüssel | **Ja**: Eine Relation kann Teil des Schlüssels sein | **Ja** |
| Generierung von Identifiern | **Eingeschränkt**: Identity, SQL-Standardwert oder ein in PHP gesetzter Wert | **Ja**: `AUTO`, `IDENTITY`, `SEQUENCE`, `CUSTOM` |
| Generierte Spalten | **Ja**: `#[Generated]`, nach jedem Schreibvorgang zurückgelesen | **Ja**: `generated`, `insertable`, `updatable`, zurückgelesen |
| Lazy Objects von PHP 8.4 | **Ja**: Für `reference()` | **Ja**: `enableNativeLazyObjects()` |
| Property Hooks | **Eingeschränkt**: Beim Laden und Schreiben nicht ausgeführt: der Rohwert wird verwendet | **Eingeschränkt**: Nur mit nativen Lazy Objects |

### Relationen

| Funktion | Eyrie | Doctrine |
|---|---|---|
| Many-to-one, One-to-many, One-to-one, Many-to-many | **Ja** | **Ja**: Unidirektional oder bidirektional |
| Lazy Loading | **Nein**: Eine nicht geladene Relation ist uninitialisiert und löst beim Lesen eine Exception aus | **Ja**: Lazy Ghosts, `EXTRA_LAZY`-Collections |
| Eager Loading | **Ja**: `include()` pro Abfrage, verkettet; Collections in einer zweiten Abfrage | **Ja**: Fetch-Joins, `fetch: EAGER` in Blöcken |
| Kaskaden, Orphan Removal | **Nein**: `insert()` sortiert verknüpfte Entitäten; die Datenbank behält ihr `ON DELETE` | **Ja**: `persist`, `remove`, `refresh`, `detach`, `orphanRemoval` |
| Sortierte Collections | **Ja**: `orderBy:` auf `#[ReferencedBy]` und `#[LinkedBy]` | **Ja**: `#[OrderBy]` |
| Indizierte Collections | **Ja**: `indexBy:` auf `#[ReferencedBy]` und `#[LinkedBy]` | **Ja**: `indexBy`, `INDEX BY` |

### Schreiben

| Funktion | Eyrie | Doctrine |
|---|---|---|
| Unit of Work, Identity Map | **Nein**: Bewusst: Lesevorgänge werden nicht verfolgt | **Ja** |
| Wie Änderungen gespeichert werden | **Ja**: Explizites `insert()`, `update()`, `delete()` | **Ja**: `persist()`, `remove()`, dann `flush()` |
| Mehrere Entitäten auf einmal | **Ja**: Ein Aufruf schreibt alle oder keine, in einer Transaktion | **Ja**: `flush()` läuft in einer Transaktion |
| Änderungsverfolgung | **Ja**: Optional: `track()`, dann schreibt `save()` nur geänderte Spalten | **Ja**: Jede verwaltete Entität wird bei `flush()` verglichen, oder explizite Strategie |
| Viele Zeilen einfügen | **Ja**: Ein mehrzeiliges `INSERT` pro Klasse | **Nein**: Eine Anweisung pro Entität |
| Mengenbasiertes Aktualisieren und Löschen | **Ja**: Closures, eine Anweisung | **Ja**: DQL-`UPDATE`, `DELETE`; umgehen die Unit of Work und die Events |
| Upsert | **Ja**: `upsert()` und `insertMissing()` auf den vier Datenbanken, über Primärschlüssel oder `#[Unique]` | **Nein**: Bekannte Einschränkung |
| Referenz ohne Abfrage | **Ja**: `reference()` | **Ja**: `getReference()` |
| Many-to-many-Verknüpfungen | **Ja**: `link()`, `unlink()`, idempotent | **Ja**: Über die Collections und `flush()` |
| Transaktionen, Savepoints | **Ja**: `transaction()`, verschachtelte Savepoints | **Ja**: `wrapInTransaction()`, verschachtelte Savepoints |
| Refresh, Detach, Merge | **Nein**: Die Entität erneut laden | **Eingeschränkt**: `refresh()`, `detach()`; `merge()` in 3.0 entfernt |

### Events und Caching

| Funktion | Eyrie | Doctrine |
|---|---|---|
| Lifecycle-Callbacks | **Nein**: Der Konstruktor oder ein Datenbank-Trigger | **Ja**: `PrePersist`, `PostLoad`, `PreFlush`... |
| Listener und Subscriber | **Nein**: Nur `QueryLogger` | **Ja**: Event-Manager, Entity-Listener, `onFlush` |
| Cache für die Abfrageübersetzung | **Ja**: Closures einmal übersetzt: Speicher, dann opcache-Dateien | **Ja**: Metadaten- und Abfrage-Caches (PSR-6) |
| Ergebnis-Cache | **Nein** | **Ja** |
| Second-Level-Cache | **Nein** | **Erweiterung**: `doctrine/orm-plugin-second-level-cache` seit 3.8 |

### Schema und Migrationen

| Funktion | Eyrie | Doctrine |
|---|---|---|
| Schema aus den Entitäten | **Ja** | **Ja** |
| Eine Migration generieren | **Ja**: Ein `.sql`-Entwurf, mit der Datenbank abgeglichen; destruktive Schritte als Kommentare belassen | **Ja**: `migrations:diff`: eine PHP-Klasse mit `up()` und `down()` |
| Down-Migrationen | **Nein**: Nur vorwärts | **Ja**: `execute --down` |
| Migrationen ausführen | **Ja**: Transaktion pro Datei, Prüfsummen, Advisory Lock für gleichzeitige Deployments | **Ja**: `migrate`, `status`, `rollup`, Probelauf |
| Nicht transaktionale Migration | **Ja**: `-- eyrie: no-transaction` | **Ja**: `isTransactional()` |
| Das Schema in der CI prüfen | **Ja**: `eyrie:schema:check` | **Ja**: `orm:validate-schema` |
| Tabellen in Tests | **Ja**: `createTables()`, SQLite im Speicher | **Ja**: `SchemaTool` |

### Gespeicherter Code und Datenbankobjekte

| Funktion | Eyrie | Doctrine |
|---|---|---|
| Gespeicherte Prozeduren: erstellen und versionieren | **Ja**: `.sql`-Dateien, von den Migrationen ausgeführt und abgeglichen: PostgreSQL, MySQL, MariaDB | **Nur rohes SQL**: Rohes SQL in einer Migration, nicht abgeglichen |
| Eine gespeicherte Prozedur aufrufen | **Ja**: `call()`: Argumente nach Position oder Namen, `OUT` und `INOUT` nach Namen | **Nur rohes SQL**: `executeQuery('CALL ...')` oder eine `NativeQuery` |
| Gespeicherte Funktionen | **Ja**: Dieselben Dateien; `DROP` wird generiert, wenn sich der Rückgabetyp ändert | **Nur rohes SQL**: Rohes SQL in einer Migration |
| Eine Funktion abfragen, die Zeilen zurückgibt | **Eingeschränkt**: Nur PostgreSQL: `from(Class, function: ...)` | **Nur rohes SQL**: `NativeQuery` |
| Trigger | **Ja**: `#[Trigger]` an der Entität; MySQL und MariaDB ohne `when`, pro Anweisung oder truncate | **Nur rohes SQL**: Rohes SQL in einer Migration |
| Views | **Nein**: Von den Migrationen ignoriert | **Eingeschränkt**: Vom Schema-Manager erstellt und aufgelistet, nie abgeglichen |
| Sequenzen | **Nein**: Nur als Standardwert einer Spalte | **Ja**: Erstellt, verglichen und abgeglichen |
| Partielle Indizes | **Ja**: PostgreSQL und SQLite | **Eingeschränkt**: Nur PostgreSQL |
| Ausdrucksindizes, Indexmethoden | **Ja**: Ausdrücke unter PostgreSQL und MySQL; `using` unter PostgreSQL | **Nicht geprüft** |
| Index für Soft Delete und Mandanten | **Ja**: `(tenant, deleted_at)` wird von den Migrationen hinzugefügt | **Nein** |
| Check-Constraints | **Ja**: `#[Check]`, von den Migrationen erstellt und entfernt | **Nein**: rohes SQL in einer Migration |
| Spaltenkommentare | **Ja**: `comment:` auf den Spalten und der Tabelle | **Ja**: je nach Plattform |
| Zeichensatz und Kollation pro Spalte | **Eingeschränkt**: Über den SQL-Typ | **Ja** |
| Datenbankschemata (Namensräume) | **Nein** | **Eingeschränkt**: PostgreSQL und SQL Server |

### Datenbanken

| Funktion | Eyrie | Doctrine |
|---|---|---|
| PostgreSQL | **Ja**: Die Referenzdatenbank; Trigger benötigen 14+ | **Ja**: 10 und neuer |
| MySQL | **Ja**: 8.4 und 9.x | **Ja**: 5.7.9 und neuer |
| MariaDB | **Ja**: 10.11 bis 12.x | **Ja**: 10.4.3 und neuer |
| SQLite | **Ja**: 3.40 und neuer, STRICT-Tabellen; kein gespeicherter Code | **Ja**: 3.37.2 und neuer |
| SQL Server, Oracle, Db2 | **Nein** | **Ja** |
| MongoDB | **Geplant**: Document Mapper für 1.3 geplant (ADR 0025) | **Erweiterung**: Doctrine MongoDB ODM, ein eigenes Projekt |

### Laufzeitumgebungen und Werkzeuge

| Funktion | Eyrie | Doctrine |
|---|---|---|
| Worker-Modus von FrankenPHP | **Ja**: Kein Zustand pro Anfrage; verbindet sich nach Inaktivität oder Fehler neu | **Ja**: In bench/shop gemessen; Entity-Manager wird pro Anfrage zurückgesetzt |
| Symfony | **Ja**: Bundle, Flex-Rezept, Profiler-Panel, Cache-Warmup, Entitäten in Controllern, `UniqueEntity`, User Provider | **Ja**: DoctrineBundle, DoctrineMigrationsBundle |
| Laravel | **Ja**: Service Provider, Octane-tauglich, User Provider, Regeln `Unique` und `Exists` | **Erweiterung**: laravel-doctrine/orm, von Drittanbietern |
| PHPStan | **Ja**: Erweiterung, die den echten Übersetzer verwendet | **Erweiterung**: phpstan/phpstan-doctrine |
| Migration zwischen beiden | **Ja**: `eyrie-port` wandelt die Entitäten, die Abfragen, die Repositorys und `flush()` um; arbeitet mit den Tabellen von Doctrine | **Nicht geprüft** |
| Ein Interface für jede Exception | **Ja**: `EyrieException` | **Nicht geprüft** |
| API-Stabilität | **Ja**: 1.x: semantische Versionierung seit 1.0, Deprecations vor dem Entfernen | **Ja**: 3.x, semantische Versionierung |
| Lizenz | **Ja**: MPL-2.0 | **Ja**: MIT |

[benchmark]: https://github.com/Ostrel-php/Eyrie/blob/main/docs/benchmark.md
