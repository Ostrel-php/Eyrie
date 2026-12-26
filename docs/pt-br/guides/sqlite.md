---
title: SQLite
description: "Usar o Eyrie no SQLite, para uma aplicação pequena ou para testes sem servidor."
source_blob: f87954639da4
---

O Eyrie funciona no SQLite 3.40 ou posterior, com a extensão `pdo_sqlite`. As entidades e as closures são as mesmas do PostgreSQL, e significam o mesmo:

```php
use Eyrie\Database;

$db = new Database(\PDO::connect('sqlite::memory:'), __DIR__.'/var/eyrie');
$db = new Database(\PDO::connect('sqlite:'.__DIR__.'/var/app.db'), __DIR__.'/var/eyrie');
```

Quando uma closure abre a conexão, informe o driver:

```php
$db = new Database(fn() => \PDO::connect('sqlite:'.__DIR__.'/var/app.db'), __DIR__.'/var/eyrie', driver: 'sqlite');
```

Sem `driver: 'sqlite'`, a closure é lida como uma conexão PostgreSQL, e a primeira instrução lança `Eyrie\Exception\LogicException`. Construa o caminho do arquivo a partir de `__DIR__`: um caminho relativo como `sqlite:app.db` é resolvido a partir do diretório de trabalho atual do processo, que difere entre uma requisição web, um comando e um teste.

Em um framework, o driver vem da configuração: uma URL `sqlite:///%kernel.project_dir%/var/app.db` para o [Symfony](symfony.md), uma conexão `sqlite` para o [Laravel](laravel.md). Uma URL com três barras contém um caminho relativo, e uma com quatro barras um caminho absoluto: veja [URLs de conexão](configuration.md#urls-de-conexão).

## Testes sem servidor

`createTables()` cria as tabelas das entidades, sem migrações. Ele também funciona no PostgreSQL, no MySQL e no MariaDB. Ele lança `Eyrie\Exception\LogicException` quando nenhuma entidade é encontrada nos caminhos informados:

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

No Symfony, defina a URL do ambiente de teste:

```yaml
# config/packages/eyrie.yaml
when@test:
    eyrie:
        url: 'sqlite:///:memory:'
```

Um banco de dados em memória termina com sua conexão. O cliente de teste do Symfony abre uma nova a cada requisição: chame `$client->disableReboot()`, ou use um arquivo.

Esses testes são um primeiro passo rápido. Mantenha alguns no banco de dados de produção, como explica a próxima seção. [Testes](testing.md) descreve as outras opções, como uma transação revertida após cada teste.

## O que difere do PostgreSQL

- **Funções:** o que falta ao SQLite é feito pelo PHP, chamado a partir da consulta: `mb_strtolower()`, `format()`, `modify()`. Uma condição assim não usa índice.
- **`#[SqlFunction]`:** a consulta executa o corpo PHP da [função](database.md#funções-nas-closures), e não a do banco de dados. Um corpo que lança uma exceção faz a consulta falhar.
- **As datas** são textos em UTC, `2026-12-16 10:00:00.000000+00:00`, para que sua ordem seja a do tempo. Escreva-as assim se você inserir linhas sem o Eyrie.
- **As colunas `NUMERIC`** são números de ponto flutuante: armazene um valor exato em um `int` de centavos.
- **Os tamanhos** não são verificados: um `VARCHAR(50)` aceita um texto mais longo.
- **A ordenação de textos** segue os códigos dos caracteres, como no PHP, e não o alfabeto de um idioma.
- **Uma divisão por zero** resulta em `null`, enquanto o PostgreSQL lança um erro.
- **`forUpdate()` e `forShare()`** não têm efeito: uma única conexão escreve por vez, e uma transação que leu um valor alterado depois não pode escrever. `skipLocked: true` e `noWait: true` lançam uma exceção.
- **`insert()`** executa uma instrução por entidade, em uma transação: cerca de 50 ms para 1.000 entidades.

O SQLite não tem código armazenado. Os [triggers](database.md), os procedimentos, as funções que retornam linhas, `#[Generated]` sem expressão e a opção `using` de um índice são recusados.

## Alterando as tabelas

As [migrações](migrations.md) são geradas e verificadas como no PostgreSQL. O SQLite não consegue alterar a maioria das colunas: a migração cria a tabela com outro nome, copia suas linhas e depois substitui a anterior. As colunas, os índices, os triggers e as chaves estrangeiras que a entidade não conhece são mantidos.

- **`-- eyrie: foreign-keys-off`,** no início de um arquivo assim, desativa as chaves estrangeiras durante a execução. Sem isso, o SQLite excluiria as linhas que fazem referência à tabela. Elas são verificadas no final: uma linha que não faz referência a nada cancela a migração. Mantenha essa linha, e adicione-a aos seus próprios arquivos que removem uma tabela.
- **Uma restrição que o Eyrie não escreveu,** como um `CHECK` sem [`#[Check]`](migrations.md#restrições-de-verificação), é apontada, e as instruções ficam em um comentário: complete-as.
- **As tabelas de outra ferramenta,** como o [Doctrine](doctrine.md), são convertidas da mesma forma. Suas datas são lidas no fuso horário do PHP.
