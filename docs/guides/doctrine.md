---
title: Coming from Doctrine
description: "Convert an application from Doctrine to Eyrie: the entities, the queries, the repositories, flush() and the lazy loads, on the same tables."
---

To compare the two ORMs before choosing, read [Eyrie vs Doctrine](eyrie-vs-doctrine.md).

Eyrie works on the tables that Doctrine created. `eyrie-port` converts the code of an application that uses Doctrine ORM 3 with attributes: it does the mechanical part of the migration, and lists what is left. It does not prove that the result is equivalent: review it, and run your tests.

## Converting the application

Commit your work first, then install the tools, which are only needed for the conversion. Keep the packages of Doctrine until the end:

```bash
composer require ostrel-php/eyrie
composer require --dev phpstan/phpstan rector/rector

vendor/bin/eyrie-port analyse   # prints what would be converted, and changes nothing
vendor/bin/eyrie-port convert   # changes the files
vendor/bin/eyrie-port report    # lists what is left to do, by file and line
```

The commands read the directories of `autoload` and `autoload-dev` in `composer.json`, the templates of `templates/`, and the database of `DATABASE_URL`. To give others: `vendor/bin/eyrie-port convert src lib --templates=views --database=mysql`. `convert` refuses to run when changes are not committed, or when Git does not know one of the files to convert, so that `git diff` shows the conversion, and nothing else. The `vendor/`, `var/` and `node_modules/` directories of the project are not read.

`phpstan/phpstan-doctrine` and `phpstan/phpstan-symfony` are used when they are installed: they know more types, such as the ones of `$container->get()`.

