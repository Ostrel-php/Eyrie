---
title: Primeiros passos
description: Mapeie uma entidade e escreva uma primeira consulta com o Eyrie.
source_blob: 5427d7ab6af2
---

Esta página instala o Eyrie, mapeia uma classe para uma tabela e, em seguida, faz uma consulta nela.

:::caution
O Eyrie está nas versões 0.x: sua API pode mudar entre duas versões minor. Leia o changelog antes de atualizar.
:::

## Requisitos

- PHP 8.4.28 ou superior no ramo 8.4, 8.5.13 ou superior no ramo 8.5, ou PHP 8.6
- PostgreSQL com a extensão `pdo_pgsql`, [MySQL](guides/mysql.md) 8.4 ou MariaDB 10.11 com `pdo_mysql`, ou [SQLite](guides/sqlite.md) 3.40 com `pdo_sqlite`
- A extensão `mbstring`

## Instalação

```bash
composer require ostrel-php/eyrie
```

Em uma aplicação Symfony ou Laravel, siga o guia [Symfony](guides/symfony.md) ou [Laravel](guides/laravel.md) em vez de criar o objeto `Database` abaixo: o framework o cria para você.

## Mapeando uma entidade

Uma entidade é uma classe com o atributo `#[Entity]`. Toda propriedade não estática é mapeada para uma coluna nomeada em snake case: `createdAt` é lida de `created_at`.

```php
use Eyrie\Mapping\Column;
use Eyrie\Mapping\Entity;

#[Entity(table: 'users')]
final class User
{
    public function __construct(
        public readonly int $id,
        public string $email,
        public int $age,
        public UserStatus $status,
        public ?string $nickname,
        #[Column(name: 'registered_at')]
        public \DateTimeImmutable $createdAt,
    ) {}
}
```

- Sem `table`, o nome da tabela é o nome da classe em snake case.
- `#[Column(name: ...)]` define o nome de uma coluna que não segue a convenção.
- Tipos suportados: `int`, `float`, `bool`, `string`, `DateTimeImmutable` e backed enums. Um tipo nullable mapeia uma coluna nullable.

As entidades são criadas sem chamar o construtor, então propriedades readonly e privadas são suportadas.

## Criando o objeto de banco de dados

`Database` recebe uma conexão PDO e um diretório de cache, onde as consultas traduzidas são armazenadas:

```php
use Eyrie\Database;

$db = new Database(
    new \PDO('pgsql:host=localhost;dbname=app', 'app', 'secret'),
    __DIR__ . '/var/cache/eyrie',
);
```

`Database` não guarda nenhum estado ligado a uma requisição: crie-o uma única vez, inclusive no modo worker.

## Criando a tabela

Se a tabela ainda não existe, o Eyrie a escreve como uma migração SQL, a partir da entidade:

```bash
composer require symfony/console
vendor/bin/eyrie migrations:generate create_users
vendor/bin/eyrie migrations:run
```

O guia [Migrações](guides/migrations.md) mostra o arquivo `eyrie.php` lido por esses comandos e como adotar um banco de dados existente.

## Uma primeira consulta

```php
$adults = $db->from(User::class)
    ->where(fn(User $u) => $u->age >= 18)
    ->orderBy(fn(User $u) => $u->email)
    ->toList();
```

`toList()` retorna objetos `User`. A closure nunca é chamada: o Eyrie lê o código dela e o traduz para SQL.

Para ver o SQL gerado sem executá-lo, chame `toSql()`:

```php
[$sql, $parameters] = $db->from(User::class)
    ->where(fn(User $u) => $u->age >= $min)
    ->toSql();
// SELECT t0."id", ... FROM "users" t0 WHERE (t0."age" >= ?)   [18]
```

## Próximos passos

- [Escrevendo consultas](guides/queries.md): filtros, ordenação, paginação e projeções.
- [Relações](guides/relations.md): mapeie relações, navegue por elas e carregue-as.
- [Escrevendo dados](guides/writes.md): inserção, atualização, exclusão e transações.
- [Migrações](guides/migrations.md): crie e altere as tabelas a partir das entidades.
- [Symfony](guides/symfony.md), [Laravel](guides/laravel.md) e [Ostrel](guides/ostrel.md): use o Eyrie no seu framework.
- [Regras de tradução](guides/translation.md): o que pode ser escrito em uma closure.
- [Cache e runtimes](guides/runtimes.md): php-fpm, FrankenPHP e modo worker.
