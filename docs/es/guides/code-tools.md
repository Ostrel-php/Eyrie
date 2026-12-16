---
title: Herramientas de calidad del código
description: "Comprobar y formatear las consultas con PHPStan, PHP-CS-Fixer y Rector."
source_blob: 27dac3a179bd
---

Eyrie incluye una regla para PHPStan, una para PHP-CS-Fixer y una para Rector. No hay que instalar ningún otro paquete, y cada regla solo la carga su herramienta.

| Herramienta | Qué hace la regla | Versión |
|---|---|---|
| [PHPStan](#phpstan) | señala las closures de consulta que no se pueden traducir a SQL | 2.4 o posterior |
| [PHP-CS-Fixer](#php-cs-fixer) | escribe una consulta con una llamada por línea | 3.95.5 o posterior |
| [Rector](#rector) | escribe una consulta con una llamada por línea, y corrige closures | 2.9.3 o posterior |

## PHPStan

Con [phpstan/extension-installer][installer], no hay nada que hacer. Sin él, incluye la extensión:

```yaml
# phpstan.neon
includes:
    - vendor/ostrel-php/eyrie/extension.neon
```

Los errores de las consultas aparecen entonces en el editor y en la CI, sin arrancar la aplicación:

```
Query closure: Expression cannot be translated to SQL: `$u->fullName()`
```

Las closures se traducen con el mismo código que al ejecutar la consulta. Una entidad mal declarada también se señala, allí donde una consulta la utiliza.

Como con `eyrie:lint`, la closure debe estar escrita en la llamada, y su parámetro tipado con la entidad: `->where(fn(User $u) => ...)`. Para ignorar un error, su identificador es `eyrie.untranslatable`.

## PHP-CS-Fixer

PHP solo indica la línea de una closure: dos consultas en la misma línea no siempre se pueden distinguir ([límites](translation.md#errores)). La regla salta de línea en cada llamada cuando las closures de dos llamadas comparten una línea. Las demás consultas quedan como están escritas.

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

PHP-CS-Fixer no conoce los tipos: una cadena de otra biblioteca con los mismos métodos, como `->where(fn ...)->sum(fn ...)`, también se formatea.

## Rector

La misma regla, para un proyecto que usa Rector:

```php
// rector.php
use Eyrie\Bridge\Rector\OneQueryClosurePerLineRector;
use Rector\Config\RectorConfig;

return RectorConfig::configure()
    ->withRules([OneQueryClosurePerLineRector::class]);
```

Rector conoce los tipos: solo cambian las consultas de Eyrie. Ejecuta tu herramienta de estilo después: Rector escribe `fn(` sin espacio. No puede saltar de línea entre una variable y su primera llamada: PHPStan señala las consultas que siguen siendo ambiguas.

`TranslatableClosureRector` reescribe lo que una closure no puede traducir, cuando existe un equivalente:

```php
->withRules([OneQueryClosurePerLineRector::class, TranslatableClosureRector::class]);
```

| Antes | Después |
|---|---|
| `$u->getEmail()`, cuando devuelve la propiedad pública tal cual | `$u->email` |
| `substr($u->name, 0, 3)`, `strpos($u->name, 'a')` | `mb_substr($u->name, 0, 3)`, `mb_strpos($u->name, 'a')` |
| `isset($u->country->code)` | `$u->country?->code !== null` |
| `is_null($u->nickname)` | `$u->nickname === null` |

Lo que PHP calcula antes de la consulta, como `substr($search, 0, 3)`, no cambia. PHPStan señala las closures que no tienen equivalente.

Otra regla convierte las entidades de Doctrine: consulta [Venir de Doctrine](doctrine.md).

[installer]: https://github.com/phpstan/extension-installer
