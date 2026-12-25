---
title: Laravel
description: Eyrie in einer Laravel-Anwendung verwenden, einschließlich Octane, mit dem Aufwärmen des Caches in php artisan optimize.
source_blob: 12145fe61314
---

Eyrie liefert einen Service-Provider für Laravel 13 mit.

## Installation

```bash
composer require ostrel-php/eyrie
```

Laravel erkennt den Service-Provider `Eyrie\Bridge\Laravel\EyrieServiceProvider` über den Eintrag `extra.laravel.providers` der `composer.json` von Eyrie: Es ist nichts zu registrieren. Wenn deine Anwendung die Paketerkennung deaktiviert, füge den Provider zu `bootstrap/providers.php` hinzu.

## Konfiguration

Eyrie verwendet eine Datenbankverbindung aus `config/database.php`, die eine `pgsql`-, [`mysql`](mysql.md)-, `mariadb`- oder [`sqlite`](sqlite.md)-Verbindung sein muss. Sie wird in dieser Reihenfolge gewählt:

1. `EYRIE_DATABASE_URL`, eine URL wie `postgresql://app:secret@localhost:5432/app`, wenn sie gesetzt ist.
2. Andernfalls die von `EYRIE_CONNECTION` genannte Verbindung oder die Standardverbindung von Laravel. Hat diese Verbindung eine `url`, wird die URL verwendet.
3. Andernfalls ihre `driver`, `host`, `port`, `database`, `username` und `password`. Ihre anderen Schlüssel, etwa `charset` oder `options`, werden nicht gelesen.

Eine URL akzeptiert die Schemata `postgresql://`, `mysql://`, `mariadb://` und `sqlite://`. Ihr Query-String wird ignoriert, abgesehen von der Erkennung von MariaDB über `serverVersion`: `?sslmode=require` hat keine Wirkung. Siehe [Verbindungs-URLs](configuration.md#verbindungs-urls).

Um die anderen Einstellungen zu ändern, veröffentliche die Konfiguration:

```bash
php artisan vendor:publish --tag=eyrie-config
```

```php
// config/eyrie.php
return [
    'url' => env('EYRIE_DATABASE_URL'),
    'connection' => env('EYRIE_CONNECTION'),
    'persistent' => env('EYRIE_PERSISTENT', false),        // keeps the connection of each php-fpm process
    'paths' => [app_path()],                              // the entities, and the queries to warm up
    'cache_path' => storage_path('framework/cache/eyrie'), // translated queries
    'migrations' => database_path('eyrie'),               // directory of the SQL migrations
    'ignored_tables' => ['telescope_*'],                  // default: []
    'ignored_columns' => ['users.legacy_code'],           // default: []
    'functions' => database_path('functions'),            // functions and procedures, one .sql file each
    'ignored_functions' => [],
];
```

- **`paths`** ist der Ort, an dem `eyrie:warm` die Abfragen sucht, und auch der Ort, an dem die Migrationen und `eyrie:schema:check` die Entitäten finden. Eine Entität außerhalb dieser Pfade ist für die Migrationen unsichtbar: Ihre Tabelle wird nie erstellt.
- **`EYRIE_PERSISTENT=true`** in `.env` aktiviert persistente Verbindungen: Laravel liest `true` und `false` als Booleans. Siehe [Persistente Verbindungen](runtimes.md#persistente-verbindungen).
- **`APP_DEBUG`** entscheidet, ob eine Abfrage erneut übersetzt wird, wenn sich ihre Datei ändert: siehe [Cache](#cache).

Die [Konfigurationsreferenz](configuration.md#laravel-service-provider) nennt den Typ und den Standardwert jedes Schlüssels.

## Die Datenbank verwenden

Injiziere `Eyrie\Database` oder löse es mit `app(Eyrie\Database::class)` auf:

```php
use Eyrie\Database;

final class UserController
{
    public function index(Database $db): array
    {
        return $db->from(User::class)->where(fn(User $u) => $u->age >= 18)->select(fn(User $u) => ['email' => $u->email])->toList();
    }
}
```

`Database` ist ein Singleton, das keinen an eine Anfrage gebundenen Zustand hält: Es ist mit Octane sicher.

In `php artisan tinker` löst eine Abfrage `Eyrie\Exception\UntranslatableExpression` aus: Eyrie liest die Closures aus ihrer Datei, und die von tinker haben keine, da sie aus `eval()` stammen. Rufe stattdessen eine Methode einer Klasse der Anwendung auf, etwa `app(UserRepository::class)->adults()`.

## Nach dem aktuellen Benutzer filtern

Der [Mandant](soft-delete-and-tenants.md#mandanten) und die [Filter](queries.md#filter-für-jede-abfrage) hängen von der Anfrage ab: Baue die Datenbank der Anfrage bei Bedarf aus dem aktuellen Benutzer auf, anstatt sie in einem Singleton zu speichern.

```php
use App\Models\User;
use Eyrie\Database;
use Illuminate\Support\Facades\Auth;

final readonly class TenantDatabase
{
    public function __construct(private Database $db)
    {
    }

    public function get(): Database
    {
        $user = Auth::user();
        if (!$user instanceof User) { // Auth::user() returns an Authenticatable, or null when nobody is logged in
            throw new \LogicException('No user of the application is logged in');
        }

        return $this->db->forTenant($user->tenant);
    }
}
```

Jeder Aufruf gibt eine neue Kopie zurück, die die Verbindung teilt: Mit Octane geht nichts von einer Anfrage zur nächsten über.

## Cache

- Mit `APP_DEBUG=true` wird eine Abfrage erneut übersetzt, wenn sich ihre Datei ändert. Andernfalls wird dem Cache vertraut.
- `php artisan eyrie:warm` übersetzt jede Abfrage aus `paths` in `cache_path` und listet die auf, die nicht übersetzt werden können, mit ihrer Datei und Zeile. Es beendet sich mit einem Code ungleich null, wenn eine gefunden wird: Führe es in der CI und beim Deployment aus.
- `php artisan optimize` führt `eyrie:warm` aus, und `php artisan optimize:clear` führt `eyrie:clear` aus, das die übersetzten Abfragen entfernt. `optimize` kann das Vorwärmen als erledigt anzeigen, auch wenn eine Abfrage nicht übersetzt werden kann: Führe in der CI und in Deployment-Skripten `php artisan eyrie:warm` allein aus, das fehlschlägt.
- Laravel hat kein `eyrie:lint`: `eyrie:warm` prüft die Abfragen ebenfalls. Die [Konfigurationsreferenz](configuration.md#befehle) ordnet die Befehle jeder Integration zu.

Der Service-Provider setzt keinen [`QueryLogger`](../api/extension.md#querylogger).

## Migrationen

`eyrie:migrations:generate`, `eyrie:migrations:run`, `eyrie:migrations:status` und `eyrie:schema:check` verwalten die Tabellen der Entitäten: siehe [Migrationen](migrations.md). Sie sind von den Migrationen von Laravel, `php artisan migrate`, getrennt und legen ihre Dateien standardmäßig in `database/eyrie` ab.

Der Service-Provider registriert außerdem `Eyrie\Schema\Migrations` als Singleton, das aus der Konfiguration gebaut wird: Löse es auf, um die Migrationen aus PHP auszuführen, mit `app(Eyrie\Schema\Migrations::class)->run()`.