| Doctrine | Converted to |
|---|---|
| Entities mapped with attributes | [the ones of Eyrie](#the-entities) |
| `createQueryBuilder()`, `createQuery()`, also when a query is built in several methods | [closures](queries.md) |
| A repository | a class that receives the `Database`, with the trait `FindsEntities` when its `find()`, `findBy()` or `findOneBy()` are used |
| An injected `EntityManagerInterface` or `ManagerRegistry` | the `Database` |
| `persist()`, `remove()` and `flush()` | `insert()`, `delete()`, and [`track()`](writes.md) with `save()` for an entity that was loaded, then changed |
| A relation read in PHP, in Twig, by a voter or by the serializer | [`include()`](relations.md#loading-relations) in the query that loads the entity, or `#[MapEntity(include: [...])]` in a controller |
| `Collection` | an array |
| `$post->getAuthor() === $user` | a comparison of the primary keys: each query gives its own objects |
| `catch (OptimisticLockException $e)` | `catch (StaleEntityException $e)` |

## Reviewing the result

The original code stays above the converted one, in a comment:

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

- **`@doctrine`** marks each original: compare, then remove the comment. The entities have none, `git diff` shows them.
- **`TODO eyrie:`** marks what may differ, or what was left as it was, with the reason. A `flush()` that is not understood is left; one for which no change was found is removed, with this comment.
- **Several entity managers:** the code that names one, such as `getManager('archive')`, is left. A manager injected by the name of its argument, such as `$archiveEntityManager`, looks like the default one: check that it receives the right `Database`.
- **`eyrie-port report`** lists these comments, the classes of Doctrine that are still imported, and the configuration to change.

Then run your coding standard, PHPStan with [the rules of Eyrie](code-tools.md), and your tests.

## Recording the lazy loads

A relation that is not in `include()` throws an `Error` when it is read. The conversion finds the relations that the code and the templates read, but not the ones behind a template name in a variable, for instance. Record them while the tests of the application run with Doctrine, before converting. `LazyLoadRecorder` is a [middleware][middleware] of DBAL, which DoctrineBundle registers:

```yaml
# config/services.yaml
when@test:
    services:
        Eyrie\Bridge\Doctrine\LazyLoadRecorder:
            autoconfigure: true
            arguments: ['%kernel.project_dir%/var/eyrie-lazy-loads.jsonl']
```

`eyrie-port` reads `var/eyrie-lazy-loads.jsonl`, or the file given with `--recorded`. The file has the paths of your code: record and convert on the same machine, or in the same container. Neither the SQL nor the values are recorded. Remove the service before converting.

## The entities

`eyrie-port` converts the entities with a rule for [Rector][rector], 2.9.3 or later. It can also run alone, to convert only the entities:

```php
// rector.php
use Eyrie\Bridge\Rector\DoctrineEntityRector;
use Rector\Config\RectorConfig;

return RectorConfig::configure()
    ->withPaths([__DIR__.'/src/Entity'])
    ->withRules([DoctrineEntityRector::class])
    ->withImportNames(removeUnusedImports: true);
```

Keep `doctrine/orm` installed while it runs, and convert the entities that refer to each other at the same time. Then run your coding standard.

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

- **Columns:** they keep their names and their types. A column without an explicit `name` gets the name that Doctrine gives it with its `underscore` [naming strategy][naming], which the Symfony recipe of Doctrine sets: `createdAt` is stored in `created_at`, and the class `BlogPost` in the table `blog_post`. Eyrie names columns and tables in snake case by default too, so these names need no attribute. A `name` given to `ORM\Column` or `ORM\Table` is kept.
- **Visibility:** a closure reads the properties, so `private` becomes `public private(set)`. Only the class can still write them.
- **Null:** the type follows the column. A required property that started at `null` is now uninitialized until it has a value. `eyrie-port` changes the code of the entity that still expects `null` before that, such as the getters: `return $this->title ?? null;`.
- **Collections:** they become arrays, also in the constructor. `#[ORM\OrderBy]` and `indexBy` become the [`orderBy:` and `indexBy:`](relations.md#ordered-and-indexed-collections) arguments of the relation.
- **Other properties:** Eyrie maps every property. The ones that Doctrine ignored have `#[NotMapped]`.

## What is left to do

In the entities, what has no equivalent keeps its Doctrine attribute, with the arguments left to handle. Search for `ORM\`:

| Doctrine | With Eyrie |
|---|---|
| `cascade: ['persist']` | give every entity to [`insert()`](writes.md), which sorts them: `eyrie-port` does it, then the argument can be removed |
| `cascade: ['remove']`, `orphanRemoval`, `onDelete` | the foreign keys of the database keep their `ON DELETE`; otherwise, delete the entities yourself: `eyrie-port` does it where it converts `remove()` |
| `fetch` | [`include()`](relations.md#loading-relations), in each query |
| `#[OrderBy]` by an association, `indexBy` by an association or a column that can be null | the collection is ordered by primary key: sort the array, or write a query |
| `repositoryClass` | a class of yours, which receives the `Database`. `eyrie-port` removes the argument |
| `#[PrePersist]` and the other callbacks | the constructor, or a [trigger](database.md#raw-sql) |
| an identifier generator | `Uuid::v7()` in the constructor |
| `simple_array` and your own types | an `array` stored as [JSON](types.md#json), or a [value object](types.md#value-objects) |
| inheritance (`#[InheritanceType]`) | no equivalent: these entities are not converted |

In the rest of the application:

| Doctrine | With Eyrie |
|---|---|
| Listeners and lifecycle callbacks | the code that writes the entity, or a [trigger](database.md#raw-sql) |
| `EntityType` in a form | a `ChoiceType` that receives the entities, or a data transformer |
| The fixtures of DoctrineFixturesBundle | a command that calls `insert()` |
| DAMADoctrineTestBundle | a [transaction rolled back after each test](testing.md#rolling-back-each-test) |
| Native SQL | [`fetchAll()`, `execute()` and `fromSql()`](database.md#raw-sql) |
| The exceptions of DBAL, such as `UniqueConstraintViolationException` | a `\PDOException`, whose `errorInfo` tells them apart |
| `DATE_DIFF()`, `INSTANCE OF`, a DQL function of the application | another query, or [`fromSql()`](queries.md#entities-from-raw-sql) |

The rule alone does not change the methods that use a collection, such as `$this->comments->add($comment)`: PHPStan reports them.

A column whose property has no type is not converted: run the `doctrineCodeQuality` set of Rector first, which adds the types.

## The configuration of Symfony

`eyrie-port` does not change the configuration. By hand:

- Install the [bundle](symfony.md), which reads `DATABASE_URL`.
- In `security.yaml`, name the provider `eyrie` instead of `entity`: it has the same `class` and `property`.
- With `auto_mapping` in the validation, a relation that is not loaded is `null` for the validator, which refuses it. Add `#[Assert\DisableAutoMapping]` to the relations of the entities.
- At the end, remove `doctrine.yaml`, the bundles and the packages of Doctrine, then PHPStan and Rector if you did not use them before.

## Connecting to the same database

Eyrie reads the same `DATABASE_URL` as Doctrine in Symfony. A URL written for Doctrine, such as `postgresql://app:secret@127.0.0.1:5432/app?serverVersion=16&charset=utf8`, is accepted, but its query string is ignored: `serverVersion` only serves to recognize MariaDB, and `charset`, `sslmode` and the other options have no effect. See [Connection URLs](configuration.md#connection-urls).

## Checking the result

`eyrie:schema:check` compares the entities with the database ([migrations](migrations.md)). Three differences are normal:

- **An index with a condition** is created again: Eyrie recognizes it by its own name. Remove the previous one.
- **The dates of SQLite** are stored in another format: run the migration that `eyrie:migrations:generate` writes, which converts them.
- **A sequence:** with DBAL 3, Doctrine read the identifiers from a sequence, and the column has no default value. Nothing reports it before the first `insert()`, which fails. Declare the sequence:

```php
#[Column(default: "nextval('article_id_seq')")]
public private(set) int $id;
```

## What to expect

Two applications were converted to test the tool, on December 26, 2026:

| | [Symfony Demo][demo] | [The shop of the benchmark][shop] |
|---|---|---|
| PHP files | 46 | 9 |
| Parts converted | 28 | 17 |
| Points left | 21, of which 5 in the configuration | 10, of which 2 in the configuration |
| Result, once the points are handled | its 54 tests pass without the bundles of Doctrine | the same answers to 156 calls, and the same rows written, as with Doctrine on PostgreSQL |

The points of Symfony Demo were its fixtures, a form transformer, a check of the DBAL platform, a paginator, the cascades, one test, and the extension that isolates its tests. In the shop, a query with a DQL function of the application was left, and was not compared.

[demo]: https://github.com/symfony/demo
[middleware]: https://www.doctrine-project.org/projects/doctrine-dbal/en/current/reference/architecture.html#middlewares
[naming]: https://www.doctrine-project.org/projects/doctrine-orm/en/current/reference/namingstrategy.html
[rector]: https://getrector.com
[shop]: https://github.com/Ostrel-php/Eyrie/tree/main/bench/shop
