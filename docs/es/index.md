---
title: Eyrie
description: ORM al estilo LINQ para PHP, donde las consultas son closures traducidas a SQL.
template: splash
# The title alone, instead of "Eyrie | Eyrie"
head:
  - tag: title
    content: Eyrie
hero:
  tagline: Un ORM para PHP inspirado en LINQ to Entities. Tus consultas son closures de PHP simples, y Eyrie las traduce a SQL.
  image:
    light: ../assets/nest.svg
    dark: ../assets/nest-dark.svg
    alt: ""
  actions:
    - text: Empezar
      link: getting-started/
      icon: right-arrow
    - text: Ver en GitHub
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

- **Las consultas son PHP:** con autocompletado, refactorizables y comprobadas por el análisis estático, sin ningún lenguaje de consultas en cadenas.
- **Rápido:** cada closure se traduce una sola vez y después se sirve desde memoria o desde opcache.
- **Errores explícitos:** lo que no se puede traducir lanza una excepción, con su archivo y su línea.
- **Migraciones incluidas:** archivos SQL generados a partir de tus entidades.
- **Independiente del runtime:** php-fpm, FrankenPHP y su modo worker.

¿Eres nuevo en Eyrie? [Escribe una primera consulta](getting-started.md).
