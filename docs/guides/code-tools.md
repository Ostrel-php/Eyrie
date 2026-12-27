---
title: Code quality tools
description: "Check and format the queries with PHPStan, PHP-CS-Fixer and Rector."
---

Eyrie comes with a rule for PHPStan, one for PHP-CS-Fixer and one for Rector. There is no other package to install, and each rule is only loaded by its tool.

| Tool | What the rule does | Version |
|---|---|---|
| [PHPStan](#phpstan) | reports the query closures that cannot be translated | 2.4 or later |
| [PHP-CS-Fixer](#php-cs-fixer) | writes a query with one call per line | 3.95.5 or later |
| [Rector](#rector) | writes a query with one call per line, and fixes closures | 2.9.3 or later |

## PHPStan

With [phpstan/extension-installer][installer], there is nothing to do. Without it, include the extension:

```yaml
# phpstan.neon
includes:
    - vendor/ostrel-php/eyrie/extension.neon
```

The errors of the queries then appear in the editor and in CI, without starting the application:

```
Query closure: Expression cannot be translated to SQL: `$u->fullName()`
```

The closures are translated by the same code as when the query runs. An entity with a wrong mapping, which throws `Eyrie\Exception\MappingException` at run time, is reported too, where a query uses it, with the same `Query closure:` message prefix.

- **The entities must be autoloadable** by PHPStan: the rule reads their attributes with reflection. They are when PHPStan uses the autoloader of Composer, which is the default.
- **As for `eyrie:lint`,** the closure must be written in the call, and its parameter typed with the entity: `->where(fn(User $u) => ...)`.
- **The queries on the [documents](documents.md)** are checked too, against what MongoDB can do.
- **PHPStan must know that the query is one of Eyrie.** A `Database` injected or typed is enough. One read from a file, such as `$db = require __DIR__.'/bootstrap.php'`, is `mixed` for PHPStan, which then checks nothing: type it with `/** @var \Eyrie\Database $db */`.
- **The identifier** of both kinds of errors, untranslatable closures and wrong mappings, is `eyrie.untranslatable`: use it to ignore an error or in a baseline.

```yaml
# phpstan.neon
parameters:
    ignoreErrors:
        - identifier: eyrie.untranslatable
          path: src/Legacy/*
```

## PHP-CS-Fixer

PHP only tells the line of a closure: two queries on the same line cannot always be told apart ([limits](translation.md#errors)). The rule breaks the line at each call when the closures of two calls share one. The other queries stay as they are written.

```php
// .php-cs-fixer.dist.php
return (new PhpCsFixer\Config())
    ->registerCustomFixers([new Eyrie\Bridge\PhpCsFixer\OneQueryClosurePerLineFixer()])
    ->setRules([
        '@Symfony' => true,
        'Eyrie/one_query_closure_per_line' => true,
    ]);
```

```diff
-$names = $db->from(User::class)->where(fn (User $u) => $u->active)->select(fn (User $u) => $u->name)->toList();
+$names = $db->from(User::class)
+    ->where(fn (User $u) => $u->active)
+    ->select(fn (User $u) => $u->name)
+    ->toList();
```

PHP-CS-Fixer does not know the types: a chain of another library with the same methods, such as `->where(fn ...)->sum(fn ...)`, is formatted too.

## Rector

The same rule, for a project that uses Rector:

```php
// rector.php
use Eyrie\Bridge\Rector\OneQueryClosurePerLineRector;
use Rector\Config\RectorConfig;

return RectorConfig::configure()
    ->withRules([OneQueryClosurePerLineRector::class]);
```

Rector knows the types, so only the queries of Eyrie change. Run your coding standard after it: Rector writes `fn(` without a space. It cannot break the line between a variable and its first call: PHPStan reports the queries that remain ambiguous.

`TranslatableClosureRector` rewrites what a closure cannot translate, when there is an equivalent:

```php
// rector.php
use Eyrie\Bridge\Rector\OneQueryClosurePerLineRector;
use Eyrie\Bridge\Rector\TranslatableClosureRector;
use Rector\Config\RectorConfig;

return RectorConfig::configure()
    ->withRules([OneQueryClosurePerLineRector::class, TranslatableClosureRector::class]);
```

| Before | After |
|---|---|
| `$u->getEmail()`, when it returns the public property as it is | `$u->email` |
| `substr($u->name, 0, 3)`, `strpos($u->name, 'a')` | `mb_substr($u->name, 0, 3)`, `mb_strpos($u->name, 'a')` |
| `isset($u->country->code)` | `$u->country?->code !== null` |
| `is_null($u->nickname)` | `$u->nickname === null` |

What PHP computes before the query, such as `substr($search, 0, 3)`, does not change. PHPStan reports the closures that have no equivalent.

Another rule converts the entities of Doctrine, and `eyrie-port` the whole application: see [Coming from Doctrine](doctrine.md).

[installer]: https://github.com/phpstan/extension-installer
