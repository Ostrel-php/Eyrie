<!-- source_blob: 90f4b9ee074e -->
<h1 align="center">
  <picture>
    <source media="(prefers-color-scheme: dark)" srcset="../assets/logo-dark.svg">
    <img src="../assets/logo.svg" alt="Eyrie" width="448">
  </picture>
</h1>

<p align="center">
  <a href="https://github.com/Ostrel-php/Eyrie/actions/workflows/ci.yaml"><img src="https://github.com/Ostrel-php/Eyrie/actions/workflows/ci.yaml/badge.svg?branch=main" alt="CI"></a>
  <a href="https://ostrel-php.github.io/Eyrie/coverage/"><img src="https://img.shields.io/endpoint?url=https%3A%2F%2Fostrel-php.github.io%2FEyrie%2Fcoverage.json" alt="Code coverage"></a>
  <a href="https://packagist.org/packages/ostrel-php/eyrie"><img src="https://img.shields.io/packagist/v/ostrel-php/eyrie" alt="Packagist version"></a>
  <img src="https://img.shields.io/badge/PHP-8.4%20%7C%208.5%20%7C%208.6-777bb4" alt="PHP 8.4, 8.5, 8.6">
  <img src="https://img.shields.io/badge/databases-PostgreSQL%20%7C%20MySQL%20%7C%20MariaDB%20%7C%20SQLite-336791" alt="PostgreSQL, MySQL, MariaDB, SQLite">
  <img src="https://img.shields.io/badge/PHPStan-level%20max-brightgreen" alt="PHPStan level max">
  <a href="../../LICENSE"><img src="https://img.shields.io/packagist/l/ostrel-php/eyrie" alt="License"></a>
  <a href="https://ostrel-php.github.io/Eyrie/pt-br/"><img src="https://img.shields.io/badge/docs-ostrel--php.github.io%2FEyrie-ff8a42" alt="Documentation"></a>
</p>

[English][en] | [Français][fr] | [Español][es] | [Italiano][it] | [Deutsch][de] | **Português (Brasil)**

Eyrie é um ORM para PHP no espírito do LINQ to Entities: as consultas são closures PHP simples, verificadas pela sua IDE e pela análise estática, e traduzidas para SQL. Ele faz parte do ecossistema [Ostrel][ostrel].

> **Status:** o Eyrie segue o versionamento semântico desde a 1.0: uma versão minor ou de correção não quebra a API pública. Vem da 0.12? Leia [UPGRADE-1.0.md](../../UPGRADE-1.0.md).

## Por que Eyrie?

- **Consultas são PHP:** nada de strings DQL. `fn(User $u) => $u->age >= $min` tem autocompletar, pode ser refatorado e tem os tipos verificados.
- **Documentos também:** as mesmas closures consultam o [MongoDB][documents], com objetos incorporados e listas (experimental).
- **Rápido por padrão:** cada closure é traduzida uma única vez e, depois, servida da memória (modo worker) ou de um cache em arquivos apoiado no opcache (php-fpm).
- **Falhas explícitas:** uma expressão que não pode ser traduzida lança uma `UntranslatableExpression` com seu arquivo e sua linha, na primeira execução da consulta ou quando o cache é aquecido. A regra do PHPStan e o comando `eyrie:lint` do bundle Symfony a relatam antes que o código seja executado. Nada é avaliado silenciosamente em memória.
- **Semântica do PHP preservada:** `$u->nickname !== 'ada'` também corresponde aos nicknames `NULL`, como no PHP.
- **Suas entidades são o esquema:** migrações SQL geradas a partir delas e uma verificação do banco de dados para a CI. Nenhuma outra ferramenta é necessária.
- **Independente do runtime:** funciona com [FrankenPHP][frankenphp] (incluindo o modo worker) e com php-fpm + nginx.
- **Pronto para o seu framework:** um bundle Symfony, um service provider Laravel e uma bridge [Ostrel][ostrel], todos opcionais.

## Uma prévia

```php
$users = $db->from(User::class)
    ->where(fn(User $u) => $u->age >= $min && str_starts_with($u->email, $prefix))
    ->orderByDescending(fn(User $u) => $u->createdAt)
    ->select(fn(User $u) => new UserSummary($u->id, label: $u->firstName . ' ' . $u->lastName))
    ->take(20)
    ->toList();
```

`$min`, `$prefix` e a classe `UserSummary` são seus próprios valores e sua própria classe: o [guia de primeiros passos][getting-started] monta um exemplo completo, da entidade até a primeira consulta.

No PHP 8.5 e posteriores, o operador pipe também funciona dentro das consultas:

```php
->where(fn(User $u) => ($u->email |> trim(...) |> strtolower(...)) === $email)
```

## Requisitos

- PHP 8.4.28 ou superior no ramo 8.4, 8.5.13 ou superior no ramo 8.5, ou PHP 8.6
- PostgreSQL com a extensão `pdo_pgsql`, [MySQL][mysql] 8.4 ou MariaDB 10.11 com `pdo_mysql`, ou [SQLite][sqlite] 3.40 com `pdo_sqlite`
- Para os documentos: MongoDB 8.0 com a extensão `mongodb`
- A extensão `mbstring`
- Opcional: Symfony 8.2, Laravel 13 ou Ostrel 1.0

## Instalação

```bash
composer require ostrel-php/eyrie
```

Em uma aplicação Symfony, declare primeiro o [repositório de receitas do Eyrie][recipes]: o Flex então registra o bundle e cria sua configuração. O Laravel descobre o service provider. O [site de documentação][site] tem um guia para cada um.

## Desenvolvimento

Tudo roda no Docker. `PHP_VERSION` seleciona a versão do PHP (padrão: 8.4).

```bash
make install
make up                     # RUNTIME=fpm (default), frankenphp or frankenphp-worker
make test
make smoke
PHP_VERSION=8.6 make up test
docker compose run --rm php php bench/compile.php
make help                   # every target
```

Para propor uma alteração, leia [CONTRIBUTING.md](../../CONTRIBUTING.md). Para relatar uma vulnerabilidade, leia [SECURITY.md](../../SECURITY.md).

## Documentação

Os guias estão no [site de documentação][site]. Os documentos de design estão em inglês:

- [Roadmap][roadmap]
- [Benchmark em comparação com o Doctrine][benchmark]
- [Architecture Decision Records][adr]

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
[documents]: https://ostrel-php.github.io/Eyrie/pt-br/guides/documents/
[getting-started]: https://ostrel-php.github.io/Eyrie/pt-br/getting-started/
[mysql]: https://ostrel-php.github.io/Eyrie/pt-br/guides/mysql/
[sqlite]: https://ostrel-php.github.io/Eyrie/pt-br/guides/sqlite/
[recipes]: https://github.com/Ostrel-php/eyrie-recipes
[roadmap]: ../roadmap.md
[adr]: ../adr/
[benchmark]: ../benchmark.md
[changelog]: ../../CHANGELOG.md
[license]: ../../LICENSE
