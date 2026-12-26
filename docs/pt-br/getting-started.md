---
title: Primeiros passos
description: Instale o Eyrie, mapeie uma entidade, crie a tabela dela, insira uma linha e escreva uma primeira consulta.
source_blob: 82355b056b46
---

Esta página monta um pequeno projeto do zero: ela instala o Eyrie, mapeia uma classe para uma tabela, cria a tabela, insere uma linha e, em seguida, faz uma consulta nela. Seguidas em ordem, cada etapa funciona como está escrita. Os exemplos usam o PostgreSQL; os guias [MySQL](guides/mysql.md) e [SQLite](guides/sqlite.md) apresentam as diferenças dos outros bancos de dados.

:::note
O Eyrie segue o versionamento semântico desde a 1.0: uma versão minor ou de correção não quebra a API pública. Se você vem da 0.12, leia o [guia de atualização](guides/upgrading.md).
:::

## Requisitos

- PHP 8.4.28 ou superior no ramo 8.4, 8.5.13 ou superior no ramo 8.5, ou PHP 8.6
- PostgreSQL com a extensão `pdo_pgsql`, [MySQL](guides/mysql.md) 8.4 ou MariaDB 10.11 com `pdo_mysql`, ou [SQLite](guides/sqlite.md) 3.40 com `pdo_sqlite`
- A extensão `mbstring`

## Instalação

```bash
composer require ostrel-php/eyrie
```

Em uma aplicação Symfony ou Laravel, siga o guia [Symfony](guides/symfony.md) ou [Laravel](guides/laravel.md) em vez de criar o objeto `Database` abaixo: o framework o cria para você e fornece os comandos como `bin/console eyrie:...` ou `php artisan eyrie:...`.

As entidades devem ser carregadas pelo autoloader do Composer: o Eyrie as encontra pelo nome da classe. Esta página as coloca em `src/`, no namespace `App\`. Se o seu `composer.json` ainda não tem uma seção `autoload`, adicione uma e, em seguida, execute `composer dump-autoload`:

```json
{
    "autoload": {
        "psr-4": {
            "App\\": "src/"
        }
    }
}
```

Ao final desta página, o projeto contém estes arquivos:

```
composer.json
bootstrap.php            creates the Database object
eyrie.php                configures the migration commands
index.php                your code
src/Entity/User.php
src/Entity/UserStatus.php
migrations/              the SQL migrations, generated
var/eyrie/               the cache of the translated queries, generated
```

## Mapeando uma entidade

Uma entidade é uma classe com o atributo `#[Entity]`. Suas propriedades são mapeadas para colunas nomeadas em snake case: `createdAt` é lida de `created_at`.

```php
<?php

// src/Entity/User.php
namespace App\Entity;

use Eyrie\Mapping\Column;
use Eyrie\Mapping\Entity;

#[Entity(table: 'users')]
final class User
{
    public private(set) int $id;

    public function __construct(
        public string $email,
        public int $age,
        public UserStatus $status,
        public ?string $nickname,
        #[Column(name: 'registered_at')]
        public \DateTimeImmutable $createdAt,
    ) {}
}
```

O status é um backed enum. O Eyrie armazena o valor dos seus cases, aqui uma string, e o converte de volta para o case quando lê a linha:

```php
<?php

// src/Entity/UserStatus.php
namespace App\Entity;

enum UserStatus: string
{
    case Active = 'active';
    case Banned = 'banned';
}
```

- Sem `table`, o nome da tabela é o nome da classe em snake case: `OrderLine` lê a tabela `order_line`.
- `#[Column(name: ...)]` define o nome de uma coluna que não segue a convenção.
- A chave primária é a propriedade `id`, a menos que outras propriedades tenham o atributo `#[PrimaryKey]`.
- O `id` é gerado pelo banco de dados. Ele é declarado fora do construtor, com a visibilidade assimétrica do PHP 8.4: seu código pode lê-lo, e o Eyrie o atribui após a inserção.
- Toda propriedade não estática é mapeada, exceto uma propriedade com o atributo `#[NotMapped]` e uma propriedade virtual (uma propriedade com hooks que não armazena nenhum valor, como `public string $label { get => ...; }`).
- Os principais tipos são `int`, `float`, `bool`, `string`, `array` (armazenado como JSON), `\DateTimeImmutable` e backed enums. Um tipo nullable, como `?string`, mapeia uma coluna nullable. Os objetos de valor, como uma classe `Uuid` ou `Money`, são descritos em [Tipos de propriedades](guides/types.md).

