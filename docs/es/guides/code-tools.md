---
title: Herramientas de calidad de código
description: "Comprueba y formatea las consultas con PHPStan, PHP-CS-Fixer y Rector."
source_blob: 856abdda50d0
---

Eyrie incluye una regla para PHPStan, una para PHP-CS-Fixer y una para Rector. No hay ningún otro paquete que instalar, y cada regla solo la carga su herramienta.

| Herramienta | Qué hace la regla | Versión |
|---|---|---|
| [PHPStan](#phpstan) | señala las closures de consulta que no se pueden traducir | 2.4 o posterior |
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

Las closures se traducen con el mismo código que cuando se ejecuta la consulta. Una entidad con un mapeo incorrecto, que lanza `Eyrie\Exception\MappingException` en tiempo de ejecución, también se señala, allí donde una consulta la usa, con el mismo prefijo de mensaje `Query closure:`.

- **Las entidades deben poder cargarse con el autoloader** de PHPStan: la regla lee sus atributos mediante reflexión. Lo son cuando PHPStan usa el autoloader de Composer, que es lo predeterminado.
- **Igual que con `eyrie:lint`,** la closure debe escribirse en la llamada, y su parámetro tiparse con la entidad: `->where(fn(User $u) => ...)`.
- **Las consultas sobre los [documentos](documents.md)** también se comprueban, según lo que MongoDB puede hacer.
- **PHPStan debe saber que la consulta es de Eyrie.** Basta con un `Database` inyectado o tipado. Uno leído desde un archivo, como `$db = require __DIR__.'/bootstrap.php'`, es `mixed` para PHPStan, que entonces no comprueba nada: tipalo con `/** @var \Eyrie\Database $db */`.
- **El identificador** de ambos tipos de errores, closures que no se pueden traducir y mapeos incorrectos, es `eyrie.untranslatable`: úsalo para ignorar un error o en una baseline.

```yaml
# phpstan.neon
parameters:
    ignoreErrors:
        - identifier: eyrie.untranslatable
          path: src/Legacy/*
```

## PHP-CS-Fixer

PHP solo indica la línea de una closure: dos consultas en la misma línea no siempre se pueden distinguir ([límites](translation.md#errores)). La regla corta la línea en cada llamada cuando las closures de dos llamadas comparten una. Las demás consultas se quedan tal como están escritas.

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

Rector conoce los tipos, así que solo cambian las consultas de Eyrie. Ejecuta tu estándar de código después: Rector escribe `fn(` sin espacio. No puede cortar la línea entre una variable y su primera llamada: PHPStan señala las consultas que siguen siendo ambiguas.

`TranslatableClosureRector` reescribe lo que una closure no puede traducir, cuando existe un equivalente:

```php
// rector.php
use Eyrie\Bridge\Rector\OneQueryClosurePerLineRector;
use Eyrie\Bridge\Rector\TranslatableClosureRector;
use Rector\Config\RectorConfig;

return RectorConfig::configure()
    ->withRules([OneQueryClosurePerLineRector::class, TranslatableClosureRector::class]);
```

| Antes | Después |
|---|---|
| `$u->getEmail()`, cuando devuelve la propiedad pública tal cual | `$u->email` |
| `substr($u->name, 0, 3)`, `strpos($u->name, 'a')` | `mb_substr($u->name, 0, 3)`, `mb_strpos($u->name, 'a')` |
| `isset($u->country->code)` | `$u->country?->code !== null` |
| `is_null($u->nickname)` | `$u->nickname === null` |

Lo que PHP calcula antes de la consulta, como `substr($search, 0, 3)`, no cambia. PHPStan señala las closures que no tienen equivalente.

Otra regla convierte las entidades de Doctrine, y `eyrie-port` toda la aplicación: consulta [Migrar desde Doctrine](doctrine.md).

[installer]: https://github.com/phpstan/extension-installer
