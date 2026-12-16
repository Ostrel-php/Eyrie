---
title: Outils de qualité du code
description: "Vérifier et formater les requêtes avec PHPStan, PHP-CS-Fixer et Rector."
source_blob: 27dac3a179bd
---

Eyrie fournit une règle pour PHPStan, une pour PHP-CS-Fixer et une pour Rector. Il n'y a pas d'autre paquet à installer, et chaque règle n'est chargée que par son outil.

| Outil | Ce que fait la règle | Version |
|---|---|---|
| [PHPStan](#phpstan) | signale les closures de requête qui ne peuvent pas être traduites en SQL | 2.4 ou plus |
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

Les closures sont traduites par le même code qu'à l'exécution de la requête. Une entité mal déclarée est signalée aussi, là où une requête l'utilise.

Comme pour `eyrie:lint`, la closure doit être écrite dans l'appel, et son paramètre typé avec l'entité : `->where(fn(User $u) => ...)`. Pour ignorer une erreur, son identifiant est `eyrie.untranslatable`.

## PHP-CS-Fixer

PHP n'indique que la ligne d'une closure : deux requêtes sur la même ligne ne peuvent pas toujours être distinguées ([limites](translation.md#erreurs)). La règle va à la ligne à chaque appel quand les closures de deux appels partagent une ligne. Les autres requêtes restent telles quelles.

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

PHP-CS-Fixer ne connaît pas les types : un enchaînement d'une autre bibliothèque avec les mêmes méthodes, comme `->where(fn ...)->sum(fn ...)`, est formaté aussi.

## Rector

La même règle, pour un projet qui utilise Rector :

```php
// rector.php
use Eyrie\Bridge\Rector\OneQueryClosurePerLineRector;
use Rector\Config\RectorConfig;

return RectorConfig::configure()
    ->withRules([OneQueryClosurePerLineRector::class]);
```

Rector connaît les types : seules les requêtes d'Eyrie changent. Lancez votre outil de style après lui : Rector écrit `fn(` sans espace. Il ne peut pas aller à la ligne entre une variable et son premier appel : PHPStan signale les requêtes qui restent ambiguës.

`TranslatableClosureRector` réécrit ce qu'une closure ne peut pas traduire, quand il existe un équivalent :

```php
->withRules([OneQueryClosurePerLineRector::class, TranslatableClosureRector::class]);
```

| Avant | Après |
|---|---|
| `$u->getEmail()`, quand elle renvoie la propriété publique telle quelle | `$u->email` |
| `substr($u->name, 0, 3)`, `strpos($u->name, 'a')` | `mb_substr($u->name, 0, 3)`, `mb_strpos($u->name, 'a')` |
| `isset($u->country->code)` | `$u->country?->code !== null` |
| `is_null($u->nickname)` | `$u->nickname === null` |

Ce que PHP calcule avant la requête, comme `substr($search, 0, 3)`, ne change pas. PHPStan signale les closures qui n'ont pas d'équivalent.

Une autre règle convertit les entités de Doctrine : voir [Venir de Doctrine](doctrine.md).

[installer]: https://github.com/phpstan/extension-installer
