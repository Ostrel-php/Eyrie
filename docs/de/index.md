---
title: Eyrie
description: ORM im LINQ-Stil für PHP, dessen Abfragen in SQL übersetzte Closures sind.
template: splash
# The title alone, instead of "Eyrie | Eyrie"
head:
  - tag: title
    content: Eyrie
hero:
  tagline: Ein ORM für PHP im Stil von LINQ to Entities. Deine Abfragen sind einfache PHP-Closures, Eyrie übersetzt sie in SQL.
  image:
    light: ../assets/nest.svg
    dark: ../assets/nest-dark.svg
    alt: ""
  actions:
    - text: Loslegen
      link: getting-started/
      icon: right-arrow
    - text: Auf GitHub ansehen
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

- **Abfragen sind PHP:** automatisch vervollständigt, refaktorierbar und von der statischen Analyse geprüft, ohne Abfragesprache in Strings.
- **Schnell:** Jede Closure wird einmal übersetzt und danach aus dem Speicher oder aus opcache geliefert.
- **Explizite Fehler:** Was nicht übersetzt werden kann, löst eine Exception mit Datei und Zeile aus.
- **Migrationen inklusive:** SQL-Dateien, die aus deinen Entitäten generiert werden.
- **Laufzeitunabhängig:** php-fpm, FrankenPHP und sein Worker-Modus.

Neu bei Eyrie? [Schreibe eine erste Abfrage](getting-started.md).
