---
title: Laravel
description: Eyrie in einer Laravel-Anwendung verwenden, einschließlich Octane, mit dem Aufwärmen des Caches in php artisan optimize.
source_blob: 1bd3cb49b14e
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
    'documents' => env('EYRIE_DOCUMENTS_URL'),             // MongoDB: siehe Dokumente in MongoDB weiter unten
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
use App\Entities\User;
use Eyrie\Database;
use Illuminate\Support\Facades\Auth;

final readonly class TenantDatabase
{
    public function __construct(private Database $db)
    {
    }

    public function get(): Database
    {
        $user = Auth::user(); // null, wenn niemand angemeldet ist

        return $user instanceof User ? $this->db->forTenant($user->tenant) : $this->db;
    }
}
```

`User` ist die Klasse des `model` aus `config/auth.php`, hier eine Entität des [Treibers `eyrie`](#authentifizierung), der ihre mit `#[Tenant]` markierte Relation lädt. Ohne Benutzer ist dies die Datenbank ohne Mandanten: Die öffentlichen Seiten funktionieren, und eine Abfrage auf einer Entität mit einem `#[Tenant]` wirft eine Exception und gibt niemals die Zeilen aller Mandanten zurück.

Jeder Aufruf gibt eine neue Kopie zurück, die die Verbindung teilt: Mit Octane geht nichts von einer Anfrage zur nächsten über.

## Entitäten in Routen

Laravel löst die Eloquent-Modelle einer Route von selbst auf, nicht die Entitäten. Sag ihm, wie es eine findet:

```php
// app/Providers/AppServiceProvider.php, in boot()
use App\Entities\Post;
use Eyrie\Database;
use Illuminate\Support\Facades\Route;

Route::bind('post', fn(string $id) => app(Database::class)
    ->from(Post::class)
    ->where(fn(Post $p) => $p->id === (int) $id)
    ->first() ?? abort(404));
```

```php
// routes/web.php
Route::get('/posts/{post}', fn(Post $post) => $post->title);
```

