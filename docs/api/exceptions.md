---
title: "Exceptions"
description: "The exceptions that Eyrie throws, and when."
---

<!-- Generated from the docblocks by `make docs-api`: edit the code, not this page. -->

Every exception that Eyrie throws implements `Eyrie\Exception\EyrieException`: `catch (EyrieException $e)` catches all of them. The errors of PDO and of the database, such as a duplicate key, are `\PDOException`.

## EyrieException

```php
interface Eyrie\Exception\EyrieException
```

Implemented by the exceptions of Eyrie, to catch them all: `catch (EyrieException $e)`.

## LogicException

```php
final class Eyrie\Exception\LogicException extends \LogicException implements \Eyrie\Exception\EyrieException
```

A misuse of Eyrie, to fix in the code: a query without its tenant, a lock outside of a transaction, an unknown relation.

## InvalidArgumentException

```php
final class Eyrie\Exception\InvalidArgumentException extends \InvalidArgumentException implements \Eyrie\Exception\EyrieException
```

A value refused by Eyrie: an operator, a driver, a page size or a key that it does not accept.

## RuntimeException

```php
final class Eyrie\Exception\RuntimeException extends \RuntimeException implements \Eyrie\Exception\EyrieException
```

An error of the environment, such as a cache directory that cannot be written.

## UntranslatableExpression

```php
final class Eyrie\Exception\UntranslatableExpression extends \LogicException implements \Eyrie\Exception\EyrieException
```

A closure that Eyrie cannot translate to SQL, or to MongoDB for the documents, thrown when the query is first translated:
when it runs, by toSql() or toCommand(), or by warm(). The message gives the expression, its file and its line. Eyrie
never evaluates a part of a query in PHP instead (lesson learned from EF Core 3). The PHPStan rule reports these closures
before they run.

## MappingException

```php
final class Eyrie\Exception\MappingException extends \LogicException implements \Eyrie\Exception\EyrieException
```

## StaleEntityException

```php
final class Eyrie\Exception\StaleEntityException extends \RuntimeException implements \Eyrie\Exception\EyrieException
```

The entity was changed or deleted since it was loaded: load it again before writing it.

## LockNotAvailableException

```php
final class Eyrie\Exception\LockNotAvailableException extends \PDOException implements \Eyrie\Exception\EyrieException
```

Another transaction locks rows that a query with `noWait: true` had to lock. PostgreSQL aborts the transaction,
MySQL and MariaDB do not: a nested transaction() lets it go on on all of them.

## TransactionCancelledException

```php
final class Eyrie\Exception\TransactionCancelledException extends \PDOException implements \Eyrie\Exception\EyrieException
```

MySQL or MariaDB cancelled the whole transaction after a deadlock: run it again from its beginning.

## WriteConflictException

```php
final class Eyrie\Exception\WriteConflictException extends \RuntimeException implements \Eyrie\Exception\EyrieException
```

Another transaction of MongoDB changed the same document: the whole transaction is cancelled, and can be run again from
its beginning. The documents that it changed in PHP keep their new values: load them again.

## InvalidCursorException

```php
final class Eyrie\Exception\InvalidCursorException extends \InvalidArgumentException implements \Eyrie\Exception\EyrieException
```

The cursor given to `Query::page()` is malformed, or was built for a query with another order.

## MigrationException

```php
final class Eyrie\Exception\MigrationException extends \RuntimeException implements \Eyrie\Exception\EyrieException
```
