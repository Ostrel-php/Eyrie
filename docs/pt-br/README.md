<!-- source_blob: 395363cf793f -->
<h1 align="center">
  <picture>
    <source media="(prefers-color-scheme: dark)" srcset="../assets/logo-dark.svg">
    <img src="../assets/logo.svg" alt="Eyrie" width="448">
  </picture>
</h1>

[English][en] | [Français][fr] | [Español][es] | [Italiano][it] | [Deutsch][de] | **Português (Brasil)**

Eyrie é um ORM para PHP no espírito do LINQ to Entities: as consultas são closures PHP simples, verificadas pela sua IDE e pela análise estática, e traduzidas para SQL. Ele faz parte do ecossistema [Ostrel][ostrel].

> **Status:** o Eyrie é um spike técnico. Nada foi lançado ainda e qualquer API pode mudar.

## Por que Eyrie?

- **Consultas são PHP:** nada de strings DQL. `fn(User $u) => $u->age >= $min` tem autocompletar, pode ser refatorado e tem os tipos verificados.
- **Rápido por padrão:** cada closure é traduzida uma única vez e, depois, servida da memória (modo worker) ou de um cache em arquivos apoiado no opcache (php-fpm).
- **Falhas explícitas:** uma expressão que não pode ser traduzida lança uma exceção na compilação, com seu arquivo e sua linha. Nada é avaliado silenciosamente em memória.
- **Semântica do PHP preservada:** `$u->nickname !== 'ada'` também corresponde aos nicknames `NULL`, como no PHP.
- **Independente do runtime:** funciona com [FrankenPHP][frankenphp] (incluindo o modo worker) e com php-fpm + nginx.

## Uma prévia

```php
$users = $db->from(User::class)
    ->where(fn(User $u) => $u->age >= $min && str_starts_with($u->email, $prefix))
    ->orderByDescending(fn(User $u) => $u->createdAt)
    ->select(fn(User $u) => new UserSummary($u->id, label: $u->firstName . ' ' . $u->lastName))
    ->take(20)
    ->toList();
```

No PHP 8.5 e posteriores, o operador pipe também funciona dentro das consultas:

```php
->where(fn(User $u) => ($u->email |> trim(...) |> strtolower(...)) === $email)
```

## Requisitos

- PHP 8.4.28 ou superior no ramo 8.4, 8.5.13 ou superior no ramo 8.5, ou PHP 8.6
- PostgreSQL (outros bancos de dados virão depois)

## Desenvolvimento

Tudo roda no Docker. `PHP_VERSION` seleciona a versão do PHP (padrão: 8.4).

```bash
docker compose run --rm php composer install
docker compose run --rm php vendor/bin/phpunit
PHP_VERSION=8.6 docker compose run --rm php vendor/bin/phpunit
docker compose run --rm php php bench/compile.php
docker compose up -d nginx fpm frankenphp frankenphp-worker   # ports 8081, 8082, 8083 (/worker.php)
```

## Documentação

Os guias estão no [site de documentação][site].

## Licença

O Eyrie é distribuído sob a [Mozilla Public License 2.0][license] (MPL-2.0).

[en]: ../../README.md
[fr]: ../fr/README.md
[es]: ../es/README.md
[it]: ../it/README.md
[de]: ../de/README.md
[ostrel]: https://github.com/Ostrel-php/ostrel
[frankenphp]: https://frankenphp.dev/
[site]: https://ostrel-php.github.io/Eyrie/
[license]: ../../LICENSE
