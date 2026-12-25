---
title: Symfony
description: Eyrie in einer Symfony-Anwendung verwenden, mit dem Aufwärmen des Caches, einem Lint-Befehl und einem Profiler-Panel.
source_blob: db2b1f348256
---

Eyrie liefert ein Symfony-Bundle für Symfony 8.2 und neuer mit.

## Installation

Eyrie hat sein eigenes Recipe-Repository für [Symfony Flex][flex], da die Contrib-Recipes von Symfony nur Pakete unter der MIT- oder BSD-Lizenz akzeptieren. Trage es einmal in der `composer.json` deiner Anwendung ein. Wenn sie bereits eine `endpoint`-Liste hat, etwa für Ostrel, füge die erste Adresse hinzu:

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

Das Recipe registriert das Bundle, erstellt `config/packages/eyrie.yaml` mit jeder Option und zeigt in `.env`, wie `DATABASE_URL` definiert wird.

### Ohne Flex

Registriere das Bundle in `config/bundles.php`:

```php
return [
    // ...
    Eyrie\Bridge\Symfony\EyrieBundle::class => ['all' => true],
];
```

### Konfiguration

Standardmäßig verbindet sich Eyrie mit der PostgreSQL-, [MySQL](mysql.md)-, MariaDB- oder [SQLite](sqlite.md)-Datenbank aus `DATABASE_URL`. Jeder Schlüssel ist optional; die folgenden Werte sind die Standardwerte, abgesehen von den Beispielen für `url`, `ignored_tables` und `ignored_columns`:

```yaml
# config/packages/eyrie.yaml
eyrie:
    url: '%env(EYRIE_DATABASE_URL)%'             # default: '%env(resolve:DATABASE_URL)%'
    persistent: false                            # true: keeps the connection of each php-fpm process
    paths: ['%kernel.project_dir%/src']          # the entities, and the queries to warm up and lint
    migrations: '%kernel.project_dir%/migrations' # directory of the SQL migrations
    ignored_tables: ['messenger_*']              # default: []
    ignored_columns: ['users.legacy_code']       # default: []
    functions: '%kernel.project_dir%/database'   # functions and procedures, one .sql file each
    ignored_functions: []
```

- **`paths`** ist der Ort, an dem das Aufwärmen des Caches und `eyrie:lint` die Abfragen suchen, und auch der Ort, an dem die Migrationen und `eyrie:schema:check` die Entitäten finden. Eine Entität außerhalb dieser Pfade ist für die Migrationen unsichtbar: Ihre Tabelle wird nie erstellt.
- **`url`** akzeptiert URLs mit `postgresql://`, `mysql://`, `mariadb://` und `sqlite://`. Ihr Query-String wird ignoriert, abgesehen von der Erkennung von MariaDB über `serverVersion`: Optionen wie `?sslmode=require` oder `?charset=utf8` einer Doctrine-`DATABASE_URL` haben keine Wirkung. Siehe [Verbindungs-URLs](configuration.md#verbindungs-urls).

`bin/console config:dump-reference eyrie` gibt jeden Schlüssel mit seiner Beschreibung aus. Die [Konfigurationsreferenz](configuration.md#symfony-bundle) nennt ihre Typen und Standardwerte.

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

Der Service hält keinen an eine Anfrage gebundenen Zustand: Er ist im Worker-Modus von FrankenPHP sicher.

## Nach dem aktuellen Benutzer filtern

Der [Mandant](soft-delete-and-tenants.md#mandanten) und die [Filter](queries.md#filter-für-jede-abfrage) hängen von der Anfrage ab: Baue die Datenbank der Anfrage bei Bedarf aus dem aktuellen Benutzer auf, anstatt sie in einem Service zu speichern.

```php
use Eyrie\Database;
use App\Entity\User;
use Symfony\Bundle\SecurityBundle\Security;

final readonly class TenantDatabase
{
    public function __construct(private Database $db, private Security $security)
    {
    }

    public function get(): Database
    {
        $user = $this->security->getUser();
        if (!$user instanceof User) { // getUser() returns a UserInterface, or null when nobody is logged in
            throw new \LogicException('No user of the application is logged in');
        }

        return $this->db->forTenant($user->tenant);
    }
}
```

`forTenant()` löst `Eyrie\Exception\InvalidArgumentException` aus, wenn das Objekt weder eine Entität noch ein als Ganzzahl oder Text gespeicherter Wert ist, etwa eine `Uuid` oder ein Backed Enum. Jeder Aufruf gibt eine neue Kopie zurück, die die Verbindung teilt: Im Worker-Modus geht nichts von einer Anfrage zur nächsten über.

## Cache und Umgebungen

- Die übersetzten Abfragen werden in `var/cache/<env>/eyrie` gespeichert.
- `autoReload` folgt `kernel.debug`. Im Debug-Modus wird eine Abfrage erneut übersetzt, wenn sich ihre Datei ändert. Andernfalls wird dem Cache vertraut, und er wird mit dem Symfony-Cache geleert (`cache:clear`).
- `cache:warmup`, das von `cache:clear` ausgeführt wird, übersetzt jede Abfrage aus `paths`: Die erste Anfrage bezahlt dafür nicht. Eine Abfrage, die nicht übersetzt werden kann, wird übersprungen, ohne dass das Aufwärmen fehlschlägt: `eyrie:lint` meldet sie.
- Das Aufwärmen öffnet die Verbindung nicht: Es läuft, wenn das Image eines Containers gebaut wird, ohne Datenbank.

## Die Abfragen prüfen

`bin/console eyrie:lint` übersetzt jede Abfrage aus `paths` und listet die auf, die nicht übersetzt werden können, mit ihrer Datei und Zeile. Es schreibt nichts in den Cache und beendet sich mit einem Code ungleich null, wenn eine gefunden wird: Führe es in der CI aus.

## Profiler

Im Debug-Modus zeigt der Web-Profiler ein Eyrie-Panel: die Anweisungen der Anfrage mit ihren Parametern und ihrer Dauer sowie wie viele Abfrage-Closures im Speicher gefunden, im Datei-Cache gefunden oder übersetzt wurden. Außerhalb des Debug-Modus wird keine Anweisung protokolliert.

Das Bundle hat keine Option für deinen eigenen [`QueryLogger`](../api/extension.md#querylogger).

## Migrationen

`eyrie:migrations:generate`, `eyrie:migrations:run`, `eyrie:migrations:status` und `eyrie:schema:check` verwalten die Tabellen der Entitäten: siehe [Migrationen](migrations.md).

Das Bundle registriert außerdem `Eyrie\Schema\Migrations` als Service, der aus der obigen Konfiguration gebaut wird. Injiziere ihn, um die Migrationen aus PHP auszuführen, in einem Deployment-Skript oder einem Test:

```php
use Eyrie\Schema\Migrations;

final readonly class Deployer
{
    public function __construct(private Migrations $migrations)
    {
    }

    /** @return list<string> the migrations that were run */
    public function migrate(): array
    {
        return $this->migrations->run();
    }
}
```

Der Service `Database` ist auch als öffentlicher Service `eyrie` verfügbar, ein Alias von `Eyrie\Database`.

[flex]: https://symfony.com/doc/current/setup/flex.html
