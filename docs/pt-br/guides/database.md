---
title: Funções e triggers
description: Mantenha as funções, os procedimentos e os triggers do PostgreSQL com o código, use-os a partir das entidades e das consultas, e execute SQL bruto.
source_blob: 203b966a84e4
---

Algumas regras são mais bem garantidas pelo banco de dados, como um total que deve estar correto, seja quem for que grave a linha. O Eyrie mantém o SQL delas no seu projeto, acompanha suas alterações nas migrações e permite que as entidades e as closures as usem.

Esta página mostra o SQL do PostgreSQL. [No MySQL](mysql.md#funções-procedimentos-e-triggers), os arquivos são escritos de outra forma; o SQLite não tem código armazenado.

## Funções e procedimentos

Escreva cada um em um arquivo `.sql` do diretório das funções, com `CREATE OR REPLACE`. Esse diretório é definido pela opção `functions`:

| Configuração | Opção | Padrão |
|---|---|---|
| Symfony | `eyrie.functions` em `config/packages/eyrie.yaml` | `%kernel.project_dir%/database` |
| Laravel | `functions` em `config/eyrie.php` | `database_path('functions')` |
| [Sem framework](migrations.md#sem-framework) | o argumento `functions:` de `new Migrations()` | nenhum: nenhuma função é acompanhada |

Veja [Configuração](configuration.md) para todas as opções.

```sql
-- database/set_line_total.sql
CREATE OR REPLACE FUNCTION set_line_total() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    NEW.total := NEW.unit_price * NEW.quantity;
    RETURN NEW;
END $$;
```

`eyrie:migrations:generate` executa esses arquivos em uma transação que ele cancela, e pergunta ao PostgreSQL o que mudou: uma nova função, ou outro corpo, vai para a próxima migração. `eyrie:schema:check` faz o mesmo na CI. Um arquivo pode usar a função de outro, quaisquer que sejam seus nomes. Não execute esses comandos em um banco de dados de produção sob carga: eles bloqueiam por um momento as tabelas dos triggers.

Quando o arquivo de uma função desaparece, a próxima migração propõe removê-la, como comentário. A opção `ignored_functions` (`ignoredFunctions:` de `new Migrations()`) lista as funções e os triggers a manter, por nome ou padrão, como `pgcrypto_*`: a remoção deles nunca é proposta.

## Triggers

Um trigger é declarado na sua entidade, e sua função é escrita em um arquivo:

```php
#[Entity(table: 'order_lines')]
#[Trigger(before: ['insert', 'update'], function: 'set_line_total')]
final class OrderLine
{
    public private(set) int $id;

    #[Generated]
    public private(set) int $total;

    public function __construct(public int $unitPrice, public int $quantity)
    {
    }
}

$db->insert($line);
echo $line->total;   // computed by the trigger
```

| Opção | Significado |
|---|---|
| `before`, `after` | As operações: `insert`, `update`, `delete`, `truncate` |
| `function` | A função a executar |
| `name` | O nome do trigger, por padrão o da função |
| `when` | Uma condição SQL, como `'NEW.price <> OLD.price'` |
| `each` | `row`, por padrão, ou `statement` |

Os triggers exigem o PostgreSQL 14 ou posterior. Uma nova versão de uma função não recalcula as linhas existentes: adicione um `UPDATE` à migração quando for necessário.

## Valores calculados pelo banco de dados

Uma propriedade com `#[Generated]` nunca é gravada. Ela é lida novamente após cada `insert()`, `update()` e `save()`, sem outra consulta.

Para um cálculo na mesma linha, nenhum trigger é necessário: `#[Generated('unit_price * quantity')]` cria uma coluna calculada pelo PostgreSQL. Apenas o trabalho de um trigger `before` é lido novamente: carregue a entidade novamente depois de um trigger `after` que a altere.

## Funções nas closures

Um método estático ou uma função com `#[SqlFunction]` representa uma função do banco de dados. Sua assinatura fornece os tipos:

```php
use Eyrie\Mapping\SqlFunction;

final class Text
{
    #[SqlFunction('similarity')]
    public static function similarity(string $a, string $b): float
    {
        throw new \LogicException('Only available in a query');
    }

    #[SqlFunction(expression: '{0} ILIKE {1}')]
    public static function like(string $text, string $pattern): bool
    {
        throw new \LogicException('Only available in a query');
    }
}

$db->from(Product::class)->where(fn(Product $p) => Text::similarity($p->name, $search) > 0.4);
```

Uma consulta nunca chama o corpo PHP (exceto no [SQLite](sqlite.md#o-que-difere-do-postgresql), que o executa): ele pode lançar uma exceção, ou fazer o mesmo cálculo, para as closures que você também usa em entidades carregadas.

O atributo recebe ou `name`, a função do banco de dados chamada com os argumentos em ordem, ou `expression`, qualquer SQL com `{0}`, `{1}`... para os argumentos por posição, o que cobre os operadores. Informar os dois, ou nenhum, lança uma `Eyrie\Exception\InvalidArgumentException` quando o atributo é lido.

## Procedimentos

`call()` executa um procedimento e retorna seus parâmetros `OUT` e `INOUT` pelo nome:

```php
$result = $db->call('close_month', 2026, 3);          // CALL close_month(?, ?)
$result = $db->call('close_month', year: 2026, month: 3);
```

- Os argumentos são os parâmetros `IN` e `INOUT`, por posição ou por nome. Eles são enviados como parâmetros, convertidos como nas consultas (datas, enums, objetos de valor).
- O resultado é um array dos parâmetros `OUT` e `INOUT`, por nome, como o banco de dados os retorna. Um procedimento sem esses parâmetros retorna `[]`.
- O nome, possivelmente com seu esquema (`accounting.close_month`), não pode ser um parâmetro: ele é verificado, e um nome que não é um identificador válido lança uma `Eyrie\Exception\InvalidArgumentException`.
- No SQLite, que não tem código armazenado, `call()` lança uma `Eyrie\Exception\LogicException`.
- No MySQL e no MariaDB, um argumento `IN` ou `INOUT` ausente, ou um argumento que o procedimento não tem, lança uma `Eyrie\Exception\InvalidArgumentException`.
- Um erro gerado pelo procedimento lança a `\PDOException` do PDO.

Veja [`call()`](../api/database.md#call) na referência da API.

## Funções que retornam linhas

Uma função que retorna as linhas de uma tabela (`RETURNS SETOF customers`) é consultada como a tabela:

```php
$db->from(Customer::class, function: 'inactive_customers', arguments: [$since])
    ->where(fn(Customer $c) => $c->phone !== null)
    ->toList();                                       // FROM inactive_customers(?) t0
```

Os argumentos são enviados como parâmetros. A função deve retornar as colunas da tabela da entidade. Apenas o PostgreSQL tem esse tipo de função: no MySQL, no MariaDB e no SQLite, `from()` com um `function` lança uma `Eyrie\Exception\LogicException`.

## SQL bruto

Para uma instrução que uma consulta não consegue expressar, três métodos executam o SQL como está escrito:

```php
use Eyrie\Database;

$rows = $db->fetchAll('SELECT id, email FROM users WHERE age >= ?', [18]);
// [[1, 'ada@example.com'], [2, 'alan@example.com']]

foreach ($db->iterate('SELECT id, email FROM users WHERE status = ?', [UserStatus::Active->value]) as [$id, $email]) {
    // one row at a time
}

$count = $db->execute('UPDATE users SET status = ? WHERE id = ?', ['disabled', 7]);
```

| Método | Retorna |
|---|---|
| [`fetchAll($sql, $params)`](../api/database.md#fetchall) | todas as linhas, como uma lista de listas: os valores de cada linha na ordem do `SELECT`, como o PDO os retorna (nenhuma entidade, nenhuma conversão dos resultados) |
| [`iterate($sql, $params)`](../api/database.md#iterate) | um `Generator` das mesmas linhas, uma de cada vez |
| [`execute($sql, $params)`](../api/database.md#execute) | o número de linhas afetadas, para uma instrução que não retorna nenhuma |

- Cada parâmetro é escrito `?` no SQL e informado na lista `$params`, na mesma ordem. Os valores são vinculados pelo PDO, nunca concatenados ao SQL.
- Um parâmetro é um `int`, um `float`, um `bool`, uma `string`, `null`, ou um objeto convertido como nas consultas: uma data é escrita no formato que o Eyrie armazena (com seu fuso horário no PostgreSQL, em UTC no MySQL, no MariaDB e no SQLite), um enum fornece seu valor, um objeto de valor seu valor armazenado, e um objeto com `__toString()` seu texto. Para uma coluna do tipo `DATE`, informe `$date->format('Y-m-d')`. Um array lança uma `Eyrie\Exception\InvalidArgumentException` (`A value of type array cannot be sent to the database`): informe seus valores um a um, ou codifique-o com `json_encode()`.
- `iterate()` não copia as linhas para um array PHP, mas o PostgreSQL envia o resultado inteiro ao PDO antes da primeira linha, e o MySQL também. Para um resultado grande, um [`foreach` em uma consulta](queries.md#lendo-muitas-linhas) o lê em lotes.
- O MySQL e o MariaDB contam as linhas cujos valores mudaram, e não as linhas encontradas, a menos que a conexão tenha sido aberta com `\Pdo\Mysql::ATTR_FOUND_ROWS`, como fazem as bridges Symfony e Laravel (veja [MySQL](mysql.md)).
- Para obter entidades, use [`fromSql()`](queries.md#entidades-a-partir-de-sql-puro): o tenant, a exclusão lógica e os filtros se aplicam às suas linhas.
- O Eyrie não altera o SQL destes métodos: os [filtros](queries.md#filtros-para-todas-as-consultas), os [tenants e a exclusão lógica](soft-delete-and-tenants.md) **não** são aplicados. Adicione você mesmo as condições deles.
- As instruções são passadas ao [logger de consultas](#registrando-as-instruções) e executadas na transação atual: envolva várias delas em [`$db->transaction()`](writes.md#transações) para torná-las atômicas.
- Uma instrução recusada pelo banco de dados lança a `\PDOException` do PDO.

Para todo o resto, `$db->pdo` é a própria conexão PDO, aberta no primeiro uso quando o banco de dados recebeu uma closure. Prefira os métodos acima, que passam pelo logger, pela reconexão dos workers e pela detecção de deadlocks; e nunca inicie uma transação nela: use `$db->transaction()`.

## Registrando as instruções

Toda instrução que o Eyrie executa, vinda das consultas, das gravações e do SQL bruto, é passada a um logger depois de ser bem-sucedida. Um logger implementa [`Eyrie\QueryLogger`](../api/extension.md#querylogger) e é passado ao construtor:

```php
use Eyrie\Database;
use Eyrie\QueryLogger;

final class EchoLogger implements QueryLogger
{
    public function log(string $sql, array $params, float $milliseconds): void
    {
        printf("%.1f ms  %s\n", $milliseconds, $sql);
    }
}

$db = new Database($pdo, __DIR__.'/var/eyrie', logger: new EchoLogger());
```

`$sql` é a instrução como enviada ao banco de dados, `$params` os valores dos seus parâmetros após a conversão, e `$milliseconds` sua duração. Uma instrução que falha não é registrada: ela lança uma exceção.

No Symfony, o bundle passa seu próprio logger no modo debug, que alimenta o [profiler](symfony.md#profiler). Ele não passa nenhum em produção.

Como exemplo, um adaptador para um logger PSR-3, que precisa do pacote `psr/log` (que não é uma dependência do Eyrie):

```php
use Eyrie\QueryLogger;
use Psr\Log\LoggerInterface;

final class PsrQueryLogger implements QueryLogger
{
    public function __construct(private LoggerInterface $logger)
    {
    }

    public function log(string $sql, array $params, float $milliseconds): void
    {
        $this->logger->debug($sql, ['params' => $params, 'ms' => $milliseconds]);
    }
}
```

## Quando usar um trigger

Um trigger deixa mais lenta cada gravação da sua tabela, e os testes PHP não veem sua lógica. Reserve-o para a integridade dos dados, e mantenha as regras da aplicação em PHP.
