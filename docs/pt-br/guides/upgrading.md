---
title: Atualizando
description: "O que fazer depois de cada atualização do Eyrie, e as mudanças a verificar ao atualizar a partir da 0.12 ou da 1.0."
source_blob: 5df7806798b0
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

- **Antes da 1.0,** uma versão minor podia quebrar a API pública. Cada quebra é listada no changelog em "Changed" ou "Removed".
- **A partir da 1.0,** uma versão menor ou de correção não quebra nada, exceto uma consulta que ignorava um tenant ou um filtro sem avisar: agora ela pode lançar uma exceção. Um recurso fica obsoleto por pelo menos uma versão menor antes de ser removido em uma versão maior, e cada versão maior vem com um arquivo `UPGRADE-x.0.md`.
- **O [mapper de documentos](documents.md) é uma exceção:** ele é experimental, e pode mudar em uma versão minor.

Exija `ostrel-php/eyrie:^1.0`: o Composer então aceita todas as versões 1.x, sem quebra.

## Da 1.0 para a 1.1

Duas consultas funcionavam na 1.0 embora ignorassem um tenant ou um filtro. Agora elas lançam uma `Eyrie\Exception\LogicException`:

- **Uma entidade com um `#[Tenant]` lida por um join dentro de uma subconsulta,** como `array_any($p->comments, fn(Comment $c) => $c->author->name === $name)`, em um banco de dados sem tenant: ela lia as linhas de todos os tenants. Use a cópia de `forTenant()`, ou `allTenants()` quando é isso que você quer.
- **Uma consulta dentro de uma closure que parte de outra cópia do banco de dados,** com um filtro ou um tenant que a consulta em volta não tem: eles não eram aplicados. Parta da mesma cópia nas duas consultas.

No Symfony, um argumento de controller tipado com uma entidade agora é resolvido pelo Eyrie. Um resolver seu ainda vem primeiro quando a rota tem um `id`. Quando a rota cita o argumento, como `/posts/{post}`, dê ao seu uma prioridade acima de 110, ou coloque `#[MapEntity(disabled: true)]` no argumento: veja [Entidades nos controllers](symfony.md#entidades-nos-controllers).

O SQL gerado por `Query::count()` não ordena mais, e uma consulta que lançava uma exceção por causa de um filtro em outra entidade agora é executada: veja [Filtros para todas as consultas](queries.md#filtros-para-todas-as-consultas).

## Da 0.12 para a 1.0

Estas alterações fazem parte da 1.0.0. O `UPGRADE-1.0.md`, na raiz do repositório, as resume.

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

Exija `ostrel-php/eyrie:^1.0`: o Composer então aceita todas as versões 1.x, sem quebra.

A partir da 0.11, as versões 0.12 alteraram estes comportamentos:

- **`upsert()` e `insertMissing()` recusam uma entidade com `#[SoftDelete]`,** cuja linha excluída corresponderia à chave. Uma chamada com uma única entidade também é executada em uma transação.
- **Tenants:** os joins de `orderByPath()`, `wherePath()`, dos filtros e dos `include()` filtrados têm a condição do tenant. `orderByPath()` ou `wherePath()` através de uma entidade filtrada lança uma exceção, como faz uma closure. `link()` e `unlink()` recusam uma entidade ou um alvo de outro tenant.
- **MySQL e MariaDB:** `update()` de uma entidade inalterada com um `#[Tenant]` não lança mais `Eyrie\Exception\StaleEntityException` em uma conexão aberta sem `ATTR_FOUND_ROWS`.
- **`Database::$compiler`** é interno, como a sua classe: apenas seu `stats` pode ser lido.
- **As closures compiladas mudaram:** limpe e aqueça o cache na implantação.

[adr-0014]: https://github.com/Ostrel-php/Eyrie/blob/main/docs/adr/0014-public-api-and-compatibility.md
[changelog]: https://github.com/Ostrel-php/Eyrie/blob/main/CHANGELOG.md
