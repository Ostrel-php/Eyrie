---
title: Symfony
description: Use o Eyrie em uma aplicação Symfony, com o aquecimento do cache, um comando de lint e um painel no profiler.
source_blob: db2b1f348256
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

Por padrão, o Eyrie se conecta ao banco de dados PostgreSQL, [MySQL](mysql.md), MariaDB ou [SQLite](sqlite.md) de `DATABASE_URL`. Todas as chaves são opcionais; os valores abaixo são os padrões, exceto os exemplos de `url`, `ignored_tables` e `ignored_columns`:

```yaml
# config/packages/eyrie.yaml
eyrie:
    url: '%env(EYRIE_DATABASE_URL)%'             # default: '%env(resolve:DATABASE_URL)%'
    persistent: false                            # true: keeps the connection of each php-fpm process
    paths: ['%kernel.project_dir%/src']          # the entities, and the queries to warm up and lint
    migrations: '%kernel.project_dir%/migrations' # directory of the SQL migrations
    ignored_tables: ['messenger_*']              # default: []
    ignored_columns: ['users.legacy_code']       # default: []
    functions: '%kernel.project_dir%/database'   # functions and procedures, one .sql file each
    ignored_functions: []
```

- **`paths`** é onde o aquecimento do cache e o `eyrie:lint` procuram as consultas, e também onde as migrações e o `eyrie:schema:check` encontram as entidades. Uma entidade fora desses caminhos é invisível para as migrações: sua tabela nunca é criada.
- **`url`** aceita URLs `postgresql://`, `mysql://`, `mariadb://` e `sqlite://`. Sua query string é ignorada, exceto para a detecção do MariaDB por `serverVersion`: opções como `?sslmode=require` ou `?charset=utf8` de uma `DATABASE_URL` do Doctrine não têm efeito. Veja [URLs de conexão](configuration.md#urls-de-conexão).

`bin/console config:dump-reference eyrie` exibe todas as chaves com sua descrição. A [referência de configuração](configuration.md#bundle-symfony) fornece seus tipos e seus valores padrão.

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

O [tenant](soft-delete-and-tenants.md#tenants) e os [filtros](queries.md#filtros-para-todas-as-consultas) dependem da requisição: construa o banco de dados da requisição quando ele for necessário, a partir do usuário atual, em vez de armazená-lo em um serviço.

```php
use Eyrie\Database;
use App\Entity\User;
use Symfony\Bundle\SecurityBundle\Security;

final readonly class TenantDatabase
{
    public function __construct(private Database $db, private Security $security)
    {
    }

    public function get(): Database
    {
        $user = $this->security->getUser();
        if (!$user instanceof User) { // getUser() returns a UserInterface, or null when nobody is logged in
            throw new \LogicException('No user of the application is logged in');
        }

        return $this->db->forTenant($user->tenant);
    }
}
```

`forTenant()` lança `Eyrie\Exception\InvalidArgumentException` quando o objeto não é nem uma entidade nem um valor armazenado como inteiro ou texto, como um `Uuid` ou um backed enum. Cada chamada retorna uma nova cópia, que compartilha a conexão: nada passa de uma requisição para a próxima no modo worker.

## Cache e ambientes

- As consultas traduzidas são armazenadas em `var/cache/<env>/eyrie`.
- `autoReload` segue `kernel.debug`. Em debug, uma consulta é traduzida novamente quando o arquivo dela muda. Caso contrário, o cache é considerado confiável e é limpo junto com o cache do Symfony (`cache:clear`).
- `cache:warmup`, executado por `cache:clear`, traduz todas as consultas de `paths`: a primeira requisição não paga por isso. Uma consulta que não pode ser traduzida é ignorada sem fazer o aquecimento falhar: o `eyrie:lint` a aponta.
- O aquecimento não abre a conexão: ele é executado quando a imagem de um contêiner é construída, sem banco de dados.

## Verificando as consultas

`bin/console eyrie:lint` traduz todas as consultas de `paths` e lista as que não podem ser traduzidas, com seu arquivo e sua linha. Ele não escreve nada no cache, e termina com um código diferente de zero quando encontra uma: execute-o na CI.

## Profiler

Em debug, o profiler web mostra um painel do Eyrie: as instruções da requisição com seus parâmetros e seu tempo, e quantas closures de consulta foram encontradas em memória, encontradas no cache em arquivos ou traduzidas. Fora do modo debug, nenhuma instrução é registrada.

O bundle não tem nenhuma opção para o seu próprio [`QueryLogger`](../api/extension.md#querylogger).

## Migrações

`eyrie:migrations:generate`, `eyrie:migrations:run`, `eyrie:migrations:status` e `eyrie:schema:check` gerenciam as tabelas das entidades: veja [Migrações](migrations.md).

O bundle também registra `Eyrie\Schema\Migrations` como um serviço, construído a partir da configuração acima. Injete-o para executar as migrações a partir do PHP, em um script de implantação ou em um teste:

```php
use Eyrie\Schema\Migrations;

final readonly class Deployer
{
    public function __construct(private Migrations $migrations)
    {
    }

    /** @return list<string> the migrations that were run */
    public function migrate(): array
    {
        return $this->migrations->run();
    }
}
```

O serviço `Database` também está disponível como o serviço público `eyrie`, um alias de `Eyrie\Database`.

[flex]: https://symfony.com/doc/current/setup/flex.html
