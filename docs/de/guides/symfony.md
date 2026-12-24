---
title: Symfony
description: Eyrie in einer Symfony-Anwendung verwenden, mit dem Aufwärmen des Caches, einem Lint-Befehl und einem Profiler-Panel.
source_blob: 6d8ec5825c91
---

Eyrie liefert ein Symfony-Bundle für Symfony 8.2 und höher.

## Installation

Eyrie hat ein eigenes [Symfony-Flex][flex]-Recipe-Repository, da die beigetragenen Recipes von Symfony nur Pakete unter der MIT- oder BSD-Lizenz akzeptieren. Trage es einmal in die `composer.json` deiner Anwendung ein. Wenn sie bereits eine `endpoint`-Liste hat, etwa für Ostrel, füge die erste Adresse dort hinzu:

```json
{
    "extra": {
        "symfony": {
            "endpoint": [
                "https://api.github.com/repos/Ostrel-php/eyrie-recipes/contents/index.json",
                "flex://defaults"
            ]
        }
    }
}
```

Installiere dann Eyrie:

```bash
composer require ostrel-php/eyrie
```

Das Recipe registriert das Bundle, erstellt `config/packages/eyrie.yaml` mit allen Optionen und zeigt in `.env`, wie `DATABASE_URL` definiert wird.

### Ohne Flex

Registriere das Bundle in `config/bundles.php`:

```php
return [
    // ...
    Eyrie\Bridge\Symfony\EyrieBundle::class => ['all' => true],
];
```

### Konfiguration

Standardmäßig verbindet sich Eyrie mit der PostgreSQL-, [MySQL](mysql.md)-, MariaDB- oder [SQLite](sqlite.md)-Datenbank aus `DATABASE_URL`. Um eine andere zu verwenden oder um festzulegen, wo die Abfragen gesucht werden:

```yaml
# config/packages/eyrie.yaml
eyrie:
    url: '%env(EYRIE_DATABASE_URL)%'   # default: '%env(DATABASE_URL)%'
    persistent: false                  # true: keeps the connection on php-fpm
    paths: ['%kernel.project_dir%/src'] # where the warm-up searches the queries
    migrations: '%kernel.project_dir%/migrations'
    ignored_tables: ['messenger_*']
    ignored_columns: ['users.legacy_code']
    functions: '%kernel.project_dir%/database'
    ignored_functions: []
```

## Die Datenbank verwenden

Injiziere `Eyrie\Database` dort, wo du es brauchst:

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

Der Service hält keinen an eine Anfrage gebundenen Zustand: Er kann gefahrlos im Worker-Modus von FrankenPHP verwendet werden.

## Nach dem aktuellen Benutzer filtern

Der [Mandant](queries.md#soft-delete-und-mandanten) und die [Filter](queries.md#filter-für-jede-abfrage) hängen von der Anfrage ab: Erstelle die Datenbank der Anfrage, wenn sie gebraucht wird, ausgehend vom aktuellen Benutzer, statt sie in einem Service zu speichern.

```php
use Eyrie\Database;
use Symfony\Bundle\SecurityBundle\Security;

final readonly class TenantDatabase
{
    public function __construct(private Database $db, private Security $security)
    {
    }

    public function get(): Database
    {
        $user = $this->security->getUser() ?? throw new \LogicException('No user is logged in');

        return $this->db->forTenant($user->tenant);
    }
}
```

Jeder Aufruf gibt eine neue Kopie zurück, die die Verbindung teilt: Im Worker-Modus geht nichts von einer Anfrage an die nächste über.

## Cache und Umgebungen

- Die übersetzten Abfragen werden in `var/cache/<env>/eyrie` gespeichert.
- Im Debug-Modus wird eine Abfrage erneut übersetzt, wenn sich ihre Datei ändert. Andernfalls wird dem Cache vertraut, und er wird mit dem Symfony-Cache geleert.
- `cache:warmup`, das von `cache:clear` ausgeführt wird, übersetzt jede Abfrage aus `paths`: Die erste Anfrage bezahlt nicht dafür.

## Die Abfragen prüfen

`bin/console eyrie:lint` übersetzt jede Abfrage aus `paths` und listet diejenigen, die nicht übersetzt werden können, mit ihrer Datei und Zeile auf. Der Befehl schlägt fehl, sobald eine gefunden wird: Führe ihn in der CI aus.

## Profiler

Im Debug-Modus zeigt der Web-Profiler ein Eyrie-Panel: die Anweisungen der Anfrage mit ihren Parametern und ihrer Dauer sowie die Anzahl der Abfrage-Closures, die im Speicher gefunden, im Datei-Cache gefunden oder übersetzt wurden.

## Migrationen

`eyrie:migrations:generate`, `eyrie:migrations:run`, `eyrie:migrations:status` und `eyrie:schema:check` verwalten die Tabellen der Entitäten: siehe [Migrationen](migrations.md).

[flex]: https://symfony.com/doc/current/setup/flex.html
