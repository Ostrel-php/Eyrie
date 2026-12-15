---
title: Symfony
description: Use o Eyrie em uma aplicação Symfony, com o aquecimento do cache, um comando de lint e um painel no profiler.
source_blob: 927135168b9b
---

O Eyrie traz um bundle Symfony, para o Symfony 8.2 e posteriores.

## Instalação

Registre o bundle em `config/bundles.php`:

```php
return [
    // ...
    Eyrie\Bridge\Symfony\EyrieBundle::class => ['all' => true],
];
```

Por padrão, o Eyrie se conecta ao banco de dados PostgreSQL de `DATABASE_URL`. Para usar outro, ou para mudar onde as consultas são procuradas:

```yaml
# config/packages/eyrie.yaml
eyrie:
    url: '%env(EYRIE_DATABASE_URL)%'   # default: '%env(DATABASE_URL)%'
    paths: ['%kernel.project_dir%/src'] # where the warm-up searches the queries
    migrations: '%kernel.project_dir%/migrations'
    ignored_tables: ['messenger_*']
    ignored_columns: ['users.legacy_code']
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
