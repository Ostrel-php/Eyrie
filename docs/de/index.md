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
source_blob: 6deb0799e338
---

```php
$users = $db->from(User::class)
    ->where(fn(User $u) => $u->age >= $min && str_starts_with($u->email, $prefix))
    ->orderByDescending(fn(User $u) => $u->createdAt)
    ->select(fn(User $u) => new UserSummary($u->id, $u->email))
    ->toList();
```

- **Abfragen sind PHP:** automatisch vervollständigt, refaktorierbar und von der statischen Analyse geprüft, ohne Abfragesprache in Strings.
- **Vier Datenbanken:** PostgreSQL, MySQL 8.4, MariaDB 10.11 und SQLite 3.40 oder neuer.
- **Auch Dokumente, experimentell:** Dieselben Closures fragen [MongoDB](guides/documents.md) ab.
- **Schnell:** Jede Closure wird einmal übersetzt und danach aus dem Speicher oder aus opcache geliefert.
- **Explizite Fehler:** Was nicht übersetzt werden kann, löst eine Exception mit Datei und Zeile aus. Nichts wird stattdessen im Speicher ausgewertet.
- **Explizites Laden:** Relationen werden nur geladen, wenn die Abfrage sie anfordert, sodass keine versteckte Abfrage pro Entität läuft (kein „N+1“-Problem).
- **Explizite Schreibvorgänge:** Jeder Aufruf schreibt sofort, mehrere Entitäten werden in einer Transaktion geschrieben, und `transaction()` gruppiert deine eigenen Anweisungen.
- **Migrationen inklusive:** SQL-Dateien, die aus deinen Entitäten generiert werden.
- **Laufzeitunabhängig:** php-fpm, FrankenPHP und sein Worker-Modus.

Neu bei Eyrie? [Schreibe eine erste Abfrage](getting-started.md) und lies dann, [wie Eyrie funktioniert](guides/concepts.md).
