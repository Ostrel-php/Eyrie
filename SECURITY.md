# Security policy

## Supported versions

| Version | Security fixes |
|---|---|
| 1.x | Yes |
| 0.x | No: upgrade to 1.x |

## Reporting a vulnerability

Do not open a public issue for a vulnerability. Report it privately through the [security advisories][advisories] of the repository: the **Report a vulnerability** button of the Security tab.

Give what is needed to reproduce it: the version of Eyrie, of PHP and of the database, the code concerned, and what an attacker can do with it.

What happens next:

1. The report is acknowledged, and the issue is confirmed or explained.
2. A fix is prepared in a private fork of the advisory, then released in a patch version of each supported line.
3. The advisory is published with the release, crediting you unless you ask otherwise.

## Scope

Eyrie sends the values of the queries as parameters, never inside the SQL, and refuses the names of functions and procedures that are not identifiers. A way to inject SQL through the public API, to read or change the rows of another tenant despite `forTenant()`, or to run code from a value read in the database is a vulnerability. Raw SQL written by the application, through `fetchAll()`, `iterate()` or `execute()`, is the responsibility of the application.

[advisories]: https://github.com/Ostrel-php/Eyrie/security/advisories/new
