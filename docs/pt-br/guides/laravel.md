---
title: Laravel
description: Use o Eyrie em uma aplicação Laravel, incluindo o Octane, com o aquecimento do cache no php artisan optimize.
source_blob: 12145fe61314
---

O Eyrie traz um service provider para o Laravel 13.

## Instalação

```bash
composer require ostrel-php/eyrie
```

O Laravel descobre o service provider, `Eyrie\Bridge\Laravel\EyrieServiceProvider`, através da entrada `extra.laravel.providers` do `composer.json` do Eyrie: não há nada a registrar. Se a sua aplicação desativa a descoberta de pacotes, adicione o provider a `bootstrap/providers.php`.

## Configuração

O Eyrie usa uma conexão de banco de dados de `config/database.php`, que deve ser uma conexão `pgsql`, [`mysql`](mysql.md), `mariadb` ou [`sqlite`](sqlite.md). Ela é escolhida nesta ordem:

1. `EYRIE_DATABASE_URL`, uma URL como `postgresql://app:secret@localhost:5432/app`, quando está definida.
2. Caso contrário, a conexão nomeada por `EYRIE_CONNECTION`, ou a conexão padrão do Laravel. Quando essa conexão tem uma `url`, a URL é usada.
3. Caso contrário, seus `driver`, `host`, `port`, `database`, `username` e `password`. Suas outras chaves, como `charset` ou `options`, não são lidas.

Uma URL aceita os esquemas `postgresql://`, `mysql://`, `mariadb://` e `sqlite://`. Sua query string é ignorada, exceto para a detecção do MariaDB por `serverVersion`: `?sslmode=require` não tem efeito. Veja [URLs de conexão](configuration.md#urls-de-conexão).

Para alterar as outras configurações, publique a configuração:

```bash
php artisan vendor:publish --tag=eyrie-config
```

```php
// config/eyrie.php
return [
    'url' => env('EYRIE_DATABASE_URL'),
    'connection' => env('EYRIE_CONNECTION'),
    'persistent' => env('EYRIE_PERSISTENT', false),        // keeps the connection of each php-fpm process
    'paths' => [app_path()],                              // the entities, and the queries to warm up
    'cache_path' => storage_path('framework/cache/eyrie'), // translated queries
    'migrations' => database_path('eyrie'),               // directory of the SQL migrations
    'ignored_tables' => ['telescope_*'],                  // default: []
    'ignored_columns' => ['users.legacy_code'],           // default: []
    'functions' => database_path('functions'),            // functions and procedures, one .sql file each
    'ignored_functions' => [],
];
```

- **`paths`** é onde o `eyrie:warm` procura as consultas, e também onde as migrações e o `eyrie:schema:check` encontram as entidades. Uma entidade fora desses caminhos é invisível para as migrações: sua tabela nunca é criada.
- **`EYRIE_PERSISTENT=true`** no `.env` ativa as conexões persistentes: o Laravel lê `true` e `false` como booleanos. Veja [Conexões persistentes](runtimes.md#conexões-persistentes).
- **`APP_DEBUG`** decide se uma consulta é traduzida novamente quando o arquivo dela muda: veja [Cache](#cache).

A [referência de configuração](configuration.md#service-provider-laravel) fornece o tipo e o valor padrão de cada chave.

## Usando o banco de dados

Injete `Eyrie\Database`, ou resolva-o com `app(Eyrie\Database::class)`:

```php
use Eyrie\Database;

final class UserController
{
    public function index(Database $db): array
    {
        return $db->from(User::class)->where(fn(User $u) => $u->age >= 18)->select(fn(User $u) => ['email' => $u->email])->toList();
    }
}
```

`Database` é um singleton que não guarda nenhum estado ligado a uma requisição: ele é seguro com o Octane.

No `php artisan tinker`, uma consulta lança `Eyrie\Exception\UntranslatableExpression`: o Eyrie lê as closures a partir do arquivo delas, e as do tinker não têm arquivo, pois vêm de `eval()`. Chame em vez disso um método de uma classe da aplicação, como `app(UserRepository::class)->adults()`.

## Filtrando pelo usuário atual

O [tenant](soft-delete-and-tenants.md#tenants) e os [filtros](queries.md#filtros-para-todas-as-consultas) dependem da requisição: construa o banco de dados da requisição quando ele for necessário, a partir do usuário atual, em vez de guardá-lo em um singleton.

```php
use App\Models\User;
use Eyrie\Database;
use Illuminate\Support\Facades\Auth;

final readonly class TenantDatabase
{
    public function __construct(private Database $db)
    {
    }

    public function get(): Database
    {
        $user = Auth::user();
        if (!$user instanceof User) { // Auth::user() returns an Authenticatable, or null when nobody is logged in
            throw new \LogicException('No user of the application is logged in');
        }

        return $this->db->forTenant($user->tenant);
    }
}
```

Cada chamada retorna uma nova cópia, que compartilha a conexão: nada passa de uma requisição para a seguinte com o Octane.

## Cache

- Com `APP_DEBUG=true`, uma consulta é traduzida novamente quando o arquivo dela muda. Caso contrário, o cache é considerado confiável.
- `php artisan eyrie:warm` traduz todas as consultas de `paths` para `cache_path` e lista as que não podem ser traduzidas, com seu arquivo e sua linha. Ele termina com um código diferente de zero quando encontra uma: execute-o na CI e na implantação.
- `php artisan optimize` executa `eyrie:warm`, e `php artisan optimize:clear` executa `eyrie:clear`, que remove as consultas traduzidas. O `optimize` pode mostrar o aquecimento como concluído mesmo quando uma consulta não pode ser traduzida: na CI e nos scripts de deploy, execute `php artisan eyrie:warm` sozinho, que falha.
- O Laravel não tem `eyrie:lint`: o `eyrie:warm` também verifica as consultas. A [referência de configuração](configuration.md#comandos) faz a correspondência entre os comandos de cada integração.

O service provider não define nenhum [`QueryLogger`](../api/extension.md#querylogger).

## Migrações

`eyrie:migrations:generate`, `eyrie:migrations:run`, `eyrie:migrations:status` e `eyrie:schema:check` gerenciam as tabelas das entidades: veja [Migrações](migrations.md). Eles são separados das migrações do Laravel, `php artisan migrate`, e guardam seus arquivos em `database/eyrie` por padrão.

O service provider também registra `Eyrie\Schema\Migrations` como um singleton, construído a partir da configuração: resolva-o para executar as migrações a partir do PHP, com `app(Eyrie\Schema\Migrations::class)->run()`.
