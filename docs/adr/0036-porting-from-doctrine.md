# ADR 0036: Porting an application from Doctrine

- **Status:** Accepted
- **Date:** 2026-12-26
- **Version:** 1.2.0

## Context

`DoctrineEntityRector` converts the entities ([Coming from Doctrine](../guides/doctrine.md)). The rest of the application is ported by hand: the repositories, the injected entity managers, the query builders, the DQL, the calls to `flush()`, and the relations that Doctrine loads when they are read.

Two of these cannot be converted by looking at one file:

- **`flush()`** writes every managed entity that changed, wherever it was loaded or changed. Eyrie writes the entities that it receives.
- **Lazy loading:** `$article->author->name` works with Doctrine whatever the query. With Eyrie, a relation that is not in `include()` is uninitialized, and reading it throws an `Error`. The query and the reading are often in different files, and the reading is often in a template.

The goal is to do the mechanical part of a migration, and to show the developer what is left. The developer still reviews and tests the result: the tool does not prove that it is equivalent.

## What was tried

Four probes, on small samples:

| Question | Result |
|---|---|
| Can Doctrine parse a query without a database? | Yes: with a `serverVersion` in the configuration, `Query::getAST()` returned the tree of a query with a join, an `IN`, a `LIKE` and an `IS NULL`, for a server that does not exist |
| Can the calls and the writes of a whole project be collected, with their types? | Yes: a [collector][collectors] of PHPStan returned each call, property read and property write with its class, its method and its line, including a write two calls away from the `flush()` |
| Can the relations read by a template be found? | Yes: the [parser of Twig][twig] gives `a.author.name`, `a.comments\|length` and the variables of an `include`, with their lines |
| Can the lazy loads of a running application be recorded? | Yes: a [middleware][middleware] of DBAL told a query from the loading of an entity and of a collection, and gave the line that caused each one |

Not tried: the analysis that joins these facts, its speed on a large project, and its result on a real application.

## Options

### A. Rector rules only

One more rule for the repositories, one for the queries.

- **For:** the smallest addition, and one tool that the developer knows.
- **Against:** a rule of Rector sees one file at a time. `flush()` and lazy loading would be left to the developer, and they are the longest part of the work and the easiest to get wrong.

### B. An analysis of the project, then a conversion that reads it (chosen)

- **For:** the conversion knows what each `flush()` writes, and what is read from the result of each query.
- **Against:** two steps, and an analysis to write and maintain.

### C. A layer that imitates the `EntityManager` on top of Eyrie

- **For:** nothing to convert.
- **Against:** a unit of work and lazy loading are what Eyrie chose not to have ([ADR 0001](0001-positioning.md)). The application would never leave the layer.

## Decision

Option B, in the package `ostrel-php/eyrie`. PHPStan, Rector and Doctrine are only needed while porting.

### Commands

```bash
vendor/bin/eyrie-port analyse   # reads the project, changes nothing, prints what would be converted
vendor/bin/eyrie-port convert   # changes the files
vendor/bin/eyrie-port report    # lists what is left to do, by file and line
```

All the facts of the project are read before the first change, so the entities and the queries are converted in one run.

**Changed during the implementation:** the first version of this decision had Rector rules for the whole application, reading a file of facts. Only the entities are converted by Rector. The rest of the application is changed by one program, with the types of the expressions given by PHPStan and [php-parser][php-parser], which keeps the code that does not change as it was. A query built in several methods, or a `flush()` and the entity that it writes, are changed in several files at once, and a rule of Rector changes one file at a time.

`convert` refuses a Git working tree with changes that are not committed: `git diff` is how the result is reviewed.

### Three outcomes, never a silent guess

Each query, `flush()`, repository and injection is one of:

1. **Converted.**
2. **Converted, to check:** a comment `// TODO eyrie: ...` says what may differ.
3. **Left as it was:** the same comment gives the reason.

The report counts the first ones, and lists the last two, with the classes of Doctrine that are still imported and the configuration to change.

