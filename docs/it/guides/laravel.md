---
title: Laravel
description: Usare Eyrie in un'applicazione Laravel, Octane incluso, con il riscaldamento della cache in php artisan optimize.
source_blob: 12145fe61314
---

Eyrie include un service provider per Laravel 13.

## Installazione

```bash
composer require ostrel-php/eyrie
```

Laravel rileva il service provider, `Eyrie\Bridge\Laravel\EyrieServiceProvider`, tramite la voce `extra.laravel.providers` del `composer.json` di Eyrie: non c'è nulla da registrare. Se la tua applicazione disattiva il package discovery, aggiungi il provider a `bootstrap/providers.php`.

## Configurazione

Eyrie usa una connessione al database di `config/database.php`, che deve essere una connessione `pgsql`, [`mysql`](mysql.md), `mariadb` o [`sqlite`](sqlite.md). Viene scelta in quest'ordine:

1. `EYRIE_DATABASE_URL`, un URL come `postgresql://app:secret@localhost:5432/app`, quando è impostato.
2. Altrimenti, la connessione indicata da `EYRIE_CONNECTION`, o la connessione predefinita di Laravel. Quando questa connessione ha un `url`, viene usato l'URL.
3. Altrimenti, i suoi `driver`, `host`, `port`, `database`, `username` e `password`. Le sue altre chiavi, come `charset` o `options`, non vengono lette.

Un URL accetta gli schemi `postgresql://`, `mysql://`, `mariadb://` e `sqlite://`. La sua query string viene ignorata, a parte il rilevamento di MariaDB tramite `serverVersion`: `?sslmode=require` non ha alcun effetto. Vedi [URL di connessione](configuration.md#url-di-connessione).

Per modificare le altre impostazioni, pubblica la configurazione:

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

- **`paths`** è dove `eyrie:warm` cerca le query, e anche dove le migrazioni ed `eyrie:schema:check` trovano le entità. Un'entità al di fuori di questi percorsi è invisibile per le migrazioni: la sua tabella non viene mai creata.
- **`EYRIE_PERSISTENT=true`** in `.env` attiva le connessioni persistenti: Laravel legge `true` e `false` come booleani. Vedi [Connessioni persistenti](runtimes.md#connessioni-persistenti).
- **`APP_DEBUG`** decide se una query viene tradotta di nuovo quando il suo file cambia: vedi [Cache](#cache).

Il [riferimento della configurazione](configuration.md#service-provider-laravel) fornisce il tipo e il valore predefinito di ogni chiave.

## Usare il database

Inietta `Eyrie\Database`, o risolvilo con `app(Eyrie\Database::class)`:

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

`Database` è un singleton che non conserva alcuno stato legato a una richiesta: è sicuro con Octane.

In `php artisan tinker`, una query lancia `Eyrie\Exception\UntranslatableExpression`: Eyrie legge le closure dal loro file, e quelle di tinker non ne hanno, perché vengono da `eval()`. Chiama invece un metodo di una classe dell'applicazione, come `app(UserRepository::class)->adults()`.

## Filtrare in base all'utente corrente

Il [tenant](soft-delete-and-tenants.md#tenant) e i [filtri](queries.md#filtri-per-ogni-query) dipendono dalla richiesta: costruisci il database della richiesta quando serve, a partire dall'utente corrente, invece di memorizzarlo in un singleton.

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

Ogni chiamata restituisce una nuova copia, che condivide la connessione: nulla passa da una richiesta all'altra con Octane.

## Cache

- Con `APP_DEBUG=true`, una query viene tradotta di nuovo quando il suo file cambia. Altrimenti la cache è considerata affidabile.
- `php artisan eyrie:warm` traduce ogni query di `paths` in `cache_path`, ed elenca quelle che non possono essere tradotte, con il loro file e la loro riga. Termina con un codice diverso da zero quando ne trova una: eseguilo in CI e al deploy.
- `php artisan optimize` esegue `eyrie:warm`, e `php artisan optimize:clear` esegue `eyrie:clear`, che rimuove le query tradotte. `optimize` può mostrare il riscaldamento come riuscito anche quando una query non può essere tradotta: in CI e negli script di deploy, esegui `php artisan eyrie:warm` da solo, che fallisce.
- Laravel non ha `eyrie:lint`: anche `eyrie:warm` verifica le query. Il [riferimento della configurazione](configuration.md#comandi) fa corrispondere i comandi di ogni integrazione.

Il service provider non imposta alcun [`QueryLogger`](../api/extension.md#querylogger).

## Migrazioni

`eyrie:migrations:generate`, `eyrie:migrations:run`, `eyrie:migrations:status` ed `eyrie:schema:check` gestiscono le tabelle delle entità: vedi [Migrazioni](migrations.md). Sono separati dalle migrazioni di Laravel, `php artisan migrate`, e conservano i loro file in `database/eyrie` per impostazione predefinita.

Il service provider registra anche `Eyrie\Schema\Migrations` come singleton, costruito a partire dalla configurazione: risolvilo per eseguire le migrazioni da PHP, con `app(Eyrie\Schema\Migrations::class)->run()`.