O Eyrie cria as entidades que lê sem chamar o construtor delas e, em seguida, atribui suas propriedades: propriedades readonly e privadas são suportadas.

## Criando o objeto de banco de dados

`Database` é o ponto de entrada do Eyrie. Ele recebe uma conexão e um diretório de cache, onde as consultas traduzidas são armazenadas. Crie-o em um arquivo que o restante do código inclui com `require`:

```php
<?php

// bootstrap.php
use Eyrie\Database;

require_once __DIR__.'/vendor/autoload.php';

return new Database(
    new \PDO('pgsql:host=localhost;dbname=app', 'app', 'secret'),
    __DIR__.'/var/eyrie',
);
```

`Database` não guarda nenhum estado ligado a uma requisição: crie-o uma única vez por processo, inclusive no modo worker.

O Eyrie depende de o PDO lançar uma `\PDOException` quando o banco de dados recusa uma instrução. Esse é o modo de erro padrão do PDO desde o PHP 8.0 (`PDO::ERRMODE_EXCEPTION`): não o altere.

### Opções do construtor

| Argumento | Padrão | Descrição |
|---|---|---|
| `pdo` | obrigatório | Um objeto `\PDO`, ou uma closure que retorna um. Com uma closure, a conexão é aberta pela primeira instrução, e aberta novamente em um worker de longa duração quando o banco de dados a fechou. Veja [Cache e runtimes](guides/runtimes.md#modo-worker). |
| `cacheDir` | obrigatório | O diretório das consultas traduzidas, criado quando não existe. Limpe-o a cada implantação e, em seguida, aqueça-o: veja [Cache e runtimes](guides/runtimes.md#aquecendo-o-cache). |
| `autoReload` | `true` | Verifica a data de modificação dos arquivos-fonte e traduz uma closure novamente quando o arquivo dela mudou. Defina como `false` em produção. |
| `logger` | `null` | Um `Eyrie\QueryLogger`, que recebe cada instrução com seus parâmetros e sua duração. |
| `driver` | `null` | O banco de dados, necessário apenas com uma closure, já que a conexão ainda não está aberta: `pgsql` (padrão), `mysql`, `mariadb` ou `sqlite`. Com um objeto `\PDO`, o driver é lido dele, e um valor diferente lança uma `Eyrie\Exception\InvalidArgumentException`. |

Todos os métodos de `Database` são descritos na [referência da API](api/database.md).

## Criando a tabela

O Eyrie escreve a tabela como uma migração SQL, a partir das entidades. Os comandos de migração são executados por `vendor/bin/eyrie`, que precisa do componente de console do Symfony e de um arquivo `eyrie.php`.

`eyrie.php` retorna um objeto `Eyrie\Schema\Migrations`: o banco de dados, o diretório das migrações e os diretórios das entidades:

```php
<?php

// eyrie.php
use Eyrie\Schema\Migrations;

$db = require __DIR__.'/bootstrap.php';

return new Migrations($db, __DIR__.'/migrations', [__DIR__.'/src']);
```

`vendor/bin/eyrie` lê o `eyrie.php` do diretório atual: execute os comandos a partir do diretório que o contém, aqui a raiz do projeto.

```bash
composer require symfony/console
vendor/bin/eyrie migrations:generate create_users
vendor/bin/eyrie migrations:run
```

O primeiro comando escreve um arquivo como `migrations/20261224101558_create_users.sql`, a ser revisado e commitado com o código:

```sql
-- Generated by Eyrie from the entities: review it before running it.

CREATE TABLE "users" (
    "id" BIGINT GENERATED BY DEFAULT AS IDENTITY PRIMARY KEY,
    "email" TEXT NOT NULL,
    "age" BIGINT NOT NULL,
    "status" TEXT NOT NULL,
    "nickname" TEXT,
    "registered_at" TIMESTAMPTZ NOT NULL
);
```

O segundo o executa. O guia [Migrações](guides/migrations.md) descreve os outros comandos e opções, e como adotar um banco de dados existente.

## Inserindo uma linha

`insert()` grava a entidade imediatamente. Após a chamada, o `id` gerado pelo banco de dados é atribuído à entidade:

```php
<?php

// index.php
use App\Entity\User;
use App\Entity\UserStatus;

$db = require __DIR__.'/bootstrap.php';

$user = new User('ada@example.com', 36, UserStatus::Active, null, new \DateTimeImmutable());
$db->insert($user);      // INSERT INTO "users" (...) VALUES (...) RETURNING "id"

echo $user->id;          // 1
```

Não há unit of work nem `flush()`: cada método de escrita executa suas instruções quando é chamado. O guia [Escrevendo dados](guides/writes.md) aborda atualizações, exclusões e transações.

## Uma primeira consulta

Adicione a consulta ao `index.php`:

```php
$min = 18;

$adults = $db->from(User::class)
    ->where(fn(User $u) => $u->age >= $min)
    ->orderBy(fn(User $u) => $u->email)
    ->toList();
```

`toList()` retorna uma lista de objetos `User`. A closure nunca é chamada: o Eyrie lê o código dela, o traduz para SQL e envia o valor de `$min` como parâmetro. [Como o Eyrie funciona](guides/concepts.md) explica essa tradução e quando ela acontece.

Para ver o SQL gerado sem executá-lo, chame `toSql()`. Ele retorna o SQL e a lista dos seus parâmetros:

```php
[$sql, $parameters] = $db->from(User::class)
    ->where(fn(User $u) => $u->age >= $min)
    ->toSql();

// $sql:        SELECT t0."id", t0."email", t0."age", t0."status", t0."nickname", t0."registered_at" FROM "users" t0 WHERE (t0."age" >= ?)
// $parameters: [18]
```

Uma closure que não pode ser traduzida, como uma que chama um método da entidade, lança uma `Eyrie\Exception\UntranslatableExpression` com seu arquivo e sua linha. As [Regras de tradução](guides/translation.md) listam o que uma closure pode conter.

## Próximos passos

Comece por aqui:

- [Como o Eyrie funciona](guides/concepts.md): a tradução das closures, o cache, quando as consultas são executadas, as gravações e o carregamento.

Guias:

- [Escrevendo consultas](guides/queries.md): filtros, ordenação, paginação, projeções, agrupamento e bloqueios.
- [Regras de tradução](guides/translation.md): os operadores e as funções que uma closure pode usar.
- [Relações](guides/relations.md): mapeie relações, navegue por elas e carregue-as.
- [Escrevendo dados](guides/writes.md): inserção, atualização, exclusão, upsert, rastreamento de alterações e transações.
- [Soft delete e tenants](guides/soft-delete-and-tenants.md): oculte as linhas excluídas e isole as linhas de cada tenant.
- [Tipos de propriedades](guides/types.md): JSON, objetos de valor e tipos personalizados.
- [Migrações](guides/migrations.md): crie e altere as tabelas a partir das entidades, e verifique o banco de dados na CI.
- [Funções e triggers](guides/database.md): mantenha o código do banco de dados junto com a aplicação.
- [Cache e runtimes](guides/runtimes.md): php-fpm, FrankenPHP, modo worker e o aquecimento do cache.
- [Testes](guides/testing.md): teste o código que usa o Eyrie.
- [MySQL e MariaDB](guides/mysql.md) e [SQLite](guides/sqlite.md): as diferenças desses bancos de dados.
- [Ferramentas de qualidade do código](guides/code-tools.md): PHPStan, PHP-CS-Fixer e Rector.
- [Vindo do Doctrine](guides/doctrine.md): converta uma aplicação do Doctrine.
- [Eyrie vs Doctrine](guides/eyrie-vs-doctrine.md): os dois ORMs comparados, recurso por recurso, com medições.
- [Erros e solução de problemas](guides/errors.md): as exceções do Eyrie e como resolvê-las.
- [Referência de configuração](guides/configuration.md): todas as opções, com e sem framework.
- [Atualizando](guides/upgrading.md): as alterações a fazer entre duas versões.

Integrações:

- [Symfony](guides/symfony.md), [Laravel](guides/laravel.md) e [Ostrel](guides/ostrel.md): use o Eyrie no seu framework.

Referência:

- [Referência da API](api/index.md): todas as classes e métodos públicos do Eyrie.
