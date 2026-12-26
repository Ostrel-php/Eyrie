---
title: Von Doctrine kommend
description: "Eine Anwendung von Doctrine auf Eyrie umstellen: die Entitäten, die Abfragen, die Repositorys, flush() und das Lazy Loading, auf denselben Tabellen."
source_blob: f774ed4eb560
---

Um die beiden ORMs vor der Wahl zu vergleichen, lies [Eyrie im Vergleich zu Doctrine](eyrie-vs-doctrine.md).

Eyrie arbeitet mit den Tabellen, die Doctrine erstellt hat. `eyrie-port` wandelt den Code einer Anwendung um, die Doctrine ORM 3 mit Attributen verwendet: Es erledigt den mechanischen Teil der Migration und listet auf, was übrig bleibt. Es beweist nicht, dass das Ergebnis gleichwertig ist: Prüfe es und führe deine Tests aus.

## Die Anwendung umwandeln

Committe zuerst deine Arbeit und installiere dann die Werkzeuge, die nur für die Umwandlung nötig sind. Behalte die Pakete von Doctrine bis zum Schluss:

```bash
composer require ostrel-php/eyrie
composer require --dev phpstan/phpstan rector/rector

vendor/bin/eyrie-port analyse   # prints what would be converted, and changes nothing
vendor/bin/eyrie-port convert   # changes the files
vendor/bin/eyrie-port report    # lists what is left to do, by file and line
```

Die Befehle lesen die Verzeichnisse von `autoload` und `autoload-dev` in der `composer.json`, die Templates von `templates/` und die Datenbank von `DATABASE_URL`. Um andere anzugeben: `vendor/bin/eyrie-port convert src lib --templates=views --database=mysql`. `convert` weigert sich zu laufen, wenn Änderungen nicht committet sind oder wenn Git eine der umzuwandelnden Dateien nicht kennt, damit `git diff` die Umwandlung zeigt, und nichts anderes. Die Verzeichnisse `vendor/`, `var/` und `node_modules/` des Projekts werden nicht gelesen.

`phpstan/phpstan-doctrine` und `phpstan/phpstan-symfony` werden verwendet, wenn sie installiert sind: Sie kennen mehr Typen, etwa die von `$container->get()`.

