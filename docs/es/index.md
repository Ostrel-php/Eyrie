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
source_blob: 6deb0799e338
---

```php
$users = $db->from(User::class)
    ->where(fn(User $u) => $u->age >= $min && str_starts_with($u->email, $prefix))
    ->orderByDescending(fn(User $u) => $u->createdAt)
    ->select(fn(User $u) => new UserSummary($u->id, $u->email))
    ->toList();
```

- **Las consultas son PHP:** con autocompletado, refactorizables y comprobadas por el análisis estático, sin ningún lenguaje de consultas en cadenas.
- **Cuatro bases de datos:** PostgreSQL, MySQL 8.4, MariaDB 10.11 y SQLite 3.40, o versiones posteriores.
- **También documentos, de forma experimental:** las mismas closures consultan [MongoDB](guides/documents.md).
- **Rápido:** cada closure se traduce una sola vez y después se sirve desde memoria o desde opcache.
- **Errores explícitos:** lo que no se puede traducir lanza una excepción, con su archivo y su línea. Nada se evalúa en memoria en su lugar.
- **Carga explícita:** las relaciones solo se cargan cuando la consulta las pide, así que no se ejecuta ninguna consulta oculta por entidad (sin el problema "N+1").
- **Escrituras explícitas:** cada llamada escribe en el momento, varias entidades se escriben en una sola transacción, y `transaction()` agrupa tus propias sentencias.
- **Migraciones incluidas:** archivos SQL generados a partir de tus entidades.
- **Independiente del runtime:** php-fpm, FrankenPHP y su modo worker.

¿Eres nuevo en Eyrie? [Escribe una primera consulta](getting-started.md) y después lee [cómo funciona Eyrie](guides/concepts.md).
