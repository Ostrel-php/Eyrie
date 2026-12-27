---
title: "Filters and logging"
description: "The interfaces that an application implements: Filter and QueryLogger."
---

<!-- Generated from the docblocks by `make docs-api`: edit the code, not this page. -->

Eyrie calls these interfaces, which the application implements.

## Filter

```php
interface Eyrie\Filter
```

Conditions added to the queries of Database::filtered() or DocumentStore::filtered(), such as the tenant of the request or the rows not deleted.

### condition()

```php
public function condition(string $class): ?\Closure
```

The condition that the rows of an entity, or the documents of a class, must match, such as `fn(Invoice $i) => $i->region === $this->region`, or
null when this filter does not apply to the entity. The closure is translated as the one of where(): it may use the
properties of the filter, sent as parameters.

| Parameter | Type | Default | Description |
|---|---|---|---|
| `$class` | `class-string` |  | the entity or the document queried |

## QueryLogger

```php
interface Eyrie\QueryLogger
```

Receives every statement Eyrie runs: for profilers and logs.

### log()

```php
public function log(string $sql, array $params, float $milliseconds): void
```

Called after each statement that succeeded, with its SQL and its parameters.

| Parameter | Type | Default | Description |
|---|---|---|---|
| `$sql` | `string` |  | the statement as sent to the database |
| `$params` | `list<mixed>` |  | the values of its parameters, after conversion |
| `$milliseconds` | `float` |  | the time that the statement took |
