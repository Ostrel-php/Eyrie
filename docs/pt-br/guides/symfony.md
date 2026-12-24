---
title: Symfony
description: Use o Eyrie em uma aplicação Symfony, com o aquecimento do cache, um comando de lint e um painel no profiler.
source_blob: 6d8ec5825c91
---

O Eyrie traz um bundle Symfony, para o Symfony 8.2 e posteriores.

## Instalação

O Eyrie tem seu próprio repositório de receitas do [Symfony Flex][flex], pois as receitas contribuídas do Symfony só aceitam pacotes sob a licença MIT ou BSD. Declare-o uma vez no `composer.json` da sua aplicação. Se ela já tiver uma lista `endpoint`, para o Ostrel por exemplo, adicione o primeiro endereço a ela:

```json
{
    "extra": {
        "symfony": {
            "endpoint": [
                "https://api.github.com/repos/Ostrel-php/eyrie-recipes/contents/index.json",
                "flex://defaults"
            ]
        }
    }
}
```

Depois instale o Eyrie:

```bash
composer require ostrel-php/eyrie
```

A receita registra o bundle, cria `config/packages/eyrie.yaml` com todas as opções e mostra no `.env` como definir `DATABASE_URL`.

### Sem o Flex

Registre o bundle em `config/bundles.php`:

```php
return [
    // ...
    Eyrie\Bridge\Symfony\EyrieBundle::class => ['all' => true],
];
```

### Configuração

Por padrão, o Eyrie se conecta ao banco de dados PostgreSQL, [MySQL](mysql.md), MariaDB ou [SQLite](sqlite.md) de `DATABASE_URL`. Para usar outro, ou para mudar onde as consultas são procuradas:

```yaml
# config/packages/eyrie.yaml
eyrie:
    url: '%env(EYRIE_DATABASE_URL)%'   # default: '%env(DATABASE_URL)%'
    persistent: false                  # true: keeps the connection on php-fpm
    paths: ['%kernel.project_dir%/src'] # where the warm-up searches the queries
    migrations: '%kernel.project_dir%/migrations'
    ignored_tables: ['messenger_*']
    ignored_columns: ['users.legacy_code']
    functions: '%kernel.project_dir%/database'
    ignored_functions: []
```

## Usando o banco de dados

Injete `Eyrie\Database` onde você precisar dele:

```php
use Eyrie\Database;

final readonly class UserRepository
{
    public function __construct(private Database $db)
    {
    }

    /** @return list<User> */
    public function adults(): array
    {
        return $this->db->from(User::class)->where(fn(User $u) => $u->age >= 18)->toList();
    }
}
```

O serviço não guarda nenhum estado ligado a uma requisição: ele é seguro no modo worker do FrankenPHP.

## Filtrando pelo usuário atual

O [tenant](queries.md#soft-delete-e-tenants) e os [filtros](queries.md#filtros-para-todas-as-consultas) dependem da requisição: construa o banco de dados da requisição quando ele for necessário, a partir do usuário atual, em vez de armazená-lo em um serviço.

```php
use Eyrie\Database;
use Symfony\Bundle\SecurityBundle\Security;

final readonly class TenantDatabase
{
    public function __construct(private Database $db, private Security $security)
    {
    }

    public function get(): Database
    {
        $user = $this->security->getUser() ?? throw new \LogicException('No user is logged in');

        return $this->db->forTenant($user->tenant);
    }
}
```

Cada chamada retorna uma nova cópia, que compartilha a conexão: nada passa de uma requisição para a próxima no modo worker.

## Cache e ambientes

- As consultas traduzidas são armazenadas em `var/cache/<env>/eyrie`.
- Em debug, uma consulta é traduzida de novo quando o arquivo dela muda. Caso contrário, o cache é considerado confiável e é limpo junto com o cache do Symfony.
- `cache:warmup`, executado por `cache:clear`, traduz todas as consultas de `paths`: a primeira requisição não paga por isso.

## Verificando as consultas

`bin/console eyrie:lint` traduz todas as consultas de `paths` e lista as que não podem ser traduzidas, com seu arquivo e sua linha. Ele falha quando encontra uma: execute-o na CI.

## Profiler

Em debug, o profiler web mostra um painel do Eyrie: as instruções da requisição com seus parâmetros e seu tempo, e quantas closures de consulta foram encontradas em memória, encontradas no cache em arquivos ou traduzidas.

## Migrações

`eyrie:migrations:generate`, `eyrie:migrations:run`, `eyrie:migrations:status` e `eyrie:schema:check` gerenciam as tabelas das entidades: veja [Migrações](migrations.md).

[flex]: https://symfony.com/doc/current/setup/flex.html
