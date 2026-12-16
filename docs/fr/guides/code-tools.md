---
title: Outils de qualité du code
description: "Vérifier et formater les requêtes avec PHPStan, PHP-CS-Fixer et Rector."
source_blob: 5cf692b8487c
---

Eyrie fournit une règle pour PHPStan, une pour PHP-CS-Fixer et une pour Rector. Il n'y a pas d'autre paquet à installer, et chaque règle n'est chargée que par son outil.

| Outil | Ce que fait la règle | Version |
|---|---|---|
| [PHPStan](#phpstan) | signale les closures de requête qui ne peuvent pas être traduites en SQL | 2.4 ou plus |
| [PHP-CS-Fixer](#php-cs-fixer) | écrit une requête avec un appel par ligne | 3.95.5 ou plus |
| [Rector](#rector) | écrit une requête avec un appel par ligne | 2.9.3 ou plus |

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

Une autre règle convertit les entités de Doctrine : voir [Venir de Doctrine](doctrine.md).

[installer]: https://github.com/phpstan/extension-installer
