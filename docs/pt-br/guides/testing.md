---
title: Testes
description: "Crie as tabelas nos testes, isole cada teste em uma transação, execute testes rápidos no SQLite, e verifique o SQL e o número de instruções."
source_blob: 55d5d9c7e147
---

Esta página mostra como testar código que usa o Eyrie: criar as tabelas, manter os testes independentes, escolher o banco de dados e verificar o SQL que uma consulta envia. Os exemplos usam o [PHPUnit][phpunit].

## Criando as tabelas

Um banco de dados de testes não precisa de migrações. `createTables()` cria as tabelas, os índices e as chaves estrangeiras das entidades encontradas nos arquivos ou diretórios informados, no PostgreSQL, no MySQL, no MariaDB e no SQLite:

```php
use Eyrie\Database;
use PHPUnit\Framework\TestCase;

final class UserRepositoryTest extends TestCase
{
    private Database $db;

    protected function setUp(): void
    {
        $this->db = new Database(\PDO::connect('sqlite::memory:'), sys_get_temp_dir().'/eyrie-tests');
        $this->db->createTables([__DIR__.'/../src/Entity']);
    }
}
```

- **Ele precisa de um banco de dados vazio.** Ele cria todas as tabelas sem verificar o que existe: uma tabela que já está lá faz o banco de dados lançar uma `\PDOException`.
- **Ele lança `Eyrie\Exception\LogicException` quando nenhuma entidade é encontrada** nos caminhos informados, por exemplo após um erro de digitação no diretório.
- **Ele não cria as funções do banco de dados.** No PostgreSQL, no MySQL e no MariaDB, uma entidade com um [`#[Trigger]`](database.md#triggers) faz com que ele lance `Eyrie\Exception\LogicException`: execute as [migrações](migrations.md) em vez disso, com `$migrations->run()`. O SQLite não tem triggers.
- **No MySQL e no MariaDB, ele não pode ser executado em uma transação:** o banco de dados faz o commit da transação quando uma tabela é criada, então `createTables()` lança `Eyrie\Exception\LogicException` quando uma está aberta. Crie as tabelas antes de iniciar a transação do teste.

Para testar as próprias migrações, execute-as em vez de `createTables()`: `$migrations->run()` cria as mesmas tabelas a partir dos arquivos do diretório das migrações, e `$migrations->check()` retorna `[]` quando o banco de dados corresponde às entidades. Veja [Migrações](migrations.md#a-partir-do-php).

## Revertendo cada teste

Criar as tabelas para cada teste é lento em um servidor de banco de dados. Crie-as uma única vez e, em seguida, execute cada teste em uma transação que é revertida em `tearDown()`: todo teste começa a partir dos mesmos dados, e nada fica no banco de dados. Os testes do próprio Eyrie usam esse padrão:

```php
use Eyrie\Database;
use PHPUnit\Framework\TestCase;

final class OrderServiceTest extends TestCase
{
    private static Database $db;

    public static function setUpBeforeClass(): void
    {
        self::$db = new Database(\PDO::connect('pgsql:host=localhost;dbname=app_test', 'app', 'secret'), sys_get_temp_dir().'/eyrie-tests');
        // the tables are created by the migrations once, before the test suite, or here:
        // self::$db->createTables([__DIR__.'/../src/Entity']);
    }

    protected function setUp(): void
    {
        self::$db->pdo->beginTransaction();
        self::$db->insert(new Customer('Ada'), new Customer('Grace'));   // the data of the test
    }

    protected function tearDown(): void
    {
        self::$db->pdo->rollBack();
    }
}
```

- **A transação é aberta no objeto `PDO`,** através de `$db->pdo`. O Eyrie percebe que uma transação está aberta: `$db->transaction()`, e as gravações de várias entidades, que são executadas em uma transação, usam um savepoint dentro dela. O comportamento delas é o mesmo que em produção, e tudo continua sendo revertido no final.
- **No MySQL e no MariaDB,** uma instrução `CREATE` ou `ALTER` faz o commit da transação. Crie as tabelas antes dela, não durante o teste.
- **Um teste que usa sua própria conexão,** como um segundo processo ou um segundo objeto `PDO`, não vê as linhas da transação aberta.

## SQLite em memória

Um banco de dados em memória não precisa de servidor, e cada conexão começa vazia: é a forma mais rápida de testar o código que constrói as consultas.

```php
use Eyrie\Database;

$db = new Database(\PDO::connect('sqlite::memory:'), sys_get_temp_dir().'/eyrie-tests');
$db->createTables([__DIR__.'/../src/Entity']);
```

O SQLite fornece os mesmos resultados que os outros bancos de dados para as consultas que ele suporta, mas não para tudo: nada de funções armazenadas nem de triggers, outras regras para tamanhos, números e bloqueios. Use-o como um primeiro nível, e mantenha testes no banco de dados de produção. [SQLite](sqlite.md#o-que-difere-do-postgresql) lista as diferenças.

### Em uma aplicação Symfony

Defina a URL do ambiente de teste:

```yaml
# config/packages/eyrie.yaml
when@test:
    eyrie:
        url: 'sqlite:///:memory:'
```

Um banco de dados em memória termina com sua conexão. O cliente de teste do Symfony inicializa um novo kernel a cada requisição, com uma nova conexão, e as tabelas são perdidas: chame `$client->disableReboot()`, ou use um arquivo, como `sqlite:///%kernel.project_dir%/var/test.db`.

## Verificando o SQL de uma consulta

`toSql()` traduz uma consulta sem executá-la, e retorna o SQL e seus parâmetros. Nenhuma conexão é necessária:

```php
use Eyrie\Database;

$minimum = 18;
[$sql, $params] = $db->from(User::class)->where(fn(User $u) => $u->age >= $minimum)->toSql();

self::assertStringContainsString('"age" >= ?', $sql);
self::assertSame([18], $params);
```

O tenant, os filtros e a condição de `#[SoftDelete]` fazem parte do SQL, o que torna `toSql()` útil para verificar se uma consulta está restrita ao seu tenant. O SQL exato que o Eyrie gera pode mudar em qualquer versão: verifique as partes que importam em vez da instrução inteira. Veja a [referência da API](../api/query.md#tosql).

## Contando as instruções

Um [`QueryLogger`](../api/extension.md#querylogger) recebe cada instrução bem-sucedida. Um logger que as guarda verifica quantas instruções um trecho de código envia, por exemplo se um `include()` carrega uma relação sem uma instrução por entidade (o problema "N+1"):

```php
use Eyrie\Database;
use Eyrie\QueryLogger;

final class StatementLog implements QueryLogger
{
    /** @var list<string> */
    public array $statements = [];

    public function log(string $sql, array $params, float $milliseconds): void
    {
        $this->statements[] = $sql;
    }
}

$log = new StatementLog();
$db = new Database(\PDO::connect('sqlite::memory:'), sys_get_temp_dir().'/eyrie-tests', logger: $log);
$db->createTables([__DIR__.'/../src/Entity']);
$log->statements = [];

$orders = $db->from(Order::class)->include(fn(Order $o) => $o->customer)->toList();

self::assertCount(1, $log->statements);   // the orders and their customers, with a join
```

## Erros de tradução

Uma closure que não pode ser traduzida lança `Eyrie\Exception\UntranslatableExpression` quando a consulta é executada pela primeira vez. Para encontrar todas sem executar cada consulta, execute `bin/console eyrie:lint` (Symfony), `php artisan eyrie:warm` (Laravel) ou a regra do PHPStan na CI: veja [Ferramentas de qualidade do código](code-tools.md) e [Cache e runtimes](runtimes.md#aquecendo-o-cache).

[phpunit]: https://phpunit.de
