---
title: Ferramentas de qualidade do código
description: "Verificar e formatar as consultas com PHPStan, PHP-CS-Fixer e Rector."
source_blob: 856abdda50d0
---

O Eyrie traz uma regra para o PHPStan, uma para o PHP-CS-Fixer e uma para o Rector. Não há outro pacote para instalar, e cada regra só é carregada pela sua ferramenta.

| Ferramenta | O que a regra faz | Versão |
|---|---|---|
| [PHPStan](#phpstan) | aponta as closures de consulta que não podem ser traduzidas | 2.4 ou posterior |
| [PHP-CS-Fixer](#php-cs-fixer) | escreve uma consulta com uma chamada por linha | 3.95.5 ou posterior |
| [Rector](#rector) | escreve uma consulta com uma chamada por linha, e corrige closures | 2.9.3 ou posterior |

## PHPStan

Com o [phpstan/extension-installer][installer], não há nada a fazer. Sem ele, inclua a extensão:

```yaml
# phpstan.neon
includes:
    - vendor/ostrel-php/eyrie/extension.neon
```

Os erros das consultas aparecem então no editor e na CI, sem iniciar a aplicação:

```
Query closure: Expression cannot be translated to SQL: `$u->fullName()`
```

As closures são traduzidas pelo mesmo código usado na execução da consulta. Uma entidade com um mapeamento incorreto, que lança `Eyrie\Exception\MappingException` em tempo de execução, também é apontada, onde uma consulta a utiliza, com o mesmo prefixo de mensagem `Query closure:`.

- **As entidades devem poder ser carregadas pelo autoloader** do PHPStan: a regra lê seus atributos por reflexão. Elas podem quando o PHPStan usa o autoloader do Composer, que é o padrão.
- **Como no `eyrie:lint`,** a closure deve estar escrita na chamada, e seu parâmetro tipado com a entidade: `->where(fn(User $u) => ...)`.
- **As consultas sobre os [documentos](documents.md)** também são verificadas, de acordo com o que o MongoDB sabe fazer.
- **O PHPStan precisa saber que a consulta é do Eyrie.** Um `Database` injetado ou tipado basta. Um lido de um arquivo, como `$db = require __DIR__.'/bootstrap.php'`, é `mixed` para o PHPStan, que então não verifica nada: tipe-o com `/** @var \Eyrie\Database $db */`.
- **O identificador** dos dois tipos de erros, closures intraduzíveis e mapeamentos incorretos, é `eyrie.untranslatable`: use-o para ignorar um erro ou em uma baseline.

```yaml
# phpstan.neon
parameters:
    ignoreErrors:
        - identifier: eyrie.untranslatable
          path: src/Legacy/*
```

## PHP-CS-Fixer

O PHP informa apenas a linha de uma closure: nem sempre é possível distinguir duas consultas na mesma linha ([limitações](translation.md#erros)). A regra quebra a linha a cada chamada quando as closures de duas chamadas dividem uma linha. As outras consultas ficam como foram escritas.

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

O PHP-CS-Fixer não conhece os tipos: uma cadeia de outra biblioteca com os mesmos métodos, como `->where(fn ...)->sum(fn ...)`, também é formatada.

## Rector

A mesma regra, para um projeto que usa o Rector:

```php
// rector.php
use Eyrie\Bridge\Rector\OneQueryClosurePerLineRector;
use Rector\Config\RectorConfig;

return RectorConfig::configure()
    ->withRules([OneQueryClosurePerLineRector::class]);
```

O Rector conhece os tipos, então só as consultas do Eyrie mudam. Execute sua ferramenta de estilo depois dele: o Rector escreve `fn(` sem espaço. Ele não consegue quebrar a linha entre uma variável e sua primeira chamada: o PHPStan aponta as consultas que continuam ambíguas.

`TranslatableClosureRector` reescreve o que uma closure não consegue traduzir, quando existe um equivalente:

```php
// rector.php
use Eyrie\Bridge\Rector\OneQueryClosurePerLineRector;
use Eyrie\Bridge\Rector\TranslatableClosureRector;
use Rector\Config\RectorConfig;

return RectorConfig::configure()
    ->withRules([OneQueryClosurePerLineRector::class, TranslatableClosureRector::class]);
```

| Antes | Depois |
|---|---|
| `$u->getEmail()`, quando retorna a propriedade pública como ela é | `$u->email` |
| `substr($u->name, 0, 3)`, `strpos($u->name, 'a')` | `mb_substr($u->name, 0, 3)`, `mb_strpos($u->name, 'a')` |
| `isset($u->country->code)` | `$u->country?->code !== null` |
| `is_null($u->nickname)` | `$u->nickname === null` |

O que o PHP calcula antes da consulta, como `substr($search, 0, 3)`, não muda. O PHPStan aponta as closures que não têm equivalente.

Outra regra converte as entidades do Doctrine, e o `eyrie-port` a aplicação inteira: veja [Vindo do Doctrine](doctrine.md).

[installer]: https://github.com/phpstan/extension-installer
