---
title: Code quality tools
description: "Check and format the queries with PHPStan, PHP-CS-Fixer and Rector."
---

Eyrie comes with a rule for PHPStan, one for PHP-CS-Fixer and one for Rector. There is no other package to install, and each rule is only loaded by its tool.

| Tool | What the rule does | Version |
|---|---|---|
| [PHPStan](#phpstan) | reports the query closures that cannot be translated to SQL | 2.4 or later |
| [PHP-CS-Fixer](#php-cs-fixer) | writes a query with one call per line | 3.95.5 or later |
| [Rector](#rector) | writes a query with one call per line | 2.9.3 or later |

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

The closures are translated by the same code as when the query runs. An entity with a wrong mapping is reported too, where a query uses it.

As for `eyrie:lint`, the closure must be written in the call, and its parameter typed with the entity: `->where(fn(User $u) => ...)`. To ignore an error, its identifier is `eyrie.untranslatable`.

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

Another rule converts the entities of Doctrine: see [Coming from Doctrine](doctrine.md).

[installer]: https://github.com/phpstan/extension-installer