Für eine Entität mit einem [`#[Tenant]`](soft-delete-and-tenants.md#mandanten) verwende die Datenbank der Anfrage: `app(TenantDatabase::class)->get()`.

## Validierung

Die Regeln `Unique` und `Exists` von Eyrie lesen eine Eigenschaft einer Entität, mit den Meldungen der Regeln `unique` und `exists` von Laravel:

```php
use Eyrie\Bridge\Laravel\Rules\Exists;
use Eyrie\Bridge\Laravel\Rules\Unique;

$request->validate([
    'email' => ['required', 'email', new Unique(User::class, 'email')],
    'category' => ['required', new Exists(Category::class, 'id')],
]);
```

- `ignore:` gibt die Entität an, die gerade aktualisiert wird und ihren Wert behalten darf: `new Unique(User::class, 'email', ignore: $user)`.
- `Unique` liest dieselben Zeilen wie der eindeutige Schlüssel der Datenbank: die, die ein Filter verbirgt, und die mit einem [`#[SoftDelete]`](soft-delete-and-tenants.md#soft-delete) gelöschten, es sei denn, das `#[Unique]` lässt sie aus, mit `where: 'deleted_at IS NULL'`.
- Ein Wert, den die Eigenschaft nicht aufnehmen kann, etwa `abc` für einen `int`, existiert nirgends: `Exists` lehnt ihn ab, und `Unique` überlässt ihn den anderen Regeln.
- `db:` gibt die Datenbank der Anfrage an, für einen Mandanten oder [Filter](queries.md#filter-für-jede-abfrage): `new Unique(User::class, 'email', db: $tenantDatabase->get())`. Der Wert ist dann in diesem Mandanten eindeutig, oder in allen Mandanten mit `$db->allTenants()`.
- Behalte das [`#[Unique]`](migrations.md#die-tabellen-beschreiben) der Datenbank: Zwei Anfragen können die Regel gleichzeitig ausführen, bevor eine von beiden schreibt.

## Authentifizierung

Der Treiber `eyrie` lädt die Benutzer aus einer Entität:

```php
// config/auth.php
'providers' => [
    'users' => [
        'driver' => 'eyrie',
        'model' => App\Entities\User::class,
    ],
],
```

Die Entität implementiert `Illuminate\Contracts\Auth\Authenticatable`. Ihre Namen sind die der Eigenschaften, und `getAuthIdentifier()` gibt den Wert der Eigenschaft zurück, die `getAuthIdentifierName()` nennt:

```php
use Eyrie\Mapping\Entity;
use Eyrie\Mapping\Unique;
use Illuminate\Contracts\Auth\Authenticatable;

#[Entity(table: 'users')]
final class User implements Authenticatable
{
    public private(set) int $id;

    public ?string $rememberToken = null;

    public function __construct(#[Unique] public string $email, public string $password)
    {
    }

    public function getAuthIdentifierName(): string { return 'id'; }
    public function getAuthIdentifier(): int { return $this->id; }
    public function getAuthPasswordName(): string { return 'password'; }
    public function getAuthPassword(): string { return $this->password; }
    public function getRememberTokenName(): string { return 'rememberToken'; }
    public function getRememberToken(): ?string { return $this->rememberToken; }
    public function setRememberToken($value): void { $this->rememberToken = $value; }
}
```

`Auth::attempt(['email' => $email, 'password' => $password])` findet den Benutzer anhand der angegebenen Eigenschaften, abgesehen vom Passwort. Das „Angemeldet bleiben“-Token und ein Passwort, das nach einer Änderung der Konfiguration neu gehasht wird, werden allein in ihre Spalte geschrieben. Ein `readonly`-Passwort behält seinen bisherigen Hash: Deklariere es als `private(set)`. Der Benutzer wird mit der durch `#[Tenant]` markierten Relation geladen, und mit keiner anderen.

Der Provider liest die Benutzer **aller Mandanten**, da der Mandant meist vom Benutzer kommt. Die Adresse muss dann unter allen eindeutig sein: Zwei gefundene Benutzer werfen eine `Eyrie\Exception\LogicException`.

## Cache

- Mit `APP_DEBUG=true` wird eine Abfrage erneut übersetzt, wenn sich ihre Datei ändert. Andernfalls wird dem Cache vertraut.
- `php artisan eyrie:warm` übersetzt jede Abfrage aus `paths` in `cache_path` und listet die auf, die nicht übersetzt werden können, mit ihrer Datei und Zeile. Es beendet sich mit einem Code ungleich null, wenn eine gefunden wird: Führe es in der CI und beim Deployment aus.
- `php artisan optimize` führt `eyrie:warm` aus, und `php artisan optimize:clear` führt `eyrie:clear` aus, das die übersetzten Abfragen entfernt. `optimize` kann das Vorwärmen als erledigt anzeigen, auch wenn eine Abfrage nicht übersetzt werden kann: Führe in der CI und in Deployment-Skripten `php artisan eyrie:warm` allein aus, das fehlschlägt.
- Laravel hat kein `eyrie:lint`: `eyrie:warm` prüft die Abfragen ebenfalls. Die [Konfigurationsreferenz](configuration.md#befehle) ordnet die Befehle jeder Integration zu.

Der Service-Provider setzt keinen [`QueryLogger`](../api/extension.md#querylogger).

## Migrationen

`eyrie:migrations:generate`, `eyrie:migrations:run`, `eyrie:migrations:status` und `eyrie:schema:check` verwalten die Tabellen der Entitäten: siehe [Migrationen](migrations.md). Sie sind von den Migrationen von Laravel, `php artisan migrate`, getrennt und legen ihre Dateien standardmäßig in `database/eyrie` ab.

Der Service-Provider registriert außerdem `Eyrie\Schema\Migrations` als Singleton, das aus der Konfiguration gebaut wird: Löse es auf, um die Migrationen aus PHP auszuführen, mit `app(Eyrie\Schema\Migrations::class)->run()`.

## Dokumente in MongoDB

Der [Dokumenten-Mapper](documents.md), noch experimentell, hat seine eigene Verbindung. Seine URL nennt die Datenbank:

```bash
# .env
EYRIE_DOCUMENTS_URL="mongodb://user:password@mongodb:27017/shop?replicaSet=rs0"
```

Injiziere `Eyrie\Document\DocumentStore`, wo du ihn brauchst: ein Singleton, wie `Database`.

- Der Driver `eyrie` aus `config/auth.php` und die Regeln `Unique` und `Exists` lesen das Attribut der Klasse, `#[Entity]` oder `#[Document]`, um die Datenbank zu wählen. Ihr `db:` akzeptiert einen `DocumentStore`, etwa den eines Tenants.
- `eyrie:warm` schließt die Abfragen auf den Dokumenten ein.
- `eyrie:indexes:check` und `eyrie:indexes:create` ersetzen die Migrationen: siehe [Indizes](documents.md#indizes).

Benutzer und Passwort der URL sind die der Datenbank, die sie nennt. Sind sie in `admin` definiert, wie im Docker-Image von MongoDB, füge ihren Optionen `authSource=admin` hinzu.
