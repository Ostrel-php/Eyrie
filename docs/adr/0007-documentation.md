# ADR 0007: Documentation

- **Status:** Accepted
- **Date:** 2026-12-14

## Context

Ostrel documents in six languages ([Ostrel ADR 0006][ostrel-l10n]) on a Starlight site published on GitHub Pages ([Ostrel ADR 0020][ostrel-site]). Eyrie belongs to the same ecosystem.

## Decision

1. Same languages, layout, rules and site as Ostrel: English in `docs/`, translations in `docs/<locale>/`, the README translated in `docs/<locale>/README.md`, design documents (`roadmap.md`, `adr/`) in English only.
2. Each translation declares the `source_blob` of the English page it translates. **Unlike Ostrel, the Eyrie repository uses the SHA-256 object format of Git:** `source_blob` is the first 12 characters of the SHA-256 hash given by `git hash-object`, and `make docs-translations` computes the same hash.
3. The site is published at <https://ostrel-php.github.io/Eyrie/> by the documentation workflow.

## Consequences

- Translations follow the same review process as in Ostrel.
- The translation check of Ostrel cannot be copied unchanged: it computes SHA-1 hashes.

[ostrel-l10n]: https://github.com/Ostrel-php/ostrel/blob/main/docs/adr/0006-documentation-localization.md
[ostrel-site]: https://github.com/Ostrel-php/ostrel/blob/main/docs/adr/0020-documentation-site.md
