---
title: Referência de configuração
description: "Todas as configurações do Eyrie em um só lugar: os construtores de Database e Migrations, as chaves do Symfony e do Laravel, as URLs de conexão e os comandos."
source_blob: f5c02a75bc5f
---

Esta página lista todas as configurações do Eyrie, com seu tipo e seu valor padrão, para as três formas de usá-lo: PHP puro, o bundle Symfony e o service provider Laravel. Os guias explicam quando alterá-las: [Symfony](symfony.md), [Laravel](laravel.md), [Migrações](migrations.md), [Cache e runtimes](runtimes.md).

## O objeto Database

`new Database()` envolve uma conexão. O bundle e o service provider o criam para você a partir da configuração deles.

```php
use Eyrie\Database;

$db = new Database(
    pdo: static fn (): \PDO => \PDO::connect('pgsql:host=localhost;dbname=app', 'app', 'secret'),
    cacheDir: __DIR__.'/var/eyrie',
    autoReload: false,
    logger: null,
    driver: 'pgsql',
);
```

| Parâmetro | Tipo | Padrão | Descrição |
|---|---|---|---|
| `pdo` | `\PDO` ou `\Closure(): \PDO` | obrigatório | A conexão, ou uma closure que a abre. A closure é chamada para a primeira instrução, e novamente quando um worker encontra a conexão perdida: veja [Cache e runtimes](runtimes.md#modo-worker). Um objeto `\PDO` nunca é substituído. |
| `cacheDir` | `string` | obrigatório | Diretório das closures traduzidas, criado quando não existe: um arquivo PHP para cada closure, lido pelo opcache. Limpe-o a cada implantação. |
| `autoReload` | `bool` | `true` | Traduz uma closure novamente quando o arquivo-fonte dela muda. Use `true` em desenvolvimento e `false` em produção. |
| `logger` | `?QueryLogger` | `null` | Recebe cada instrução bem-sucedida, com seus parâmetros e sua duração: veja [QueryLogger](../api/extension.md#querylogger). |
| `driver` | `?string` | `null` | `pgsql`, `mysql`, `mariadb` ou `sqlite`. Necessário com uma closure, que é lida como `pgsql` sem ele. Com um objeto `\PDO`, o driver é lido da conexão: omita-o. |

O driver decide o dialeto SQL antes que a conexão seja aberta. Dois erros lançam uma exceção:

- Um `driver` diferente do de um objeto `\PDO` lança `Eyrie\Exception\InvalidArgumentException` no construtor.
- Uma closure que abre uma conexão de um driver diferente do declarado (por exemplo, uma conexão MySQL sem `driver: 'mysql'`) lança `Eyrie\Exception\LogicException` quando a primeira instrução a abre.

Criar um `Database` com uma closure não envia nada ao banco de dados: a conexão é aberta pela primeira instrução. Veja a [referência da API](../api/database.md#constructor).

## O objeto Migrations

`new Migrations()` descreve onde estão as entidades e as migrações. O bundle e o service provider o constroem a partir das chaves das próximas seções; sem framework, o arquivo `eyrie.php` o retorna (veja [Migrações](migrations.md#sem-framework)).

| Parâmetro | Tipo | Padrão | Chave Symfony | Chave Laravel |
|---|---|---|---|---|
| `db` | `Database` | obrigatório | (o serviço `Database`) | (o singleton `Database`) |
| `directory` | `string` | obrigatório | `migrations` | `migrations` |
| `paths` | `list<string>` | obrigatório | `paths` | `paths` |
| `ignoredTables` | `list<string>` | `[]` | `ignored_tables` | `ignored_tables` |
| `ignoredColumns` | `list<string>` | `[]` | `ignored_columns` | `ignored_columns` |
| `functions` | `?string` | `null` | `functions` | `functions` |
| `ignoredFunctions` | `list<string>` | `[]` | `ignored_functions` | `ignored_functions` |

- **`directory`:** onde as migrações `.sql` são escritas e lidas. Ele é criado quando não existe.
- **`paths`:** os arquivos ou diretórios que contêm as entidades. As migrações e a verificação do esquema só conhecem as entidades encontradas ali: uma entidade fora desses caminhos é invisível para elas, e sua tabela nunca é criada.
- **`ignoredTables`:** tabelas que nunca são comparadas, mesmo quando uma entidade as usa. Nomes, ou padrões com `*`, como `messenger_*`.
- **`ignoredColumns`:** colunas que nunca são comparadas, escritas como `table.column`, ou um padrão como `*.legacy_*`. Um valor sem ponto lança `Eyrie\Exception\InvalidArgumentException`.
- **`functions`:** o diretório das funções e dos procedimentos do banco de dados, um para cada arquivo `.sql`: veja [Funções e triggers](database.md).
- **`ignoredFunctions`:** funções e triggers cuja remoção nunca é proposta. Nomes ou padrões.

Veja a [referência da API](../api/migrations.md#constructor).

## Bundle Symfony

As chaves de `config/packages/eyrie.yaml`. `bin/console config:dump-reference eyrie` exibe a mesma referência a partir da sua versão instalada.

| Chave | Tipo | Padrão | Descrição |
|---|---|---|---|
| `url` | `string` | `'%env(resolve:DATABASE_URL)%'` | URL de conexão: veja [URLs de conexão](#urls-de-conexão). Ela não pode ser vazia. |
| `persistent` | `bool` | `false` | Mantém a conexão de um processo php-fpm para as próximas requisições dele: veja [Conexões persistentes](runtimes.md#conexões-persistentes). |
| `request_database` | `string` | `Eyrie\Database` | O serviço que fornece o banco de dados de uma requisição aos argumentos dos controllers e ao `#[UniqueEntity]`: um `Eyrie\Database` com `shared: false`. Veja [O banco de dados de uma requisição](symfony.md#o-banco-de-dados-de-uma-requisição). |
| `documents` | `?string` | `null` | URL do MongoDB, que nomeia o banco de dados, para o [mapper de documentos](documents.md). Sem ela, não há serviço `DocumentStore`. |
| `request_documents` | `string` | `Eyrie\Document\DocumentStore` | O mesmo que `request_database`, para os documentos. |
| `paths` | `list<string>` | `['%kernel.project_dir%/src']` | Onde estão as entidades, para as migrações e a verificação do esquema, e onde o aquecimento do cache e o `eyrie:lint` procuram as consultas. |
| `migrations` | `string` | `'%kernel.project_dir%/migrations'` | Diretório das migrações SQL. Ele não pode ser vazio. |
| `ignored_tables` | `list<string>` | `[]` | Veja `ignoredTables` acima. |
| `ignored_columns` | `list<string>` | `[]` | Veja `ignoredColumns` acima. |
| `functions` | `string` | `'%kernel.project_dir%/database'` | Veja `functions` acima. |
| `ignored_functions` | `list<string>` | `[]` | Veja `ignoredFunctions` acima. |

Algumas configurações não são chaves: elas seguem `kernel.debug`.

| Configuração | Com `kernel.debug: true` | Com `kernel.debug: false` |
|---|---|---|
| `autoReload` | `true` | `false` |
| `logger` | o logger do painel do profiler | nenhum |
| `cacheDir` | `%kernel.cache_dir%/eyrie` | `%kernel.cache_dir%/eyrie` |

O bundle não tem nenhuma chave para o seu próprio `QueryLogger`.

## Service provider Laravel

As chaves de `config/eyrie.php`, publicado com `php artisan vendor:publish --tag=eyrie-config`.

| Chave | Tipo | Padrão | Variável de ambiente | Descrição |
|---|---|---|---|---|
| `url` | `?string` | `env('EYRIE_DATABASE_URL')` | `EYRIE_DATABASE_URL` | URL de conexão: veja [URLs de conexão](#urls-de-conexão). Quando vazia, a conexão abaixo é usada. |
| `connection` | `?string` | `env('EYRIE_CONNECTION')` | `EYRIE_CONNECTION` | Nome de uma conexão de `config/database.php`. Quando vazio, a conexão padrão (`database.default`) é usada. |
| `persistent` | `bool` | `env('EYRIE_PERSISTENT', false)` | `EYRIE_PERSISTENT` | Mantém a conexão de um processo php-fpm para as próximas requisições dele. `EYRIE_PERSISTENT=true` a ativa: o Laravel lê `true` e `false` em um arquivo `.env` como booleanos. |
| `documents` | `?string` | `env('EYRIE_DOCUMENTS_URL')` | `EYRIE_DOCUMENTS_URL` | URL do MongoDB, que nomeia o banco de dados, para o [mapper de documentos](documents.md). |
| `paths` | `list<string>` | `[app_path()]` | | Onde estão as entidades, para as migrações e a verificação do esquema, e onde o `eyrie:warm` procura as consultas. |
| `cache_path` | `string` | `storage_path('framework/cache/eyrie')` | | O `cacheDir` do `Database`. |
| `migrations` | `string` | `database_path('eyrie')` | | Diretório das migrações SQL. |
| `ignored_tables` | `list<string>` | `[]` | | Veja `ignoredTables` acima. |
| `ignored_columns` | `list<string>` | `[]` | | Veja `ignoredColumns` acima. |
| `functions` | `?string` | `database_path('functions')` | | Veja `functions` acima. |
| `ignored_functions` | `list<string>` | `[]` | | Veja `ignoredFunctions` acima. |

`autoReload` segue `app.debug` (`APP_DEBUG`). O service provider não define nenhum logger.

A conexão é escolhida nesta ordem:

1. `eyrie.url`, quando não está vazia.
2. Caso contrário, a conexão nomeada por `eyrie.connection`, ou a conexão padrão. Se essa conexão tem uma `url` não vazia, a URL é usada.
3. Caso contrário, seus `driver`, `host`, `port`, `database`, `username` e `password`. O driver deve ser `pgsql`, `mysql`, `mariadb` ou `sqlite`; qualquer outro lança `Eyrie\Exception\InvalidArgumentException` quando a conexão é aberta. As outras chaves da conexão, como `charset`, `sslmode` ou `options`, não são lidas.

## URLs de conexão

A `url` do Symfony, a `url` do Laravel e `Eyrie\Bridge\ConnectionFactory::fromUrl()` aceitam estas URLs:

| Banco de dados | URL | Observações |
|---|---|---|
| PostgreSQL | `postgresql://user:password@host:5432/database` | Os esquemas `postgres://` e `pgsql://` também funcionam. A porta é 5432 por padrão. |
| MySQL | `mysql://user:password@host:3306/database` | A porta é 3306 por padrão. |
| MariaDB | `mariadb://user:password@host:3306/database` | Ou uma URL `mysql://` cuja query string tem um `serverVersion` que contém `mariadb`, como `?serverVersion=11.8.10-MariaDB`, do jeito que o Doctrine a escreve. |
| SQLite, arquivo relativo | `sqlite:///var/app.db` | Três barras: o caminho `var/app.db` é relativo ao diretório de trabalho atual do processo. |
| SQLite, arquivo absoluto | `sqlite:////srv/app/var/app.db` | Quatro barras: o caminho é `/srv/app/var/app.db`. No Symfony, `sqlite:///%kernel.project_dir%/var/app.db` também fornece um caminho absoluto: o valor padrão `%env(resolve:DATABASE_URL)%` substitui o parâmetro, que começa com uma barra. |
| SQLite, em memória | `sqlite:///:memory:` | O banco de dados termina com a sua conexão. |

- **O host** é `localhost` quando a URL não tem nenhum.
- **O usuário e a senha** são codificados para URL: escreva `%40` para `@`, `%2F` para `/`, `%3A` para `:`.
- **A query string é ignorada.** Seu único uso é a detecção do MariaDB por `serverVersion`. Opções como `?sslmode=require`, `?charset=utf8` ou `?serverVersion=16` não têm efeito. Uma `DATABASE_URL` escrita para o Doctrine é aceita como está, mas suas opções não são aplicadas.
- **Outro esquema** lança `Eyrie\Exception\InvalidArgumentException` quando a conexão é aberta. Uma conexão que falha lança `\PDOException`.

## Opções PDO definidas pelas integrações

`ConnectionFactory`, usado pelo bundle e pelo service provider, abre a conexão com estas configurações. Sem framework, defina-as você mesmo quando forem relevantes (veja [MySQL e MariaDB](mysql.md)).

| Configuração | Bancos de dados | Por quê |
|---|---|---|
| `\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION` | todos | O PDO lança `\PDOException` em caso de erro. O PHP 8 já faz isso por padrão. |
| `\PDO::ATTR_PERSISTENT` | todos | O valor de `persistent`. |
| `charset=utf8mb4` no DSN | MySQL, MariaDB | O Eyrie recusa uma conexão com outro conjunto de caracteres. |
| `\Pdo\Mysql::ATTR_FOUND_ROWS => true` | MySQL, MariaDB | `update()` conta as linhas encontradas, como os outros bancos de dados fazem, e não apenas as linhas cujos valores mudam. |
| `\Pdo\Mysql::ATTR_MULTI_STATEMENTS => false` | MySQL, MariaDB | Com várias instruções em um mesmo texto, o PDO relataria apenas os erros da primeira. |

Veja a [referência da API](../api/bridges.md#connectionfactory).

## Comandos

As mesmas tarefas têm nomes diferentes em cada integração. Sem framework, `vendor/bin/eyrie` fornece apenas os comandos das migrações e dos índices e precisa de `symfony/console`.

| Tarefa | Symfony | Laravel | Sem framework |
|---|---|---|---|
| Gerar uma migração | `bin/console eyrie:migrations:generate [name]` | `php artisan eyrie:migrations:generate [name]` | `vendor/bin/eyrie migrations:generate [name]` |
| Executar as migrações pendentes | `bin/console eyrie:migrations:run` | `php artisan eyrie:migrations:run` | `vendor/bin/eyrie migrations:run` |
| Listar as migrações e o estado delas | `bin/console eyrie:migrations:status` | `php artisan eyrie:migrations:status` | `vendor/bin/eyrie migrations:status` |
| Verificar o banco de dados em relação às entidades | `bin/console eyrie:schema:check` | `php artisan eyrie:schema:check` | `vendor/bin/eyrie schema:check` |
| Verificar os índices dos [documentos](documents.md#índices) | `bin/console eyrie:indexes:check` | `php artisan eyrie:indexes:check` | `vendor/bin/eyrie indexes:check` |
| Criar os índices ausentes | `bin/console eyrie:indexes:create` | `php artisan eyrie:indexes:create` | `vendor/bin/eyrie indexes:create` |
| Verificar se todas as consultas podem ser traduzidas | `bin/console eyrie:lint` | `php artisan eyrie:warm` | `$db->warm()` em um script: veja [Cache e runtimes](runtimes.md#sem-framework) |
| Traduzir as consultas para o cache | `bin/console cache:warmup` (também executado por `cache:clear`) | `php artisan eyrie:warm` (também executado por `php artisan optimize`) | `$db->warm()` em um script |
| Limpar as consultas traduzidas | `bin/console cache:clear` | `php artisan eyrie:clear` (também executado por `php artisan optimize:clear`) | excluir os arquivos do diretório de cache |

- `eyrie:migrations:generate` e `eyrie:schema:check` aceitam a opção `--detect-removed-entities`: veja [Migrações](migrations.md#removendo-ou-renomeando-uma-entidade).
- `eyrie:lint` apenas verifica: ele não escreve nada no cache. `php artisan eyrie:warm` verifica e escreve. Ambos terminam com um código diferente de zero quando uma consulta não pode ser traduzida.
- `cache:warmup` no Symfony ignora as consultas que não podem ser traduzidas, sem falhar: execute `eyrie:lint` na CI para encontrá-las.
