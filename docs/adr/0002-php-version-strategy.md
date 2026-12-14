# ADR 0002: PHP version strategy

- **Status:** Accepted
- **Date:** 2026-12-14

## Context

Eyrie follows the PHP version strategy of Ostrel ([Ostrel ADR 0003][ostrel-adr]). PHP 8.6 alone was considered first: its new features (`\SortDirection`, partial function application) do not justify excluding PHP 8.4 and 8.5 users, and the pipe operator of PHP 8.5 only matters in user code, which Eyrie translates whatever the minimum version.

## Decision

1. **Minimum version:** `~8.4.28 || ~8.5.13 || >=8.6`, one minimum per branch for the security releases of November 19, 2026.
2. **Core code uses PHP 8.4 syntax only**, checked by `make lint` on every version, and by PHPStan and php-cs-fixer configured for PHP 8.4.28.
3. **Newer APIs come from `symfony/polyfill-php85` and `symfony/polyfill-php86`**, for example `\SortDirection` in `orderBy()`.
4. **User closures may use any syntax of the running PHP version:**
   - the pipe operator (PHP 8.5) is translated: `$x |> f(...)`, `$x |> (fn($v) => ...)`, and `$x |> f(?, ...)` on PHP 8.6;
   - a partial function application passed directly as a query closure is rejected, as it has no body to translate.
5. Tests using PHP 8.5 or 8.6 syntax live in `tests/Php85` and `tests/Php86`, in PHPUnit test suites only loaded by those versions, and are excluded from PHPStan and php-cs-fixer, which run on PHP 8.4.

## Consequences

- One codebase supports PHP 8.4 to 8.6 without version checks.
- CI runs on PHP 8.4, 8.5 and 8.6.

[ostrel-adr]: https://github.com/Ostrel-php/ostrel/blob/main/docs/adr/0003-php-version-strategy.md
