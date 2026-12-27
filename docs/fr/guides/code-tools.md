---
title: Outils de qualité du code
description: "Vérifier et formater les requêtes avec PHPStan, PHP-CS-Fixer et Rector."
source_blob: 856abdda50d0
---

Eyrie fournit une règle pour PHPStan, une pour PHP-CS-Fixer et une pour Rector. Il n'y a pas d'autre paquet à installer, et chaque règle n'est chargée que par son outil.

| Outil | Ce que fait la règle | Version |
|---|---|---|
| [PHPStan](#phpstan) | signale les closures de requête qui ne peuvent pas être traduites | 2.4 ou plus |
| [PHP-CS-Fixer](#php-cs-fixer) | écrit une requête avec un appel par ligne | 3.95.5 ou plus |
| [Rector](#rector) | écrit une requête avec un appel par ligne, et corrige des closures | 2.9.3 ou plus |

## PHPStan

Avec [phpstan/extension-installer][installer], il n'y a rien à faire. Sans lui, incluez l'extension :

```yaml
# phpstan.neon
includes:
    - vendor/ostrel-php/eyrie/extension.neon
```

Les erreurs des requêtes apparaissent alors dans l'éditeur et en CI, sans démarrer l'application :

```
Query closure: Expression cannot be translated to SQL: `$u->fullName()`
```

Les closures sont traduites par le même code que lors de l'exécution de la requête. Une entité dont le mapping est incorrect, qui lève `Eyrie\Exception\MappingException` à l'exécution, est signalée elle aussi, là où une requête l'utilise, avec le même préfixe de message `Query closure:`.

- **Les entités doivent pouvoir être chargées par l'autoloader** de PHPStan : la règle lit leurs attributs par réflexion. C'est le cas lorsque PHPStan utilise l'autoloader de Composer, ce qui est le comportement par défaut.
- **Comme pour `eyrie:lint`,** la closure doit être écrite dans l'appel, et son paramètre typé avec l'entité : `->where(fn(User $u) => ...)`.
- **Les requêtes sur les [documents](documents.md)** sont vérifiées aussi, selon ce que MongoDB sait faire.
- **PHPStan doit savoir que la requête est une requête d'Eyrie.** Un `Database` injecté ou typé suffit. Celui lu depuis un fichier, comme `$db = require __DIR__.'/bootstrap.php'`, est `mixed` pour PHPStan, qui ne vérifie alors rien : typez-le avec `/** @var \Eyrie\Database $db */`.
- **L'identifiant** des deux types d'erreurs, closures non traduisibles et mappings incorrects, est `eyrie.untranslatable` : utilisez-le pour ignorer une erreur ou dans une baseline.

```yaml
# phpstan.neon
parameters:
    ignoreErrors:
        - identifier: eyrie.untranslatable
          path: src/Legacy/*
```

## PHP-CS-Fixer

PHP n'indique que la ligne d'une closure : deux requêtes sur la même ligne ne peuvent pas toujours être distinguées ([limites](translation.md#erreurs)). La règle coupe la ligne à chaque appel lorsque les closures de deux appels en partagent une. Les autres requêtes restent telles qu'elles sont écrites.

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

PHP-CS-Fixer ne connaît pas les types : une chaîne d'une autre bibliothèque ayant les mêmes méthodes, comme `->where(fn ...)->sum(fn ...)`, est formatée elle aussi.

## Rector

La même règle, pour un projet qui utilise Rector :

```php
// rector.php
use Eyrie\Bridge\Rector\OneQueryClosurePerLineRector;
use Rector\Config\RectorConfig;

return RectorConfig::configure()
    ->withRules([OneQueryClosurePerLineRector::class]);
```

Rector connaît les types : seules les requêtes d'Eyrie changent donc. Exécutez votre standard de code après lui : Rector écrit `fn(` sans espace. Il ne peut pas couper la ligne entre une variable et son premier appel : PHPStan signale les requêtes qui restent ambiguës.

`TranslatableClosureRector` réécrit ce qu'une closure ne peut pas traduire, lorsqu'il existe un équivalent :

```php
// rector.php
use Eyrie\Bridge\Rector\OneQueryClosurePerLineRector;
use Eyrie\Bridge\Rector\TranslatableClosureRector;
use Rector\Config\RectorConfig;

return RectorConfig::configure()
    ->withRules([OneQueryClosurePerLineRector::class, TranslatableClosureRector::class]);
```

| Avant | Après |
|---|---|
| `$u->getEmail()`, lorsqu'elle retourne la propriété publique telle quelle | `$u->email` |
| `substr($u->name, 0, 3)`, `strpos($u->name, 'a')` | `mb_substr($u->name, 0, 3)`, `mb_strpos($u->name, 'a')` |
| `isset($u->country->code)` | `$u->country?->code !== null` |
| `is_null($u->nickname)` | `$u->nickname === null` |

Ce que PHP calcule avant la requête, comme `substr($search, 0, 3)`, ne change pas. PHPStan signale les closures qui n'ont pas d'équivalent.

Une autre règle convertit les entités de Doctrine, et `eyrie-port` toute l'application : voir [Venir de Doctrine](doctrine.md).

[installer]: https://github.com/phpstan/extension-installer
