---
title: Erste Schritte
description: Eine Entität mappen und eine erste Abfrage mit Eyrie schreiben.
source_blob: 5427d7ab6af2
---

Diese Seite installiert Eyrie, mappt eine Klasse auf eine Tabelle und fragt sie anschließend ab.

:::caution
Eyrie befindet sich in den 0.x-Versionen: Seine API kann sich zwischen zwei Minor-Versionen ändern. Lies vor einem Upgrade das Changelog.
:::

## Voraussetzungen

- PHP 8.4.28 oder höher im 8.4-Zweig, 8.5.13 oder höher im 8.5-Zweig oder PHP 8.6
- PostgreSQL mit der Erweiterung `pdo_pgsql`, [MySQL](guides/mysql.md) 8.4 oder MariaDB 10.11 mit `pdo_mysql`, oder [SQLite](guides/sqlite.md) 3.40 mit `pdo_sqlite`
- Die Erweiterung `mbstring`

## Installation

```bash
composer require ostrel-php/eyrie
```

Folge in einer Symfony- oder Laravel-Anwendung der Anleitung [Symfony](guides/symfony.md) oder [Laravel](guides/laravel.md), anstatt das unten gezeigte `Database`-Objekt zu erstellen: Das Framework erstellt es für dich.

## Eine Entität mappen

Eine Entität ist eine Klasse mit dem Attribut `#[Entity]`. Jede nicht statische Eigenschaft wird auf eine Spalte gemappt, deren Name in Snake Case steht: `createdAt` wird aus `created_at` gelesen.

```php
use Eyrie\Mapping\Column;
use Eyrie\Mapping\Entity;

#[Entity(table: 'users')]
final class User
{
    public function __construct(
        public readonly int $id,
        public string $email,
        public int $age,
        public UserStatus $status,
        public ?string $nickname,
        #[Column(name: 'registered_at')]
        public \DateTimeImmutable $createdAt,
    ) {}
}
```

- Ohne `table` ist der Tabellenname der Klassenname in Snake Case.
- `#[Column(name: ...)]` legt den Namen einer Spalte fest, die nicht der Konvention folgt.
- Unterstützte Typen: `int`, `float`, `bool`, `string`, `DateTimeImmutable` und Backed Enums. Ein nullable Typ wird auf eine nullable Spalte gemappt.

Entitäten werden erzeugt, ohne ihren Konstruktor aufzurufen, daher werden readonly- und private Eigenschaften unterstützt.

## Das Datenbankobjekt erstellen

`Database` erhält eine PDO-Verbindung und ein Cache-Verzeichnis, in dem die übersetzten Abfragen gespeichert werden:

```php
use Eyrie\Database;

$db = new Database(
    new \PDO('pgsql:host=localhost;dbname=app', 'app', 'secret'),
    __DIR__ . '/var/cache/eyrie',
);
```

`Database` hält keinen an eine Anfrage gebundenen Zustand: Erstelle es einmal, auch im Worker-Modus.

## Die Tabelle erstellen

Wenn die Tabelle noch nicht existiert, schreibt Eyrie sie ausgehend von der Entität als SQL-Migration:

```bash
composer require symfony/console
vendor/bin/eyrie migrations:generate create_users
vendor/bin/eyrie migrations:run
```

Die Anleitung [Migrationen](guides/migrations.md) zeigt die Datei `eyrie.php`, die diese Befehle lesen, und wie du eine bestehende Datenbank übernimmst.

## Eine erste Abfrage

```php
$adults = $db->from(User::class)
    ->where(fn(User $u) => $u->age >= 18)
    ->orderBy(fn(User $u) => $u->email)
    ->toList();
```

`toList()` gibt `User`-Objekte zurück. Die Closure wird nie aufgerufen: Eyrie liest ihren Code und übersetzt ihn in SQL.

Um das generierte SQL zu sehen, ohne es auszuführen, rufe `toSql()` auf:

```php
[$sql, $parameters] = $db->from(User::class)
    ->where(fn(User $u) => $u->age >= $min)
    ->toSql();
// SELECT t0."id", ... FROM "users" t0 WHERE (t0."age" >= ?)   [18]
```

## Nächste Schritte

- [Abfragen schreiben](guides/queries.md): Filter, Sortierung, Paginierung und Projektionen.
- [Relationen](guides/relations.md): Relationen mappen, navigieren und laden.
- [Daten schreiben](guides/writes.md): Einfügen, Aktualisieren, Löschen und Transaktionen.
- [Migrationen](guides/migrations.md): Tabellen aus den Entitäten erstellen und ändern.
- [Symfony](guides/symfony.md), [Laravel](guides/laravel.md) und [Ostrel](guides/ostrel.md): Eyrie in deinem Framework verwenden.
- [Übersetzungsregeln](guides/translation.md): was in einer Closure stehen darf.
- [Cache und Laufzeitumgebungen](guides/runtimes.md): php-fpm, FrankenPHP und Worker-Modus.