| Doctrine | Umgewandelt in |
|---|---|
| Mit Attributen gemappte Entitäten | [die von Eyrie](#die-entitäten) |
| `createQueryBuilder()`, `createQuery()`, auch wenn eine Abfrage in mehreren Methoden aufgebaut wird | [Closures](queries.md) |
| Ein Repository | eine Klasse, die die `Database` erhält, mit dem Trait `FindsEntities`, wenn ihr `find()`, `findBy()` oder `findOneBy()` verwendet wird |
| Ein injiziertes `EntityManagerInterface` oder eine `ManagerRegistry` | die `Database` |
| `persist()`, `remove()` und `flush()` | `insert()`, `delete()` und [`track()`](writes.md) mit `save()` für eine Entität, die geladen und dann geändert wurde |
| Eine Relation, die in PHP, in Twig, von einem Voter oder vom Serializer gelesen wird | [`include()`](relations.md#relationen-laden) in der Abfrage, die die Entität lädt, oder `#[MapEntity(include: [...])]` in einem Controller |
| `Collection` | ein Array |
| `$post->getAuthor() === $user` | ein Vergleich der Primärschlüssel: Jede Abfrage liefert ihre eigenen Objekte |
| `catch (OptimisticLockException $e)` | `catch (StaleEntityException $e)` |

## Das Ergebnis durchsehen

Der ursprüngliche Code bleibt in einem Kommentar über dem umgewandelten:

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

- **`@doctrine`** kennzeichnet jedes Original: Vergleiche, und entferne dann den Kommentar. Die Entitäten haben keinen, `git diff` zeigt sie.
- **`TODO eyrie:`** kennzeichnet, was abweichen kann, oder was unverändert blieb, mit dem Grund. Ein `flush()`, das nicht verstanden wird, bleibt stehen; eines, für das keine Änderung gefunden wurde, wird entfernt, mit diesem Kommentar.
- **Mehrere Entity Manager:** Code, der einen beim Namen nennt, etwa `getManager('archive')`, bleibt stehen. Ein Manager, der über den Namen seines Arguments injiziert wird, etwa `$archiveEntityManager`, sieht aus wie der Standard: Prüfe, dass er die richtige `Database` erhält.
- **`eyrie-port report`** listet diese Kommentare auf, die noch importierten Klassen von Doctrine und die zu ändernde Konfiguration.

Führe dann deinen Coding Standard, PHPStan mit [den Regeln von Eyrie](code-tools.md) und deine Tests aus.

## Das Lazy Loading aufzeichnen

Eine Relation, die nicht in `include()` steht, wirft beim Lesen einen `Error`. Die Umwandlung findet die Relationen, die der Code und die Templates lesen, aber zum Beispiel nicht die hinter einem Template-Namen in einer Variablen. Zeichne sie auf, während die Tests der Anwendung mit Doctrine laufen, vor der Umwandlung. `LazyLoadRecorder` ist eine [Middleware][middleware] von DBAL, die das DoctrineBundle registriert:

```yaml
# config/services.yaml
when@test:
    services:
        Eyrie\Bridge\Doctrine\LazyLoadRecorder:
            autoconfigure: true
            arguments: ['%kernel.project_dir%/var/eyrie-lazy-loads.jsonl']
```

`eyrie-port` liest `var/eyrie-lazy-loads.jsonl` oder die mit `--recorded` angegebene Datei. Die Datei enthält die Pfade deines Codes: Zeichne auf derselben Maschine auf, auf der du umwandelst, oder im selben Container. Weder das SQL noch die Werte werden aufgezeichnet. Entferne den Service vor der Umwandlung.

## Die Entitäten

`eyrie-port` wandelt die Entitäten mit einer Regel für [Rector][rector], 2.9.3 oder neuer, um. Sie kann auch allein laufen, um nur die Entitäten umzuwandeln:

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
- **Null:** Der Typ folgt der Spalte. Eine erforderliche Eigenschaft, die mit `null` begann, ist nun uninitialisiert, bis sie einen Wert hat. `eyrie-port` ändert den Code der Entität, der vorher noch `null` erwartet, etwa die Getter: `return $this->title ?? null;`.
- **Collections:** Sie werden zu Arrays, auch im Konstruktor. `#[ORM\OrderBy]` und `indexBy` werden zu den Argumenten [`orderBy:` und `indexBy:`](relations.md#sortierte-und-indizierte-collections) der Relation.
- **Andere Eigenschaften:** Eyrie mappt jede Eigenschaft. Diejenigen, die Doctrine ignorierte, erhalten `#[NotMapped]`.

## Was noch zu tun ist

In den Entitäten behält, was keine Entsprechung hat, sein Doctrine-Attribut mit den noch zu behandelnden Argumenten. Suche nach `ORM\`:

| Doctrine | Mit Eyrie |
|---|---|
| `cascade: ['persist']` | übergib jede Entität an [`insert()`](writes.md), das sie sortiert: `eyrie-port` erledigt das, danach kann das Argument entfernt werden |
| `cascade: ['remove']`, `orphanRemoval`, `onDelete` | die Fremdschlüssel der Datenbank behalten ihr `ON DELETE`; andernfalls lösche die Entitäten selbst: `eyrie-port` erledigt das dort, wo es `remove()` umwandelt |
| `fetch` | [`include()`](relations.md#relationen-laden), in jeder Abfrage |
| `#[OrderBy]` nach einer Assoziation, `indexBy` nach einer Assoziation oder einer Spalte, die null sein kann | die Collection ist nach Primärschlüssel sortiert: Sortiere das Array oder schreibe eine Abfrage |
| `repositoryClass` | eine eigene Klasse, die die `Database` erhält. `eyrie-port` entfernt das Argument |
| `#[PrePersist]` und die anderen Callbacks | der Konstruktor oder ein [Trigger](database.md) |
| ein Identifier-Generator | `Uuid::v7()` im Konstruktor |
| `simple_array` und deine eigenen Typen | ein als [JSON](types.md#json) gespeichertes `array` oder ein [Wertobjekt](types.md#wertobjekte) |
| Vererbung (`#[InheritanceType]`) | keine Entsprechung: Diese Entitäten werden nicht umgewandelt |

Im Rest der Anwendung:

| Doctrine | Mit Eyrie |
|---|---|
| Listener und Lifecycle-Callbacks | der Code, der die Entität schreibt, oder ein [Trigger](database.md) |
| `EntityType` in einem Formular | ein `ChoiceType`, der die Entitäten erhält, oder ein Data Transformer |
| Die Fixtures des DoctrineFixturesBundle | ein Befehl, der `insert()` aufruft |
| DAMADoctrineTestBundle | eine [nach jedem Test zurückgerollte Transaktion](testing.md#jeden-test-zurückrollen) |
| Natives SQL | [`fetchAll()`, `execute()` und `fromSql()`](database.md#rohes-sql) |
| Die Exceptions von DBAL, etwa `UniqueConstraintViolationException` | eine `\PDOException`, deren `errorInfo` sie unterscheidet |
| `DATE_DIFF()`, `INSTANCE OF`, eine DQL-Funktion der Anwendung | eine andere Abfrage oder [`fromSql()`](queries.md#entitäten-aus-rohem-sql) |

Die Regel allein ändert die Methoden nicht, die eine Collection verwenden, etwa `$this->comments->add($comment)`: PHPStan meldet sie.

Eine Spalte, deren Eigenschaft keinen Typ hat, wird nicht umgewandelt: Führe zuerst das Set `doctrineCodeQuality` von Rector aus, das die Typen hinzufügt.

## Die Konfiguration von Symfony

`eyrie-port` ändert die Konfiguration nicht. Von Hand:

- Installiere das [Bundle](symfony.md), das `DATABASE_URL` liest.
- Nenne den Provider in der `security.yaml` `eyrie` statt `entity`: Er hat dieselben `class` und `property`.
- Mit `auto_mapping` in der Validierung ist eine nicht geladene Relation für den Validator `null`, und er lehnt sie ab. Füge den Relationen der Entitäten `#[Assert\DisableAutoMapping]` hinzu.
- Entferne am Ende die `doctrine.yaml`, die Bundles und die Pakete von Doctrine, dann PHPStan und Rector, falls du sie vorher nicht verwendet hast.

## Mit derselben Datenbank verbinden

Eyrie liest in Symfony dieselbe `DATABASE_URL` wie Doctrine. Eine für Doctrine geschriebene URL, etwa `postgresql://app:secret@127.0.0.1:5432/app?serverVersion=16&charset=utf8`, wird akzeptiert, aber ihr Query-String wird ignoriert: `serverVersion` dient nur zur Erkennung von MariaDB, und `charset`, `sslmode` und die anderen Optionen haben keine Wirkung. Siehe [Verbindungs-URLs](configuration.md#verbindungs-urls).

## Das Ergebnis prüfen

`eyrie:schema:check` vergleicht die Entitäten mit der Datenbank ([Migrationen](migrations.md)). Drei Unterschiede sind normal:

- **Ein Index mit einer Bedingung** wird neu erstellt: Eyrie erkennt ihn an seinem eigenen Namen. Entferne den vorherigen.
- **Die Datumswerte von SQLite** werden in einem anderen Format gespeichert: Führe die Migration aus, die `eyrie:migrations:generate` schreibt und die sie umwandelt.
- **Eine Sequenz:** Mit DBAL 3 las Doctrine die Identifier aus einer Sequenz, und die Spalte hat keinen Standardwert. Nichts meldet das vor dem ersten `insert()`, das fehlschlägt. Deklariere die Sequenz:

```php
#[Column(default: "nextval('article_id_seq')")]
public private(set) int $id;
```

## Was zu erwarten ist

Zwei Anwendungen wurden am 26. Dezember 2026 umgewandelt, um das Werkzeug zu testen:

| | [Symfony Demo][demo] | [Der Shop des Benchmarks][shop] |
|---|---|---|
| PHP-Dateien | 46 | 9 |
| Umgewandelte Teile | 28 | 17 |
| Offene Punkte | 21, davon 5 in der Konfiguration | 10, davon 2 in der Konfiguration |
| Ergebnis, sobald die Punkte erledigt sind | ihre 54 Tests laufen ohne die Bundles von Doctrine durch | dieselben Antworten auf 156 Aufrufe und dieselben geschriebenen Zeilen wie mit Doctrine auf PostgreSQL |

Die Punkte von Symfony Demo waren ihre Fixtures, ein Formular-Transformer, eine Prüfung der DBAL-Plattform, ein Paginator, die Kaskaden, ein Test und die Erweiterung, die ihre Tests isoliert. Im Shop blieb eine Abfrage mit einer DQL-Funktion der Anwendung unverändert und wurde nicht verglichen.

[demo]: https://github.com/symfony/demo
[middleware]: https://www.doctrine-project.org/projects/doctrine-dbal/en/current/reference/architecture.html#middlewares
[naming]: https://www.doctrine-project.org/projects/doctrine-orm/en/current/reference/namingstrategy.html
[rector]: https://getrector.com
[shop]: https://github.com/Ostrel-php/Eyrie/tree/main/bench/shop
