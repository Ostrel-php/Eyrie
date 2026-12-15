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
source_blob: 657868646e6d
---

```php
$users = $db->from(User::class)
    ->where(fn(User $u) => $u->age >= $min && str_starts_with($u->email, $prefix))
    ->orderByDescending(fn(User $u) => $u->createdAt)
    ->select(fn(User $u) => new UserSummary($u->id, $u->email))
    ->toList();
```

- **Consultas são PHP:** com autocompletar, refatoráveis e verificadas pela análise estática, sem linguagem de consulta em strings.
- **Rápido:** cada closure é traduzida uma única vez e, depois, servida da memória ou do opcache.
- **Falhas explícitas:** o que não pode ser traduzido lança uma exceção, com seu arquivo e sua linha.
- **Migrações incluídas:** arquivos SQL gerados a partir das suas entidades.
- **Independente do runtime:** php-fpm, FrankenPHP e seu modo worker.

Novo no Eyrie? [Escreva uma primeira consulta](getting-started.md).