### The original code stays in a comment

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

- The comment is above the converted statement, or above the body of the method when several statements change.
- A `*/` in the original code is written `*\/`, so that it does not end the comment.
- `@doctrine` finds them all. The developer removes them.
- A second run skips the code that already has one.
- The entities have no such comment: every property changes, and `git diff` shows it.

### Queries

`createQueryBuilder()` and `createQuery()` are converted by one translator: the calls of the builder are read into DQL, Doctrine parses it, and its tree becomes closures.

| Doctrine | Eyrie |
|---|---|
| `where()`, `andWhere()`, `orWhere()`, `expr()` | `where()` |
| `:parameter` and `setParameter()` | the variable, captured by the closure |
| a join to an entity | the path: `$a->author->name` |
| a join to a collection, in a condition | `array_any()` |
| a join in the `SELECT` | `include()` |
| the same, with a condition on the joined collection | `include()` with `array_filter()`, and `array_any()` for an inner join |
| `SELECT NEW`, columns, aggregates, `groupBy()` | `select()`, `groupBy()`, `count()`, `sum()`... |
| `UPDATE` and `DELETE` | `update()` and `delete()` on the query |
| `getResult()`, `getOneOrNullResult()`, `getSingleScalarResult()` | `toList()`, `first()`, the aggregate |

**A query built in several steps** stays in several steps: `if ($status) { $qb->andWhere(...); }` becomes `if ($status) { $query = $query->where(...); }`. A query of Eyrie is immutable, so each step is assigned. A builder given to another method is followed when that method is in the project.

**Where the meaning differs**, the converted code keeps the one of Doctrine:

- **`<>`, `NOT IN` and `NOT LIKE` on a nullable column:** SQL leaves out the rows with `NULL`, and the `!==` of a closure keeps them: `&& $a->status !== null` is added.
- **`= :parameter` with a value that can be null:** SQL returns no row, and `===` looks for `NULL`: the condition also checks the variable.
- **`setMaxResults()` with a joined collection:** Doctrine limits the rows of the join, and `take()` the entities. Converted, to check.
- **`getOneOrNullResult()` and `getSingleResult()`** throw when there are several rows, and `first()` does not. Converted, to check, unless the condition is on a unique key.
- **`LIKE`:** a pattern made of `%` around a value becomes `str_contains()`, `str_starts_with()` or `str_ends_with()`. A value that can contain a wildcard is to check. Another pattern, or a pattern in a variable, is left as it was. MySQL, MariaDB and SQLite ignore the case: both sides are then in lower case.
- **`NOT IN` with an empty list:** Doctrine finds no row, and `!in_array()` every row. Converted, to check.
- **A condition on a left join** that also keeps the rows without it is only converted when it is an `OR` whose parts each read one collection, or a test such as `t.id IS NULL`. Otherwise, it is left as it was.

**What has no equivalent** is left as it was:

- An entity selected with computed values: `SELECT a, COUNT(c.id) AS n`. With `AS HIDDEN`, to sort by it, the query is converted.
- Values, or an aggregate, for each row of a joined many-to-many collection.
- `DATE_DIFF()`, `INSTANCE OF`, `ALL` and `ANY`, partial entities, `INDEX BY`.

A field name in a variable, such as `'a.'.$sort`, becomes `orderByPath($sort)`. A condition in a variable, a DQL function of the application and a `NativeQuery` are left as they were.

### Repositories and injections

- **A repository** no longer extends `ServiceEntityRepository` or `EntityRepository`. Its constructor receives the `Database`, and keeps its other arguments. The services that use it do not change.
- **`find()`, `findAll()`, `findBy()`, `findOneBy()` and `count()`** come from a trait of Eyrie, so their callers do not change:

```php
final class ArticleRepository
{
    /** @use FindsEntities<Article> */
    use FindsEntities;

    private const string ENTITY = Article::class;

    public function __construct(private readonly Database $db) {}
}
```

