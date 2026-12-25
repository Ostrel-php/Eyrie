---
title: Como o Eyrie funciona
description: Como o Eyrie traduz as closures, as armazena em cache, executa as consultas, grava as entidades, carrega as relações e gerencia a conexão.
source_blob: bed2fe853a2f
---

Esta página explica as ideias por trás do Eyrie em um só lugar. Os outros guias se baseiam nelas: leia-a uma vez e volte quando um comportamento surpreender você.

## As closures são traduzidas, nunca executadas

Uma consulta é construída a partir de closures, como `fn(User $u) => $u->age >= $min`. O Eyrie nunca as chama. Ele lê o arquivo-fonte de cada closure, analisa o código dela e traduz a expressão para SQL:

```php
use App\Entity\User;
use App\Entity\UserStatus;
use Eyrie\Database;

/** @var Database $db */
$min = 18;

$adults = $db->from(User::class)
    ->where(fn(User $u) => $u->age >= $min)
    ->toList();
// SELECT t0."id", ... FROM "users" t0 WHERE (t0."age" >= ?)   parameters: [18]
```

A entidade `User` e o enum `UserStatus` são definidos em [Primeiros passos](../getting-started.md#mapeando-uma-entidade).

- As partes da expressão que leem a entidade (`$u->age`) se tornam SQL.
- As partes que não a leem (`$min`, `$this->limit`, `new \DateTimeImmutable('-30 days')`, uma constante) são calculadas em PHP quando a consulta é executada e enviadas como parâmetros. Um valor nunca é escrito no SQL, então o SQL traduzido não muda de uma chamada para outra.
- Uma expressão que não tem equivalente em SQL, como uma chamada a um método da entidade, lança uma `Eyrie\Exception\UntranslatableExpression`, com a expressão, seu arquivo e sua linha. Nada é avaliado em memória no lugar: uma consulta ou é executada no banco de dados, ou falha.

As [Regras de tradução](translation.md) listam os operadores e as funções que uma closure pode usar.

### Quando a tradução acontece

Construir uma consulta (`where()`, `orderBy()`, `select()`...) apenas armazena as closures. Elas são traduzidas:

- quando a consulta é executada pela primeira vez, ou quando `toSql()` é chamado nela;
- antecipadamente, por `Database::warm()`, que o bundle Symfony executa no `cache:warmup` e o service provider Laravel no `php artisan optimize` (veja [Cache e runtimes](runtimes.md#aquecendo-o-cache));
- sem executar a aplicação, pela [regra do PHPStan](code-tools.md#phpstan) e pelo comando `eyrie:lint` do bundle Symfony.

Execute uma das duas últimas na CI: uma closure intraduzível é então encontrada antes da produção.

## O cache

Traduzir uma closure significa analisar o arquivo-fonte dela: alguns milissegundos. O Eyrie faz isso uma única vez por closure e, depois, guarda o resultado:

- em memória, durante a vida do processo (o modo worker o reutiliza em cada requisição);
- como um arquivo PHP por closure no diretório de cache passado para `Database`, lido através do opcache por todos os processos php-fpm.

Uma closure é identificada pelo seu lugar no código-fonte: seu arquivo e suas linhas. O PHP fornece apenas a linha de uma closure, então duas consultas na mesma linha nem sempre podem ser distinguidas. Coloque-as em linhas separadas, ou deixe o [PHP-CS-Fixer ou o Rector](code-tools.md) fazer isso ([limitações](translation.md#erros)).

Com `autoReload: true` (o padrão), o Eyrie verifica a data de modificação do arquivo-fonte e traduz uma closure novamente quando o arquivo dela mudou. Em produção, defina `autoReload: false`, limpe o diretório de cache a cada implantação e, em seguida, aqueça-o. O guia [Cache e runtimes](runtimes.md) traz os detalhes para cada runtime.

## As consultas só são executadas por um método terminal

Cada operador retorna uma nova `Query` e deixa a original inalterada: uma consulta pode ser guardada, repassada e estendida sem efeitos colaterais.

```php
$active = $db->from(User::class)->where(fn(User $u) => $u->status === UserStatus::Active);
$adults = $active->where(fn(User $u) => $u->age >= 18);   // $active is unchanged
```

Nada é enviado ao banco de dados até que um método terminal seja chamado:

| Método terminal | Executa |
|---|---|
| `toList()`, `first()` | um `SELECT` das linhas, ou da primeira (`null` quando não há nenhuma) |
| `foreach ($query as $row)` | um `SELECT` lido em lotes de 1.000 linhas |
| `count()`, `any()` | um `SELECT COUNT(*)`, ou um `SELECT EXISTS (...)` |
| `sum()`, `average()`, `min()`, `max()` | uma agregação |
| `page()` | uma página de linhas, com os cursores da próxima página e da anterior |
| `delete()`, `update()`, `softDelete()` | um único `DELETE` ou `UPDATE` em conjunto, sem carregar as linhas |
| `groupBy(...)->toList()`, `->first()`, `->count()` | uma consulta `GROUP BY` |

`toSql()` traduz a consulta e retorna seu SQL e seus parâmetros, sem executá-la. Cada método terminal executa a consulta novamente: os resultados não são armazenados em cache. A [referência da API](../api/query.md) descreve todos os métodos.

## As gravações são explícitas

O Eyrie não tem unit of work: carregar uma entidade não a rastreia, e não há `flush()`. Cada método de escrita executa suas instruções quando é chamado, e apenas para as entidades que recebe:

```php
$user->nickname = 'ada';
$db->update($user);            // UPDATE "users" SET ... WHERE "id" = ?
```

- `insert()`, `update()`, `delete()`, `softDelete()` e `restore()` recebem uma ou várias entidades. Com várias, suas instruções são executadas em uma única transação: todas as entidades são gravadas, ou nenhuma. `upsert()` sempre é executado em uma transação.
- `transaction()` agrupa suas próprias chamadas: confirmada (commit) quando a closure retorna, revertida (rollback) quando ela lança uma exceção. No MySQL e no MariaDB, um deadlock lança uma `Eyrie\Exception\TransactionCancelledException`: execute a closure inteira novamente.
- O rastreamento de alterações é opcional: `$db->track($user)` tira um snapshot, e `save()` no `Tracker` retornado grava apenas as colunas alteradas desde então, em uma única transação.

O guia [Escrevendo dados](writes.md) aborda todas as gravações.

## As relações são carregadas explicitamente

O Eyrie nunca carrega uma relação por conta própria: não há lazy loading, então nenhuma consulta oculta é executada por entidade (o problema "N+1"). Uma consulta carrega as relações nomeadas por `include()`:

```php
// Order has a many-to-one relation $user, mapped as in the Relations guide
$orders = $db->from(Order::class)->include(fn(Order $o) => $o->user)->toList();
```

Uma relação que não foi carregada permanece não inicializada, e lê-la lança um `Error` do PHP ("must not be accessed before initialization"). A correção é adicionar a relação ao `include()`. Veja [Carregando relações](relations.md#carregando-relações).

## Cópias do banco de dados

Alguns métodos de `Database` retornam uma cópia e deixam o original inalterado:

- `filtered(...$filters)` adiciona as condições de objetos `Eyrie\Filter` a todas as consultas da cópia ([Filtros para todas as consultas](queries.md#filtros-para-todas-as-consultas));
- `forTenant($tenant)` lê e grava apenas as linhas de um tenant, e `allTenants()` as linhas de todos os tenants ([Soft delete e tenants](soft-delete-and-tenants.md)).

Uma cópia compartilha a conexão, o cache e o estado da transação com o original: uma gravação feita através da cópia, dentro de `$db->transaction()`, faz parte dessa transação.

## A conexão

`Database` recebe um objeto `\PDO` ou uma closure que retorna um:

- Um objeto `\PDO` é usado como está e nunca é substituído.
- Uma closure é chamada pela primeira instrução, então criar o objeto `Database` não precisa do banco de dados. Em um worker de longa duração, o Eyrie verifica a conexão antes de uma instrução que vem depois de um segundo de inatividade ou de um erro, e chama a closure novamente quando a conexão foi perdida. Uma instrução nunca é executada duas vezes, e uma transação nunca continua em outra conexão: a instrução que perdeu a conexão lança sua `\PDOException`.

Com uma closure, informe o argumento `driver` quando o banco de dados não for o PostgreSQL, já que a conexão ainda não está aberta para identificá-lo. Os erros do banco de dados são lançados como `\PDOException`; os erros do Eyrie implementam `Eyrie\Exception\EyrieException` ([Erros e solução de problemas](errors.md)).
