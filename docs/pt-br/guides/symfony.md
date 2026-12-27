---
title: Symfony
description: Use o Eyrie em uma aplicação Symfony, com o aquecimento do cache, um comando de lint e um painel no profiler.
source_blob: ca70129dc1b9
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

Por padrão, o Eyrie se conecta ao banco de dados PostgreSQL, [MySQL](mysql.md), MariaDB ou [SQLite](sqlite.md) de `DATABASE_URL`. Todas as chaves são opcionais; os valores abaixo são os padrões, exceto os exemplos de `url`, `documents`, `ignored_tables` e `ignored_columns`:

```yaml
# config/packages/eyrie.yaml
eyrie:
    url: '%env(EYRIE_DATABASE_URL)%'             # default: '%env(resolve:DATABASE_URL)%'
    persistent: false                            # true: keeps the connection of each php-fpm process
    request_database: Eyrie\Database             # o banco de dados dos argumentos de controller e do UniqueEntity
    documents: '%env(MONGODB_URL)%'              # padrão: null, veja Documentos do MongoDB abaixo
    request_documents: Eyrie\Document\DocumentStore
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
        $user = $this->security->getUser(); // null quando ninguém está autenticado

        return $user instanceof User ? $this->db->forTenant($user->tenant) : $this->db;
    }
}
```

