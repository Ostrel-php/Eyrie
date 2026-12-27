---
title: Erros e solução de problemas
description: Todas as exceções que o Eyrie lança, quando são lançadas e o que fazer, e as soluções para os problemas frequentes.
source_blob: 6bbf9acca551
---

O Eyrie falha cedo e de forma visível: uma closure que não pode ser traduzida, um mapeamento incorreto ou um uso indevido lança uma exceção com uma mensagem que nomeia a classe, a propriedade ou a linha com problema. Nada é avaliado silenciosamente em PHP no lugar, e nada é carregado sem você saber.

Esta página lista as exceções e, em seguida, os problemas frequentes com sua causa e sua correção. A [referência da API das exceções](../api/exceptions.md) fornece as declarações delas.

## Capturando os erros do Eyrie

Toda exceção do Eyrie implementa a interface `Eyrie\Exception\EyrieException` e estende uma exceção do PHP (`\LogicException`, `\InvalidArgumentException`, `\RuntimeException` ou `\PDOException`). Cada uma pode ser capturada pela sua própria classe, pela classe do PHP que ela estende, ou todas juntas:

```php
use Eyrie\Exception\EyrieException;
use Eyrie\Exception\StaleEntityException;

try {
    $db->update($profile);
} catch (StaleEntityException $e) {
    // one case
} catch (EyrieException $e) {
    // any other exception of Eyrie
} catch (\PDOException $e) {
    // an error of the database, such as a duplicate key
}
```

