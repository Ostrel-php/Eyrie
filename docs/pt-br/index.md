---
title: Eyrie
description: ORM no estilo LINQ para PHP, em que as consultas são closures traduzidas para SQL.
template: splash
# The title alone, instead of "Eyrie | Eyrie"
head:
  - tag: title
    content: Eyrie
hero:
  tagline: Um ORM para PHP no espírito do LINQ to Entities. Suas consultas são closures PHP simples, e o Eyrie as traduz para SQL.
  image:
    light: ../assets/nest.svg
    dark: ../assets/nest-dark.svg
    alt: ""
  actions:
    - text: Começar
      link: getting-started/
      icon: right-arrow
    - text: Ver no GitHub
      link: https://github.com/Ostrel-php/Eyrie
      icon: external
      variant: minimal
source_blob: 6deb0799e338
---

```php
$users = $db->from(User::class)
    ->where(fn(User $u) => $u->age >= $min && str_starts_with($u->email, $prefix))
    ->orderByDescending(fn(User $u) => $u->createdAt)
    ->select(fn(User $u) => new UserSummary($u->id, $u->email))
    ->toList();
```

- **Consultas são PHP:** com autocompletar, refatoráveis e verificadas pela análise estática, sem linguagem de consulta em strings.
- **Quatro bancos de dados:** PostgreSQL, MySQL 8.4, MariaDB 10.11 e SQLite 3.40, ou posteriores.
- **Documentos também, em caráter experimental:** as mesmas closures consultam o [MongoDB](guides/documents.md).
- **Rápido:** cada closure é traduzida uma única vez e, depois, servida da memória ou do opcache.
- **Falhas explícitas:** o que não pode ser traduzido lança uma exceção, com seu arquivo e sua linha. Nada é avaliado em memória no lugar.
- **Carregamento explícito:** as relações são carregadas apenas quando a consulta as pede, então nenhuma consulta oculta é executada por entidade (sem o problema "N+1").
- **Gravações explícitas:** cada chamada grava imediatamente, várias entidades são gravadas em uma única transação, e `transaction()` agrupa suas próprias instruções.
- **Migrações incluídas:** arquivos SQL gerados a partir das suas entidades.
- **Independente do runtime:** php-fpm, FrankenPHP e seu modo worker.

Novo no Eyrie? [Escreva uma primeira consulta](getting-started.md) e, depois, leia [como o Eyrie funciona](guides/concepts.md).