Sem usuário, é o banco de dados sem tenant: as páginas públicas funcionam, e uma consulta sobre uma entidade com `#[Tenant]` lança uma exceção, sem nunca retornar as linhas de todos os tenants. `$user->tenant` deve estar carregado: o [provedor `eyrie`](#autenticação) carrega a relação marcada com `#[Tenant]`.

`forTenant()` lança `Eyrie\Exception\InvalidArgumentException` quando o objeto não é nem uma entidade nem um valor armazenado como inteiro ou texto, como um `Uuid` ou um backed enum. Cada chamada retorna uma nova cópia, que compartilha a conexão: nada passa de uma requisição para a próxima no modo worker.

## Entidades nos controllers

Um argumento de controller tipado com uma entidade recebe a que a rota indica. A sua chave primária é o parâmetro da rota com o nome do argumento, ou `id`:

```php
use App\Entity\Post;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

#[Route('/posts/{id}')]
public function show(Post $post): Response
```

Outra propriedade é indicada na rota, antes do argumento, com a [sintaxe do Symfony][route-mapping]:

```php
#[Route('/blog/{slug:post}')]
public function read(Post $post): Response
```

O `#[MapEntity]` do Eyrie indica outro parâmetro, ou várias propriedades:

```php
use Eyrie\Bridge\Symfony\Attribute\MapEntity;

#[Route('/posts/{post_id}/comments/{id}')]
public function comment(#[MapEntity(id: 'post_id')] Post $post, Comment $comment): Response

#[Route('/shops/{shop}/posts/{slug}')]
public function readInShop(#[MapEntity(mapping: ['shop' => 'shop', 'slug' => 'slug'])] Post $post): Response
```

- Uma entidade não encontrada dá um 404, cujo texto em desenvolvimento é a `message:` do `#[MapEntity]`. Um argumento que pode ser nulo, `?Post $post`, recebe `null`.
- O comentário acima é lido pela sua própria chave primária: nada verifica que ele pertence ao artigo. Compare-os no controller quando isso importar.
- Uma entidade cuja chave primária tem várias colunas precisa de um `mapping:`. Uma relação, como `shop` acima, é informada pela chave primária da sua entidade.
- Um resolver seu para uma entidade vem primeiro quando a rota só tem um `id`: ele tem prioridade 0 por padrão, e o do Eyrie -10. Quando a rota cita o argumento, como `{post}` ou `{slug:post}`, ou com `#[MapEntity]`, o Eyrie vem primeiro, em 110.
- As relações não são carregadas, exceto as de `include:`, como `#[MapEntity(include: ['author', 'comments.author'])]`. Consulte a entidade no controller quando for preciso uma closure de [`include()`](relations.md#carregando-relações), para carregar uma parte de uma coleção.
- `#[MapEntity(disabled: true)]` deixa o argumento para os outros resolvers. Uma classe que não é uma entidade do Eyrie é sempre deixada para eles, como uma entidade ainda mapeada pelo Doctrine.

## Valores únicos

`#[UniqueEntity]` verifica, durante a [validação][validation], que nenhuma outra entidade tem o mesmo valor. Ele precisa de `symfony/validator`:

```php
use Eyrie\Bridge\Symfony\Validator\UniqueEntity;
use Eyrie\Mapping\Entity;
use Eyrie\Mapping\Unique;

#[Entity(table: 'users')]
#[UniqueEntity(['email'], message: 'The address {{ value }} is already used.')]
final class User
{
    public private(set) int $id;

    #[Unique]
    public string $email;
}
```

Várias propriedades são únicas em conjunto: `#[UniqueEntity(['shop', 'slug'], errorPath: 'slug')]`. Uma entidade com um `null` em uma delas é válida, a menos que haja `ignoreNull: false`. Uma entidade lida do banco de dados pode manter o seu próprio valor: ela é reconhecida pela sua chave primária, que a restrição não pode verificar por esse motivo.

A verificação lê as mesmas linhas que a chave única do banco de dados:

- as que um [filtro](queries.md#filtros-para-todas-as-consultas) oculta;
- as excluídas com um [`#[SoftDelete]`](soft-delete-and-tenants.md#soft-delete), a menos que o `#[Unique]` as deixe de fora, com `where: 'deleted_at IS NULL'`;
- no tenant da requisição, ou em todos os tenants com `allTenants: true`.

Mantenha o [`#[Unique]`](migrations.md#descrevendo-as-tabelas) do banco de dados: duas requisições podem executar a verificação ao mesmo tempo, antes que uma delas grave.

## Autenticação

O provedor `eyrie` carrega os usuários a partir de uma entidade que implementa `UserInterface`, e `PasswordAuthenticatedUserInterface` quando ela tem uma senha. Ele precisa de `symfony/security-bundle`:

```yaml
# config/packages/security.yaml
security:
    password_hashers:
        App\Entity\User: auto
    providers:
        users:
            eyrie:
                class: App\Entity\User
                property: email               # o que getUserIdentifier() retorna
                password_property: password   # opcional
```

- Com uma sessão, o usuário é lido de novo a cada requisição, pela chave primária.
- `password_property` indica a propriedade que contém o hash. Quando o algoritmo ou o seu custo muda, o Symfony recalcula o hash da senha no próximo login, e o Eyrie grava apenas essa coluna. Sem ela, ou quando a propriedade é `readonly`, o hash anterior é mantido: declare-a `private(set)`.
- O usuário é carregado com a relação marcada com `#[Tenant]`, e nenhuma outra. Uma entidade com o seu próprio `__serialize()` deve manter a sua chave primária na sessão.
- O provedor lê os usuários de **todos os tenants**, pois o tenant geralmente vem do usuário. `property` deve então ser única entre todos eles: dois usuários encontrados lançam uma `Eyrie\Exception\LogicException`. Coloque um `#[Unique]` apenas nessa propriedade, que `eyrie:schema:check` aponta por não conter o tenant, e `#[UniqueEntity(['email'], allTenants: true)]`. Quando um endereço pode ser usado por vários tenants, escreva um [provedor próprio][user-provider], que encontre primeiro o tenant, por exemplo a partir do host.

## O banco de dados de uma requisição

`#[MapEntity]` e `#[UniqueEntity]` leem o serviço `Eyrie\Database`. Uma entidade com um [`#[Tenant]`](soft-delete-and-tenants.md#tenants) lança ali uma exceção, pois o tenant não foi escolhido. Dê a eles o banco de dados da requisição, aqui o do `TenantDatabase` [acima](#filtrando-pelo-usuário-atual):

```yaml
# config/services.yaml
services:
    app.request_database:
        class: Eyrie\Database
        factory: ['@App\TenantDatabase', 'get']
        shared: false   # um para cada uso: nunca guardado para a próxima requisição

# config/packages/eyrie.yaml
eyrie:
    request_database: app.request_database
```

Um artigo de outro tenant é então um 404, e um endereço é único no seu tenant. Os [filtros](queries.md#filtros-para-todas-as-consultas) de `filtered()` ocultam da mesma forma as entidades dos argumentos; `#[UniqueEntity]` lê as linhas que eles ocultam.

## Entidades nos formulários

Um `ChoiceType` lista entidades, sem um tipo próprio:

```php
$builder->add('category', ChoiceType::class, [
    'choices' => $this->db->from(Category::class)->orderBy(fn(Category $c) => $c->name)->toList(),
    'choice_value' => 'id',
    'choice_label' => 'name',
]);
```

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

## Documentos do MongoDB

O [mapper de documentos](documents.md), ainda experimental, tem a própria conexão. A URL dele nomeia o banco de dados:

```yaml
# config/packages/eyrie.yaml
eyrie:
    documents: '%env(MONGODB_URL)%'   # mongodb://user:password@mongodb:27017/shop?replicaSet=rs0
```

Injete `Eyrie\Document\DocumentStore` onde precisar. Uma aplicação que só usa o MongoDB não precisa definir `DATABASE_URL`.

O que esta página descreve para as entidades também vale para os documentos:

- `#[MapEntity]`, `#[UniqueEntity]` e o provider `eyrie` leem o atributo da classe, `#[Entity]` ou `#[Document]`, para escolher o banco de dados. `request_documents` é o equivalente de `request_database`, com um serviço da classe `Eyrie\Document\DocumentStore`.
- `cache:warmup`, `eyrie:lint` e o painel do profiler incluem as consultas sobre os documentos.
- `eyrie:indexes:check` e `eyrie:indexes:create` substituem as migrações: veja [Índices](documents.md#índices).

O usuário e a senha da URL são os do banco de dados que ela nomeia. Quando são definidos em `admin`, como na imagem Docker do MongoDB, adicione `authSource=admin` às opções dela.

[flex]: https://symfony.com/doc/current/setup/flex.html
[route-mapping]: https://symfony.com/doc/current/routing.html#parameter-conversion
[validation]: https://symfony.com/doc/current/validation.html
[user-provider]: https://symfony.com/doc/current/security/user_providers.html#creating-a-custom-user-provider