- **The trait is added only to the repositories whose inherited methods are used.** The magic `findOneBySlug($slug)` becomes `findOneBy(['slug' => $slug])`.
- **An injected `EntityManagerInterface` or `ManagerRegistry`** is replaced by the `Database` when all its uses in the class are converted. Otherwise, the class keeps both.
- **`$em->getRepository(Article::class)->findBy(...)`** becomes a query on `$db->from(Article::class)`.
- **`new Paginator($query)`** becomes `new Eyrie\Results($query, $offset, $limit)`: `count()` and `foreach` do the same as before.

### `flush()`

For each `flush()`, the analysis looks for the entities that can reach it with a change, through the calls of the project: where each was loaded, and where it was changed, by a property, a setter, or a method that calls one.

| What reaches the `flush()` | Converted to |
|---|---|
| `persist()` of a new entity | `insert()`, with the entities that `cascade: ['persist']` would add |
| `remove()` | `delete()`, with the ones of `cascade: ['remove']` and `orphanRemoval` |
| an entity loaded, then changed | `$changes = $db->track($article)` after it is loaded, and `$changes->save()` at the `flush()`: only the changed columns are written, as with Doctrine |
| an entity received as an argument, already changed by the caller | `update($article)`, to check: it writes every column |
| a many-to-many collection changed | `link()` and `unlink()` |
| several writes | one `transaction()`, as `flush()` does |

- **A `persist()` far from its `flush()`** is converted where the `flush()` is, when the entity can be followed that far. Otherwise, both are left as they were.
- **Code outside the project that changes an entity:** the analysis knows `Form::handleRequest()`, the `Serializer` with `OBJECT_TO_POPULATE`, and the entities that Symfony gives to the arguments of a controller.
- **A `flush()` with nothing found** is left as it was, or removed with a comment when the function has other writes that are converted: an entity may be changed where the analysis does not see it.
- **`wrapInTransaction()`** becomes `transaction()`, and `getReference()` becomes `reference()`.
- **Listeners and lifecycle callbacks** have no equivalent: they are listed, with the entities whose writes they followed.

### Lazy loading

For each query, the analysis follows its result through the variables, the returned values, the arguments and the templates, and collects the relations that are read: `author.name`, `comments`, `comments.user`. Each becomes an `include()` of the query.

- **Controllers:** the entity that Symfony gives to an action is loaded with `#[MapEntity(include: [...])]`. A [voter][voter] reads the relations of the entity that it decides on: `#[IsGranted]`, `denyAccessUnlessGranted()` and `is_granted()` are followed.
- **Twig:** the variables of `render()`, `renderView()` and `#[Template]` give the types of a template. Its `extends`, `include`, `embed`, macros and loops are followed. `article.author` is resolved as Twig does it: the property, `getAuthor()`, `isAuthor()` or `hasAuthor()`.
- **A template name in a variable** and a filter of the application that receives an entity cannot be followed: to check.
- **Serialization:** the `#[Groups]` of the context of the `Serializer` give the relations that it reads. Without groups, to check.
- **A query with several callers** receives the relations of all of them. The report gives the reason of each `include()`, so that a query can be divided.
- **A relation read without an end,** such as `parent.parent` in a loop, has no `include()`. To check: see [`fromSql()`](0033-entities-from-raw-sql.md) for a tree.

**A recording completes the analysis.** Before the conversion, a middleware of DBAL, `LazyLoadRecorder`, can be enabled while the tests of the application run, or while it is used. It writes each lazy load, the line that caused it, and the line that loaded the entity. The analysis adds the ones that it did not find, and the report lists the ones that it could not attach to a query. The SQL and its parameters are not recorded.

### Collections

Doctrine gives a `Collection`, and Eyrie an array. In PHP, `count()`, `contains()`, `map()`, `filter()`, `toArray()`, `isEmpty()`, `first()`, `add()` and `removeElement()` are converted to the functions and operators of arrays. A method that returned a `Collection` returns an array. In Twig, `a.comments.count` becomes `a.comments|length`, with the original in a `{# @doctrine #}` comment; loops and filters do not change.

