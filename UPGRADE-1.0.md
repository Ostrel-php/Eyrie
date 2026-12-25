# Upgrading from 0.12 to 1.0

1.0 freezes the public API of [ADR 0014][adr-0014]: from now on, a minor or patch version does not break it, a deprecation comes one minor version before a removal, and each major version has its own `UPGRADE-x.0.md`.

After the update, as after every update, clear the cache directory of Eyrie and warm it up again: the format of the translated closures may change.

## Breaking changes

- **Exceptions:** every exception that Eyrie throws implements `Eyrie\Exception\EyrieException`. The misuses throw `Eyrie\Exception\LogicException` or `Eyrie\Exception\InvalidArgumentException`, which extend `\LogicException` and `\InvalidArgumentException`: existing `catch` blocks still work. A deadlock that cancels a transaction on MySQL or MariaDB throws `Eyrie\Exception\TransactionCancelledException`, a `\PDOException`.
- **`new Database()`:** a `driver` that differs from the one of a `PDO` object given as is throws an `InvalidArgumentException`; it was ignored. Leave it out with a `PDO` object. With a closure, it is still `pgsql` by default.
- **Writes of several entities:** `insert()`, `update()`, `delete()`, `softDelete()` and `restore()` given several entities, and `Tracker::save()`, run in a transaction: all the entities are written, or none, and the properties that the rolled back writes had changed, such as a version, are put back. Code that relied on a part of them being written must write them one call at a time.
- **Internal constructors:** `new Query(...)` and `new Tracker(...)` are internal, as is `UntranslatableExpression::at()`. Use `$db->from()` and `$db->track()`.
- **`wherePath()`:** an unknown operator throws an `InvalidArgumentException` instead of an `\UnhandledMatchError`.

## Other changes

- **Symfony:** the default `url` is `%env(resolve:DATABASE_URL)%`: a parameter such as `%kernel.project_dir%` in `DATABASE_URL` is now replaced. A configured `url` is unchanged.
- Raw SQL converts its parameters: `fetchAll()`, `iterate()` and `execute()` accept enums, value objects and dates. A date is sent as an instant, in UTC on MySQL, MariaDB and SQLite: format it for a `DATE` column.

The [upgrading guide][guide] explains each change with examples, and the [changelog](CHANGELOG.md) lists every version.

[adr-0014]: docs/adr/0014-public-api-and-compatibility.md
[guide]: https://ostrel-php.github.io/Eyrie/guides/upgrading/
