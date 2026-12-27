# Contributing to Eyrie

Thank you for your interest. This page explains how a change is proposed, written and checked.

## Before writing code

- **A bug:** open an issue with the smallest code that reproduces it, the database and its version, and the version of Eyrie and of PHP.
- **A feature or a change of behavior:** open an issue first. A change of design is written as an [Architecture Decision Record][adr] with the status *Proposed*, discussed, then accepted before the code. The records of `docs/adr/` show the expected form: context, options with their pros and cons, decision, consequences.
- **A security issue:** do not open a public issue, see [SECURITY.md](SECURITY.md).

## The environment

Everything runs in Docker, through `make`. `make help` lists every target.

```bash
make install                # Composer dependencies
make up                     # PostgreSQL and the runtime: RUNTIME=fpm (default), frankenphp or frankenphp-worker
make qa                     # syntax, coding standard, PHPStan, dependencies, tests on PostgreSQL and SQLite
make test-mysql             # the tests on MySQL (MYSQL_VERSION=8.4 or 9.7)
make test-mariadb           # the tests on MariaDB (MARIADB_VERSION=10.11, 11.4, 11.8 or 12.3)
make test-mongodb           # the tests of the document mapper (MONGODB_VERSION=8.0 or 9.0)
make coverage               # the code coverage on the four databases and MongoDB, in var/coverage/html
make bc                     # the breaks of the public API since the last tag
PHP_VERSION=8.6 make up test
```

## Writing the change

- **Branch:** `type/short-description`, such as `fix/null-in-group-by` or `feat/shared-locks`.
- **Code:** the coding standard of PHP-CS-Fixer (`make cs-fix`), PHPStan at the maximum level, no state of a request in static properties (FrankenPHP worker mode keeps them between requests). Names are those of Eyrie, not copied from Doctrine.
- **Tests:** every change comes with tests, and the suite passes on PostgreSQL, SQLite, MySQL and MariaDB. A pull request fails under 92% of line coverage.
- **Public API:** what [ADR 0014][adr-0014] lists is covered by the compatibility promise. A public method documents its parameters, return value and exceptions in its docblock: `make docs-api` writes the [API reference](docs/api/index.md) from them, and the CI fails when it is not up to date. Everything else is marked `@internal`.
- **Documentation:** the guides of `docs/guides/` are updated in English in the same pull request. The translations of `docs/<language>/` declare the `source_blob` of the English page they translate; `make docs-translations` lists the ones to update, which may follow in another pull request. `make docs-build` checks the links of the site.
- **Changelog:** a line in the `[Unreleased]` section of [CHANGELOG.md](CHANGELOG.md), under Added, Changed, Fixed or Removed, with the change to make for a break.

## Commits and pull requests

- Commit messages follow [Conventional Commits][conventional-commits]: `feat(query): add shared locks`, `fix(schema): keep the default of a column`, `docs: ...`.
- A pull request describes what changes and why, in a few points. The CI runs the tests on every supported version of PHP and database, the coding standard, PHPStan, the coverage and the build of the documentation.

## License

By contributing, you agree that your contribution is released under the [Mozilla Public License 2.0](LICENSE), as the rest of Eyrie.

[adr]: docs/adr/
[adr-0014]: docs/adr/0014-public-api-and-compatibility.md
[conventional-commits]: https://www.conventionalcommits.org/en/v1.0.0/
