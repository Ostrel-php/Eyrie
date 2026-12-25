---
title: Atualizando
description: "O que fazer após cada atualização do Eyrie, e as alterações a verificar ao atualizar a partir da 0.12."
source_blob: be84e19f4352
---

Esta página diz o que fazer após atualizar o Eyrie, e lista as alterações que podem exigir uma mudança no seu código. O [changelog][changelog] lista todas as alterações de todas as versões.

## Após cada atualização

1. **Leia o changelog** de todas as versões entre a sua e a nova. As alterações que podem quebrar o seu código estão em "Changed" e "Removed", com a mudança a fazer.
2. **Limpe e aqueça o cache** das consultas traduzidas. O formato dos arquivos compilados pode mudar em qualquer versão, e uma nova versão pode traduzir uma closure de forma diferente.
   - Symfony: `bin/console cache:clear`, que também aquece o cache.
   - Laravel: `php artisan optimize:clear` e, depois, `php artisan optimize`.
   - Sem framework: exclua os arquivos do diretório de cache e, em seguida, chame `$db->warm()`: veja [Cache e runtimes](runtimes.md#sem-framework).
3. **Verifique as consultas e o esquema** na CI: `eyrie:lint` (Symfony) ou `eyrie:warm` (Laravel) e, depois, `eyrie:schema:check`. Uma nova versão pode indexar ou tipar uma coluna de forma diferente: quando `eyrie:schema:check` falha, gere uma migração e revise-a. Veja [Migrações](migrations.md).

## Regras de compatibilidade

A API pública é o que a documentação descreve, listado no [ADR 0014][adr-0014]. As classes e os métodos marcados como `@internal` não fazem parte dela, nem o SQL gerado, o conteúdo do diretório de cache, o painel do profiler e as mensagens de erro.

- **Antes da 1.0,** uma versão minor, como a 0.13, pode quebrar a API pública. Cada quebra é listada no changelog em "Changed" ou "Removed".
- **A partir da 1.0,** uma versão minor ou patch não quebra nada. Um recurso é descontinuado por pelo menos uma versão minor antes de ser removido em uma versão major, e cada versão major vem com um arquivo `UPGRADE-x.0.md`.

Para permanecer em uma versão minor antes da 1.0, exija-a com um til: `composer require ostrel-php/eyrie:~0.12.2` aceita 0.12.x e recusa 0.13.

## Da 0.12 para a próxima versão

Estas alterações estão na seção `[Unreleased]` do changelog, e farão parte da próxima versão.

### Exceções

Toda exceção que o Eyrie lança agora implementa `Eyrie\Exception\EyrieException`. Os usos indevidos lançam `Eyrie\Exception\LogicException` ou `Eyrie\Exception\InvalidArgumentException`, que estendem `\LogicException` e `\InvalidArgumentException`.

- **Os blocos `catch` existentes continuam funcionando:** `catch (\LogicException $e)` e `catch (\InvalidArgumentException $e)` continuam capturando essas exceções.
- **`catch (EyrieException $e)`** agora captura todas as exceções do Eyrie. Ele não captura os erros do PDO e do banco de dados, que continuam sendo `\PDOException`.
- **Um deadlock que cancela uma transação no MySQL** lança `Eyrie\Exception\TransactionCancelledException`, que estende `\PDOException`.

Veja [Erros](errors.md) e a [referência da API](../api/exceptions.md).

### Driver passado para `new Database()`

`new Database()` agora lança `Eyrie\Exception\InvalidArgumentException` quando seu `driver` difere do de um objeto `PDO` passado como está. O argumento era ignorado.

```php
use Eyrie\Database;

// throws now: the connection is PostgreSQL
new Database(\PDO::connect('pgsql:host=localhost;dbname=app'), __DIR__.'/var/eyrie', driver: 'mysql');

// with a PDO object, leave the driver out: it is read from the connection
new Database(\PDO::connect('pgsql:host=localhost;dbname=app'), __DIR__.'/var/eyrie');
```

Com uma closure, nada muda: o driver continua sendo `pgsql` por padrão, e uma closure que abre uma conexão de outro driver lança `Eyrie\Exception\LogicException` na primeira instrução.

### Gravações de várias entidades em uma transação

`insert()`, `update()`, `delete()`, `softDelete()` e `restore()` com várias entidades, e `Tracker::save()`, são executados em uma transação: todas as entidades são gravadas, ou nenhuma. Antes, no PostgreSQL e no MySQL, uma falha em uma instrução posterior podia deixar uma parte das entidades gravada.

- O código que capturava o erro para manter as entidades já gravadas deve agora gravá-las com uma chamada de cada vez.
- Dentro da sua própria `$db->transaction()`, as gravações usam um savepoint: o comportamento da sua transação não muda.

Veja [Escrevendo dados](writes.md#transações).

### Construtores internos

Os construtores de `Query` e `Tracker`, e `UntranslatableExpression::at()`, são internos. Crie uma consulta com `$db->from()` e um tracker com `$db->track()`. O código que chamava `new Query(...)` ou `new Tracker(...)` deve usar esses métodos.

### `wherePath()` com um operador desconhecido

`wherePath()` com um operador que não existe lança `Eyrie\Exception\InvalidArgumentException`. Ele lançava um `\UnhandledMatchError`. Substitua um `catch (\UnhandledMatchError $e)` em volta dele, se você tiver um.

## Dentro da 0.12

As versões 0.12.0 e 0.12.1 foram retiradas: suas tags apontavam para commits que foram removidos do histórico. A 0.12.2 contém o mesmo código que a 0.12.1. Exija `~0.12.2`.

A partir da 0.11, as versões 0.12 alteraram estes comportamentos:

- **`upsert()` e `insertMissing()` recusam uma entidade com `#[SoftDelete]`,** cuja linha excluída corresponderia à chave. Uma chamada com uma única entidade também é executada em uma transação.
- **Tenants:** os joins de `orderByPath()`, `wherePath()`, dos filtros e dos `include()` filtrados têm a condição do tenant. `orderByPath()` ou `wherePath()` através de uma entidade filtrada lança uma exceção, como faz uma closure. `link()` e `unlink()` recusam uma entidade ou um alvo de outro tenant.
- **MySQL e MariaDB:** `update()` de uma entidade inalterada com um `#[Tenant]` não lança mais `Eyrie\Exception\StaleEntityException` em uma conexão aberta sem `ATTR_FOUND_ROWS`.
- **`Database::$compiler`** é interno, como a sua classe: apenas seu `stats` pode ser lido.
- **As closures compiladas mudaram:** limpe e aqueça o cache na implantação.

[adr-0014]: https://github.com/Ostrel-php/Eyrie/blob/main/docs/adr/0014-public-api-and-compatibility.md
[changelog]: https://github.com/Ostrel-php/Eyrie/blob/main/CHANGELOG.md
