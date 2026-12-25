# ADR 0007: Documentation

- **Status:** Accepted
- **Date:** 2026-12-14

## Context

Ostrel documents in six languages ([Ostrel ADR 0006][ostrel-l10n]) on a Starlight site published on GitHub Pages ([Ostrel ADR 0020][ostrel-site]). Eyrie belongs to the same ecosystem.

## Decision

1. Same languages, layout, rules and site as Ostrel: English in `docs/`, translations in `docs/<locale>/`, the README translated in `docs/<locale>/README.md`, design documents (`roadmap.md`, `adr/`) in English only.
2. Each translation declares the `source_blob` of the English page it translates. **Unlike Ostrel, the Eyrie repository uses the SHA-256 object format of Git:** `source_blob` is the first 12 characters of the SHA-256 hash given by `git hash-object`, and `make docs-translations` computes the same hash.
3. The site is published at <https://ostrel-php.github.io/Eyrie/> by the documentation workflow.
4. **API reference** (added before 1.0.0): `docs/api/*.md` is generated from the docblocks of the public classes by `tools/api-docs/generate.php` (`make docs-api`), and the CI fails when it differs from the code. It is in English only: the site shows the English page in the other languages. The guides, translated, explain how to use the classes together; the reference lists every method, parameter, return value and exception.
5. **Code coverage** (added before 1.0.0): on `main`, the documentation workflow runs `make coverage`, which measures the tests on the four databases with PCOV and merges the measures, then publishes the HTML report in `/coverage/` and the JSON of the badge of the README in `/coverage.json`. The pull requests fail under the minimum of `COVERAGE_MIN`. The rules of Rector and PHPStan are not measured: their tests run these tools in another process.

## Consequences

- Translations follow the same review process as in Ostrel.
- The translation check of Ostrel cannot be copied unchanged: it computes SHA-1 hashes.

[ostrel-l10n]: https://github.com/Ostrel-php/ostrel/blob/main/docs/adr/0006-documentation-localization.md
[ostrel-site]: https://github.com/Ostrel-php/ostrel/blob/main/docs/adr/0020-documentation-site.md