Os erros do próprio banco de dados não são encapsulados: eles são a `\PDOException` do PDO (veja [Erros do banco de dados](#erros-do-banco-de-dados)), e a `MongoDB\Driver\Exception\Exception` da extensão para os [documentos](documents.md). Duas exceções do Eyrie também estendem `\PDOException`, `LockNotAvailableException` e `TransactionCancelledException`: coloque o `catch` delas antes do de `\PDOException`.

## Classes de exceção

Todas as classes estão no namespace `Eyrie\Exception`.

| Exceção | Estende | Lançada quando | O que fazer |
|---|---|---|---|
| `UntranslatableExpression` | `\LogicException` | Uma closure de consulta não pode ser traduzida para SQL, ou para o MongoDB: quando a consulta é executada pela primeira vez, por `toSql()` ou `toCommand()`, ou por `warm()`. A mensagem fornece a expressão, seu arquivo e sua linha. | Reescreva a expressão com o que [a tradução suporta](translation.md). A [regra do PHPStan e o `eyrie:lint`](code-tools.md#phpstan) a apontam antes que o código seja executado. |
| `MappingException` | `\LogicException` | Os atributos ou os tipos de uma entidade são inválidos, como uma chave primária ausente, um tipo de propriedade que não pode ser armazenado, um `#[Version]` que não é um `int`, duas propriedades em uma mesma coluna. Lançada quando a entidade é usada pela primeira vez. Também lançada quando uma coluna contém um valor que não pode ser lido na sua propriedade (que não é JSON, um objeto de valor incompleto). | Corrija a entidade: a mensagem nomeia a classe e a propriedade. Veja [Tipos de propriedades](types.md) e [Relações](relations.md). |
| `StaleEntityException` | `\RuntimeException` | `update()`, `delete()`, `softDelete()`, `restore()` ou `Tracker::save()` não encontrou nenhuma linha para uma entidade com um `#[Version]` (alterada ou excluída desde que foi carregada), ou para uma entidade com um `#[Tenant]` (linha de outro tenant, ou ausente). Sua propriedade pública `$entity` é a entidade recusada. | Carregue a entidade novamente e aplique a alteração outra vez, ou mostre o conflito. Veja [Detectando alterações concorrentes](writes.md#detectando-alterações-concorrentes). |
| `LockNotAvailableException` | `\PDOException` | Uma consulta com `forUpdate(noWait: true)` ou `forShare(noWait: true)` encontrou linhas bloqueadas por outra transação. | Tente novamente mais tarde, ou informe ao usuário que as linhas estão sendo editadas. Veja [Bloqueando linhas](queries.md#bloqueando-linhas). |
| `TransactionCancelledException` | `\PDOException` | O MySQL ou o MariaDB cancelou a transação inteira após um deadlock: lançada pela instrução que o sofreu, com o SQLSTATE `40001`, e por qualquer instrução enviada depois dela na mesma transação. | Execute a transação inteira novamente desde o início. Veja [Deadlocks](writes.md#deadlocks-no-mysql-e-no-mariadb). |
| `WriteConflictException` | `\RuntimeException` | No [MongoDB](documents.md#transações), outra transação alterou o mesmo documento: a transação inteira é cancelada. | Execute de novo a transação inteira desde o início, com os documentos carregados novamente. |
| `InvalidCursorException` | `\InvalidArgumentException` | O cursor passado para `Query::page()` está malformado, ou foi criado para uma consulta com outra ordenação: `The cursor is invalid, or was built for another sort.` | O cursor geralmente vem de uma URL: responda com um HTTP 400, ou recomece a partir da primeira página. |
| `MigrationException` | `\RuntimeException` | Uma migração não pode ser gerada ou executada: uma migração alterada depois de ter sido executada, uma migração ainda não executada durante a comparação, uma instrução que falhou, uma migração apenas com comentários, nenhuma entidade encontrada. | Leia a mensagem: ela nomeia a migração e a correção. Veja [Migrações](migrations.md). |
| `LogicException` | `\LogicException` | Um uso incorreto do Eyrie, a corrigir no código: uma consulta sem o seu tenant, `forUpdate()` fora de uma transação, a leitura de uma referência, uma relação desconhecida, o `include()` de uma relação que não pode ser nula cuja linha pertence a outro tenant, uma consulta dentro de uma closure em outra cópia do banco de dados, `upsert()` em uma entidade com `#[Version]`, um recurso que o banco de dados não tem. | Corrija o código: a mensagem diz o que é esperado. |
| `InvalidArgumentException` | `\InvalidArgumentException` | Um valor que o Eyrie não aceita: um driver não suportado, um parâmetro de SQL bruto que não é um escalar, entidades de classes diferentes em um mesmo `upsert()`, um alvo da classe errada em `link()`, um nome de procedimento inválido, um tamanho de página menor que 1. | Corrija o valor informado: a mensagem o nomeia. |
| `RuntimeException` | `\RuntimeException` | Um erro do ambiente, como um diretório de cache em que não é possível escrever. | Corrija o ambiente, como as permissões do diretório de cache. |

## Erros do banco de dados

O Eyrie não verifica o que o banco de dados verifica. Uma restrição violada lança a `\PDOException` do PDO, com o SQLSTATE em `getCode()` e a mensagem do banco de dados:

| Problema | PostgreSQL | MySQL, MariaDB | SQLite |
|---|---|---|---|
| Chave primária ou valor único duplicado | `23505` | `23000` | `23000` |
| Chave estrangeira que não referencia nenhuma linha, ou linha ainda referenciada | `23503` | `23000` | `23000` |
| `null` em uma coluna `NOT NULL` | `23502` | `23000` | `23000` |

Esses valores de SQLSTATE são definidos por cada banco de dados ([PostgreSQL][pg-errors], [MySQL][mysql-errors]). No MySQL, no MariaDB e no SQLite, `$e->errorInfo[1]` contém o número de erro preciso do driver.

```php
try {
    $db->insert(new User('ada@example.com'));
} catch (\PDOException $e) {
    if ('23505' === $e->getCode()) {   // PostgreSQL
        // the email is taken
    } else {
        throw $e;
    }
}
```

Para evitar o erro em vez de capturá-lo, [`insertMissing()`](writes.md#inserindo-ou-atualizando-por-uma-chave-única) deixa as linhas existentes inalteradas.

## Solução de problemas

### "Typed property ... must not be accessed before initialization"

```
Error: Typed property App\Entity\Order::$user must not be accessed before initialization
```

Esse `\Error` vem do PHP, não do Eyrie. A propriedade nunca recebeu um valor. Três causas são frequentes:

- **Uma relação que não foi carregada.** O Eyrie nunca carrega uma relação por conta própria: adicione-a à consulta com `include(fn(Order $o) => $o->user)`. Veja [Carregando relações](relations.md#carregando-relações).
- **Uma chave primária lida antes da inserção.** Um id gerado recebe seu valor de `insert()`.
- **Uma coluna preenchida pelo banco de dados.** Uma propriedade deixada não inicializada na inserção recebe o valor padrão da sua coluna na linha, mas continua não inicializada no objeto. Dê a ela um valor em PHP, marque-a com `#[Generated]` para lê-la de volta, ou carregue a entidade novamente.

### "lambdas have the same signature on lines ..."

```
2 lambdas have the same signature on lines 42-42 of src/Repository/OrderQueries.php: put them on separate lines
```

O PHP informa apenas a linha de uma closure, não sua coluna. Quando duas consultas em uma mesma linha têm closures com o mesmo operador, os mesmos parâmetros e as mesmas variáveis, o Eyrie não consegue saber qual delas é executada. Coloque cada chamada da consulta na sua própria linha, ou deixe a [regra do PHP-CS-Fixer ou do Rector](code-tools.md#php-cs-fixer) fazer isso.

### "has a #[Tenant]: choose it with forTenant()"

```
App\Entity\Invoice has a #[Tenant]: choose it with forTenant(), or read every tenant with allTenants()
```

Uma `Eyrie\Exception\LogicException`. A entidade tem um `#[Tenant]`, e o banco de dados não foi informado de qual tenant ler ou gravar. Use a cópia retornada por `$db->forTenant($customer)`, ou `$db->allTenants()` para a administração e os comandos. Veja [Tenants](soft-delete-and-tenants.md#tenants).

### "forUpdate() needs a transaction"

```
forUpdate() needs a transaction: the rows would be unlocked at once
```

Uma `Eyrie\Exception\LogicException`, também para `forShare()`. Um bloqueio dura até o fim da transação: fora de uma, ele terminaria com a instrução. Execute a consulta, e as gravações que dependem do bloqueio, dentro de [`$db->transaction()`](writes.md#transações).

### "This ... is a reference"

```
This App\Entity\Customer is a reference: only its primary key is known, load it to read the rest
```

Uma `Eyrie\Exception\LogicException`. O objeto vem de [`$db->reference()`](writes.md#referenciando-uma-entidade-sem-carregá-la), que conhece apenas a chave primária. Carregue a entidade com uma consulta quando precisar das suas outras propriedades.

### "has no primary key value: insert it first"

```
App\Entity\User has no primary key value: insert it first
```

Uma `Eyrie\Exception\LogicException`. A entidade foi passada para `update()`, `delete()` ou como relação antes de ser inserida. Insira-a antes, ou na mesma chamada de `insert()` que as entidades que fazem referência a ela.

### Uma chave estrangeira virou NULL depois de update()

Nenhum erro é lançado. A entidade foi lida com `include()` de um banco de dados com um [filtro](queries.md#filtros-para-todas-as-consultas) ou um [tenant](soft-delete-and-tenants.md#tenants) que oculta a entidade relacionada, então a sua propriedade é `null`. Depois, uma **cópia** dela foi atualizada: um `clone`, ou uma entidade recuperada de uma sessão, de um cache ou de uma fila. O Eyrie só protege a chave estrangeira do objeto que a consulta retornou.

Grave a cópia com [`$db->track($copy)`](queries.md#atualizando-a-cópia-de-uma-entidade-com-uma-relação-oculta), que grava apenas as colunas alteradas.

### Consultas que não correspondem ao código após uma implantação

Após uma implantação ou uma atualização do Eyrie, as consultas falham com uma coluna desconhecida, ou não veem uma alteração de uma entidade. Em produção (`autoReload` definido como `false`, como as bridges fazem fora do modo debug), uma closure traduzida é lida do diretório de cache sem verificar seu arquivo-fonte. Um cache deixado pela versão anterior mantém o SQL anterior.

Limpe o diretório de cache a cada implantação e, em seguida, aqueça-o: `bin/console cache:clear` com o Symfony, `php artisan optimize:clear` e depois `php artisan optimize` com o Laravel, ou exclua o diretório passado para `new Database()` e chame [`$db->warm()`](runtimes.md#aquecendo-o-cache).

### "Cannot write in the cache directory"

Uma `Eyrie\Exception\RuntimeException`. O usuário que executa o PHP não consegue criar arquivos no diretório de cache passado para `new Database()`. Corrija as permissões dele, ou escolha outro diretório.

### "eyrie.php must return the migrations"

```
No eyrie.php in /app: run the commands from the directory of this file, which ends with return new Eyrie\Schema\Migrations($database, __DIR__.'/migrations', [__DIR__.'/src']);
/app/eyrie.php must return the migrations: return new Eyrie\Schema\Migrations($database, __DIR__.'/migrations', [__DIR__.'/src']);
```

`vendor/bin/eyrie` procura um arquivo `eyrie.php` no diretório atual, que deve retornar (`return`) um objeto `Migrations`. Execute o comando a partir da raiz do projeto, e verifique se o arquivo termina com `return new Migrations(...)`. Veja [Sem framework](migrations.md#sem-framework).

### "Eyrie needs the character set utf8mb4"

```
Eyrie needs the character set utf8mb4: add charset=utf8mb4 to the DSN of the connection
```

Uma `Eyrie\Exception\LogicException`, no MySQL e no MariaDB. Adicione `charset=utf8mb4` ao DSN: `mysql:host=localhost;dbname=app;charset=utf8mb4`. As URLs das bridges Symfony e Laravel já o adicionam. Veja [MySQL e MariaDB](mysql.md).

### "The connection uses the driver ..."

O Eyrie escolheu seu dialeto SQL para um banco de dados, e a conexão é de outro. Duas mensagens:

```
The connection uses the driver mysql, not pgsql: the driver is only needed with a closure
```

Uma `Eyrie\Exception\InvalidArgumentException` vinda do construtor: um `\PDO` foi passado com um argumento `driver:` diferente dele. Remova o argumento, já que o driver é lido da conexão.

```
The connection uses the driver mysql: give it to the constructor, new Database(..., driver: 'mysql'). In Symfony or Laravel, use a URL of this database, such as mariadb:// or ?serverVersion=11.8-MariaDB
```

Uma `Eyrie\Exception\LogicException` na primeira instrução: a conexão é aberta por uma closure, e o argumento `driver:` está ausente (o padrão é `pgsql`) ou errado. Informe o driver da conexão: `pgsql`, `mysql`, `mariadb` ou `sqlite`. Para um servidor MariaDB, o driver é `mariadb`, não `mysql`.

### Deadlocks no MySQL e no MariaDB

Uma instrução lança uma `Eyrie\Exception\TransactionCancelledException`, cujo SQLSTATE é `40001`: `The database cancelled the transaction after a deadlock: run it again from its beginning`. O MySQL e o MariaDB reverteram a transação inteira. Capture o erro fora de `$db->transaction()` e execute a transação inteira novamente: veja [o exemplo de nova tentativa](writes.md#deadlocks-no-mysql-e-no-mariadb). Bloquear as linhas na mesma ordem em todas as transações torna os deadlocks mais raros.

[pg-errors]: https://www.postgresql.org/docs/current/errcodes-appendix.html
[mysql-errors]: https://dev.mysql.com/doc/mysql-errors/8.4/en/server-error-reference.html
