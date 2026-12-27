---
title: Strumenti di qualità del codice
description: "Controllare e formattare le query con PHPStan, PHP-CS-Fixer e Rector."
source_blob: 856abdda50d0
---

Eyrie include una regola per PHPStan, una per PHP-CS-Fixer e una per Rector. Non c'è nessun altro pacchetto da installare, e ogni regola viene caricata solo dal suo strumento.

| Strumento | Cosa fa la regola | Versione |
|---|---|---|
| [PHPStan](#phpstan) | segnala le closure di query che non possono essere tradotte | 2.4 o successiva |
| [PHP-CS-Fixer](#php-cs-fixer) | scrive una query con una chiamata per riga | 3.95.5 o successiva |
| [Rector](#rector) | scrive una query con una chiamata per riga, e corregge delle closure | 2.9.3 o successiva |

## PHPStan

Con [phpstan/extension-installer][installer], non c'è nulla da fare. Senza, includi l'estensione:

```yaml
# phpstan.neon
includes:
    - vendor/ostrel-php/eyrie/extension.neon
```

Gli errori delle query appaiono allora nell'editor e in CI, senza avviare l'applicazione:

```
Query closure: Expression cannot be translated to SQL: `$u->fullName()`
```

Le closure vengono tradotte dallo stesso codice usato quando la query viene eseguita. Anche un'entità con un mapping errato, che lancia `Eyrie\Exception\MappingException` a runtime, viene segnalata, dove una query la usa, con lo stesso prefisso di messaggio `Query closure:`.

- **Le entità devono poter essere caricate dall'autoloader** di PHPStan: la regola legge i loro attributi tramite reflection. Lo sono quando PHPStan usa l'autoloader di Composer, che è il comportamento predefinito.
- **Come per `eyrie:lint`,** la closure deve essere scritta nella chiamata, e il suo parametro tipizzato con l'entità: `->where(fn(User $u) => ...)`.
- **Anche le query sui [documenti](documents.md)** vengono verificate, in base a ciò che MongoDB sa fare.
- **PHPStan deve sapere che la query è di Eyrie.** Basta un `Database` iniettato o tipizzato. Uno letto da un file, come `$db = require __DIR__.'/bootstrap.php'`, è `mixed` per PHPStan, che allora non verifica nulla: tipizzalo con `/** @var \Eyrie\Database $db */`.
- **L'identificatore** di entrambi i tipi di errore, closure non traducibili e mapping errati, è `eyrie.untranslatable`: usalo per ignorare un errore o in una baseline.

```yaml
# phpstan.neon
parameters:
    ignoreErrors:
        - identifier: eyrie.untranslatable
          path: src/Legacy/*
```

## PHP-CS-Fixer

PHP fornisce solo la riga di una closure: due query sulla stessa riga non sempre possono essere distinte ([limiti](translation.md#errori)). La regola va a capo a ogni chiamata quando le closure di due chiamate condividono una riga. Le altre query restano come sono scritte.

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

PHP-CS-Fixer non conosce i tipi: anche una catena di un'altra libreria con gli stessi metodi, come `->where(fn ...)->sum(fn ...)`, viene formattata.

## Rector

La stessa regola, per un progetto che usa Rector:

```php
// rector.php
use Eyrie\Bridge\Rector\OneQueryClosurePerLineRector;
use Rector\Config\RectorConfig;

return RectorConfig::configure()
    ->withRules([OneQueryClosurePerLineRector::class]);
```

Rector conosce i tipi, quindi cambiano solo le query di Eyrie. Esegui il tuo coding standard dopo di esso: Rector scrive `fn(` senza spazio. Non può andare a capo tra una variabile e la sua prima chiamata: PHPStan segnala le query che restano ambigue.

`TranslatableClosureRector` riscrive ciò che una closure non può tradurre, quando esiste un equivalente:

```php
// rector.php
use Eyrie\Bridge\Rector\OneQueryClosurePerLineRector;
use Eyrie\Bridge\Rector\TranslatableClosureRector;
use Rector\Config\RectorConfig;

return RectorConfig::configure()
    ->withRules([OneQueryClosurePerLineRector::class, TranslatableClosureRector::class]);
```

| Prima | Dopo |
|---|---|
| `$u->getEmail()`, quando restituisce la proprietà pubblica così com'è | `$u->email` |
| `substr($u->name, 0, 3)`, `strpos($u->name, 'a')` | `mb_substr($u->name, 0, 3)`, `mb_strpos($u->name, 'a')` |
| `isset($u->country->code)` | `$u->country?->code !== null` |
| `is_null($u->nickname)` | `$u->nickname === null` |

Ciò che PHP calcola prima della query, come `substr($search, 0, 3)`, non cambia. PHPStan segnala le closure che non hanno equivalente.

Un'altra regola converte le entità di Doctrine, e `eyrie-port` l'intera applicazione: vedi [Venire da Doctrine](doctrine.md).

[installer]: https://github.com/phpstan/extension-installer