### Comparisons

Doctrine gives the same object for the same row, and each query of Eyrie its own. `$post->getAuthor() === $user` becomes `$post->getAuthor()?->id === $user->id`, and `contains()` and `removeElement()` compare the primary keys too. In a template, such a comparison is to change by hand.

### Exceptions

`OptimisticLockException` becomes `StaleEntityException` in a `catch`. The exceptions of DBAL are only listed: Eyrie lets the `\PDOException` through, and catching it instead would catch more errors.

### Not in this version

- Mappings in XML or YAML, and inheritance.
- The configuration files, such as `doctrine.yaml` and `security.yaml`, and the migrations that already ran: the guide says what to do.
- `EntityType` of Symfony forms and other libraries that need an `EntityManager`: they are listed.
- Eloquent.

## Plan

Each step can be used without the next ones.

1. The translator of queries, from the tree of Doctrine to closures.
2. The repositories, the trait, the injections, and the queries built in several steps.
3. The analysis of the project, then `flush()`.
4. Lazy loading in PHP, then in Twig, then the recording.
5. The collections, the report and the guide.

## What was found

Both applications of the next section were converted, on December 26, 2026. The numbers are in [the guide](../guides/doctrine.md#what-to-expect). Running them showed what the comparison of the code did not:

- A getter of a new entity returned `null`, and threw an `Error` on the uninitialized property.
- The tests of an application use its repositories too: `autoload-dev` is converted.
- PHPStan gives no type to the result of a query without `phpstan-doctrine`: the analysis gives the one that it followed, or the collections of this entity were not converted.
- A `catch` of `OptimisticLockException` caught nothing any more.

A review of the converter then looked for the code that it changed without a word. Each case is now converted, or marked, and `PortTrapsTest` runs them on both ORMs:

- A write was lost next to a `remove()` in another branch, after a first `flush()`, or before an early `return` of a transaction. A new child of an entity that may be new was inserted twice.
- A `flush()` without any change found was removed silently.
- `getManager('archive')` became the default database.
- A comparison, or a condition of an entity, read a property that has no value before the `INSERT`.
- `getSingleScalarResult()` took a `NULL` value for a missing row.
- A repository lost its parent class while other code called `matching()` or `createQueryBuilder()` on it.

## How it is tested

- **Each conversion** has its original and its expected result, as for `DoctrineEntityRector`.
- **The same rows:** the queries of Doctrine and their conversions run on the same tables, on the four databases, with `NULL` values, and their results are compared.
- **The shop of the benchmark** is written for both ORMs: its Doctrine version is converted, and its answers compared with the original.
- **A public application,** such as [Symfony Demo][demo], is converted, and its own tests must pass after the reported points are handled. The number of these points is published in the guide.

## Consequences

- A migration starts from code that runs in most places, and from a list of the others.
- A wrong `include()` costs a query, and a missing one an `Error` when the relation is read. A missing `save()` loses a change without a word: this is why a `flush()` that is not understood is left, and one without any change found is removed with a comment.
- The translator follows the DQL of Doctrine ORM 3. ORM 2 is not supported: update Doctrine first.
- The document mapper ([ADR 0025](0025-document-mapper.md)) moves to 1.3.0.

[collectors]: https://phpstan.org/developing-extensions/collectors
[demo]: https://github.com/symfony/demo
[middleware]: https://www.doctrine-project.org/projects/doctrine-dbal/en/current/reference/architecture.html#middlewares
[php-parser]: https://github.com/nikic/PHP-Parser/blob/master/doc/component/Pretty_printing.markdown#formatting-preserving-pretty-printing
[voter]: https://symfony.com/doc/current/security/voters.html
[twig]: https://twig.symfony.com/doc/3.x/internals.html
