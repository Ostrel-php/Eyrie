---
title: Laravel
description: Use o Eyrie em uma aplicação Laravel, incluindo o Octane, com o aquecimento do cache no php artisan optimize.
source_blob: 88591249c855
---

O Eyrie traz um service provider para o Laravel 13. O Laravel o descobre quando o pacote é instalado.

## Configuração

O Eyrie usa a conexão de banco de dados de `config/database.php`, que deve ser uma conexão `pgsql`, [`mysql`](mysql.md), `mariadb` ou [`sqlite`](sqlite.md): a conexão padrão, ou aquela indicada por `EYRIE_CONNECTION`. `EYRIE_DATABASE_URL` define, em vez disso, uma URL.

Para alterar as outras configurações, publique a configuração:

```bash
php artisan vendor:publish --tag=eyrie-config
```

```php
// config/eyrie.php
return [
    'url' => env('EYRIE_DATABASE_URL'),
    'connection' => env('EYRIE_CONNECTION'),
    'persistent' => env('EYRIE_PERSISTENT', false),        // keeps the connection on php-fpm
    'paths' => [app_path()],                              // where the warm-up searches the queries
    'cache_path' => storage_path('framework/cache/eyrie'), // translated queries
    'migrations' => database_path('eyrie'),
    'ignored_tables' => ['telescope_*'],
    'ignored_columns' => ['users.legacy_code'],
    'functions' => database_path('functions'),
    'ignored_functions' => [],
];
```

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

## Filtrando pelo usuário atual

O [tenant](queries.md#soft-delete-e-tenants) e os [filtros](queries.md#filtros-para-todas-as-consultas) dependem da requisição: construa o banco de dados da requisição quando ele for necessário, a partir do usuário atual, em vez de armazená-lo em um singleton.

```php
use Eyrie\Database;
use Illuminate\Support\Facades\Auth;

final readonly class TenantDatabase
{
    public function __construct(private Database $db)
    {
    }

    public function get(): Database
    {
        $user = Auth::user() ?? throw new \LogicException('No user is logged in');

        return $this->db->forTenant($user->tenant);
    }
}
```

Cada chamada retorna uma nova cópia, que compartilha a conexão: nada passa de uma requisição para a próxima com o Octane.

## Cache

- Com `APP_DEBUG=true`, uma consulta é traduzida de novo quando o arquivo dela muda. Caso contrário, o cache é considerado confiável.
- `php artisan eyrie:warm` traduz todas as consultas de `paths` e lista as que não podem ser traduzidas, com seu arquivo e sua linha. Ele falha quando encontra uma: execute-o na CI.
- `php artisan optimize` executa `eyrie:warm`, e `php artisan optimize:clear` executa `eyrie:clear`, que remove as consultas traduzidas.

## Migrações

`eyrie:migrations:generate`, `eyrie:migrations:run`, `eyrie:migrations:status` e `eyrie:schema:check` gerenciam as tabelas das entidades: veja [Migrações](migrations.md).
