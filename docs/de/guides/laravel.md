---
title: Laravel
description: Eyrie in einer Laravel-Anwendung verwenden, einschließlich Octane, mit dem Aufwärmen des Caches in php artisan optimize.
source_blob: 88591249c855
---

Eyrie liefert einen Service Provider für Laravel 13. Laravel erkennt ihn automatisch, sobald das Paket installiert ist.

## Konfiguration

Eyrie verwendet die Datenbankverbindung aus `config/database.php`, die eine `pgsql`-, [`mysql`](mysql.md)-, `mariadb`- oder [`sqlite`](sqlite.md)-Verbindung sein muss: die Standardverbindung oder die mit `EYRIE_CONNECTION` benannte. `EYRIE_DATABASE_URL` legt stattdessen eine URL fest.

Um die übrigen Einstellungen zu ändern, veröffentliche die Konfiguration:

```bash
php artisan vendor:publish --tag=eyrie-config
```

```php
// config/eyrie.php
return [
    'url' => env('EYRIE_DATABASE_URL'),
    'connection' => env('EYRIE_CONNECTION'),
    'persistent' => env('EYRIE_PERSISTENT', false),        // keeps the connection on php-fpm
    'paths' => [app_path()],                              // where the warm-up searches the queries
    'cache_path' => storage_path('framework/cache/eyrie'), // translated queries
    'migrations' => database_path('eyrie'),
    'ignored_tables' => ['telescope_*'],
    'ignored_columns' => ['users.legacy_code'],
    'functions' => database_path('functions'),
    'ignored_functions' => [],
];
```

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

`Database` ist ein Singleton, der keinen an eine Anfrage gebundenen Zustand hält: Er kann gefahrlos mit Octane verwendet werden.

## Nach dem aktuellen Benutzer filtern

Der [Mandant](queries.md#soft-delete-und-mandanten) und die [Filter](queries.md#filter-für-jede-abfrage) hängen von der Anfrage ab: Erstelle die Datenbank der Anfrage, wenn sie gebraucht wird, ausgehend vom aktuellen Benutzer, statt sie in einem Singleton zu speichern.

```php
use Eyrie\Database;
use Illuminate\Support\Facades\Auth;

final readonly class TenantDatabase
{
    public function __construct(private Database $db)
    {
    }

    public function get(): Database
    {
        $user = Auth::user() ?? throw new \LogicException('No user is logged in');

        return $this->db->forTenant($user->tenant);
    }
}
```

Jeder Aufruf gibt eine neue Kopie zurück, die die Verbindung teilt: Mit Octane geht nichts von einer Anfrage an die nächste über.

## Cache

- Mit `APP_DEBUG=true` wird eine Abfrage erneut übersetzt, wenn sich ihre Datei ändert. Andernfalls wird dem Cache vertraut.
- `php artisan eyrie:warm` übersetzt jede Abfrage aus `paths` und listet diejenigen, die nicht übersetzt werden können, mit ihrer Datei und Zeile auf. Der Befehl schlägt fehl, sobald eine gefunden wird: Führe ihn in der CI aus.
- `php artisan optimize` führt `eyrie:warm` aus, und `php artisan optimize:clear` führt `eyrie:clear` aus, das die übersetzten Abfragen entfernt.

## Migrationen

`eyrie:migrations:generate`, `eyrie:migrations:run`, `eyrie:migrations:status` und `eyrie:schema:check` verwalten die Tabellen der Entitäten: siehe [Migrationen](migrations.md).
