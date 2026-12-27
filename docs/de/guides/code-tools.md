---
title: Werkzeuge für die Codequalität
description: "Die Abfragen mit PHPStan, PHP-CS-Fixer und Rector prüfen und formatieren."
source_blob: 856abdda50d0
---

Eyrie bringt eine Regel für PHPStan, eine für PHP-CS-Fixer und eine für Rector mit. Es muss kein weiteres Paket installiert werden, und jede Regel wird nur von ihrem Werkzeug geladen.

| Werkzeug | Was die Regel tut | Version |
|---|---|---|
| [PHPStan](#phpstan) | meldet die Abfrage-Closures, die nicht übersetzt werden können | 2.4 oder neuer |
| [PHP-CS-Fixer](#php-cs-fixer) | schreibt eine Abfrage mit einem Aufruf pro Zeile | 3.95.5 oder neuer |
| [Rector](#rector) | schreibt eine Abfrage mit einem Aufruf pro Zeile und korrigiert Closures | 2.9.3 oder neuer |

## PHPStan

Mit [phpstan/extension-installer][installer] ist nichts zu tun. Ohne ihn bindest du die Erweiterung ein:

```yaml
# phpstan.neon
includes:
    - vendor/ostrel-php/eyrie/extension.neon
```

Die Fehler der Abfragen erscheinen dann im Editor und in der CI, ohne die Anwendung zu starten:

```
Query closure: Expression cannot be translated to SQL: `$u->fullName()`
```

Die Closures werden vom selben Code übersetzt wie beim Ausführen der Abfrage. Eine Entität mit fehlerhaftem Mapping, die zur Laufzeit `Eyrie\Exception\MappingException` auslöst, wird ebenfalls gemeldet, dort, wo eine Abfrage sie verwendet, mit demselben Präfix `Query closure:` in der Meldung.

- **Die Entitäten müssen für PHPStan per Autoload ladbar sein:** Die Regel liest ihre Attribute per Reflection. Das ist der Fall, wenn PHPStan den Autoloader von Composer verwendet, was der Standard ist.
- **Wie bei `eyrie:lint`** muss die Closure im Aufruf geschrieben und ihr Parameter mit der Entität typisiert sein: `->where(fn(User $u) => ...)`.
- **Auch die Abfragen auf den [Dokumenten](documents.md)** werden geprüft, danach, was MongoDB kann.
- **PHPStan muss wissen, dass die Abfrage eine von Eyrie ist.** Ein injiziertes oder typisiertes `Database` genügt. Eines, das aus einer Datei gelesen wird, wie `$db = require __DIR__.'/bootstrap.php'`, ist für PHPStan `mixed`, das dann nichts prüft: Typisiere es mit `/** @var \Eyrie\Database $db */`.
- **Der Identifier** beider Fehlerarten, nicht übersetzbare Closures und fehlerhafte Mappings, ist `eyrie.untranslatable`: Verwende ihn, um einen Fehler zu ignorieren oder in einer Baseline.

```yaml
# phpstan.neon
parameters:
    ignoreErrors:
        - identifier: eyrie.untranslatable
          path: src/Legacy/*
```

## PHP-CS-Fixer

PHP gibt nur die Zeile einer Closure an: Zwei Abfragen in derselben Zeile lassen sich nicht immer unterscheiden ([Einschränkungen](translation.md#fehler)). Die Regel bricht die Zeile bei jedem Aufruf um, wenn sich die Closures zweier Aufrufe eine Zeile teilen. Die anderen Abfragen bleiben, wie sie geschrieben sind.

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

PHP-CS-Fixer kennt die Typen nicht: Eine Kette einer anderen Bibliothek mit denselben Methoden, etwa `->where(fn ...)->sum(fn ...)`, wird ebenfalls formatiert.

## Rector

Dieselbe Regel für ein Projekt, das Rector verwendet:

```php
// rector.php
use Eyrie\Bridge\Rector\OneQueryClosurePerLineRector;
use Rector\Config\RectorConfig;

return RectorConfig::configure()
    ->withRules([OneQueryClosurePerLineRector::class]);
```

Rector kennt die Typen, daher ändern sich nur die Abfragen von Eyrie. Führe danach deinen Coding Standard aus: Rector schreibt `fn(` ohne Leerzeichen. Es kann die Zeile nicht zwischen einer Variablen und ihrem ersten Aufruf umbrechen: PHPStan meldet die Abfragen, die mehrdeutig bleiben.

`TranslatableClosureRector` schreibt um, was eine Closure nicht übersetzen kann, wenn es eine Entsprechung gibt:

```php
// rector.php
use Eyrie\Bridge\Rector\OneQueryClosurePerLineRector;
use Eyrie\Bridge\Rector\TranslatableClosureRector;
use Rector\Config\RectorConfig;

return RectorConfig::configure()
    ->withRules([OneQueryClosurePerLineRector::class, TranslatableClosureRector::class]);
```

| Vorher | Nachher |
|---|---|
| `$u->getEmail()`, wenn es die öffentliche Eigenschaft unverändert zurückgibt | `$u->email` |
| `substr($u->name, 0, 3)`, `strpos($u->name, 'a')` | `mb_substr($u->name, 0, 3)`, `mb_strpos($u->name, 'a')` |
| `isset($u->country->code)` | `$u->country?->code !== null` |
| `is_null($u->nickname)` | `$u->nickname === null` |

Was PHP vor der Abfrage berechnet, etwa `substr($search, 0, 3)`, ändert sich nicht. PHPStan meldet die Closures, für die es keine Entsprechung gibt.

Eine weitere Regel wandelt die Entitäten von Doctrine um, und `eyrie-port` die ganze Anwendung: siehe [Von Doctrine kommend](doctrine.md).

[installer]: https://github.com/phpstan/extension-installer
