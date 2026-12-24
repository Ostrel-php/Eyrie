---
title: Laravel
description: Usa Eyrie in un'applicazione Laravel, Octane incluso, con il riscaldamento della cache in php artisan optimize.
source_blob: 88591249c855
---

Eyrie include un service provider per Laravel 13. Laravel lo rileva automaticamente quando il pacchetto viene installato.

## Configurazione

Eyrie usa la connessione al database di `config/database.php`, che deve essere una connessione `pgsql`, [`mysql`](mysql.md), `mariadb` o [`sqlite`](sqlite.md): quella predefinita, o quella indicata da `EYRIE_CONNECTION`. `EYRIE_DATABASE_URL` imposta invece un URL.

Per modificare le altre impostazioni, pubblica la configurazione:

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

## Usare il database

Inietta `Eyrie\Database`, oppure risolvilo con `app(Eyrie\Database::class)`:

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

## Filtrare in base all'utente corrente

Il [tenant](queries.md#soft-delete-e-tenant) e i [filtri](queries.md#filtri-per-ogni-query) dipendono dalla richiesta: costruisci il database della richiesta quando serve, a partire dall'utente corrente, invece di conservarlo in un singleton.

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

Ogni chiamata restituisce una nuova copia, che condivide la connessione: nulla passa da una richiesta alla successiva con Octane.

## Cache

- Con `APP_DEBUG=true`, una query viene tradotta di nuovo quando il suo file cambia. Altrimenti la cache viene considerata affidabile.
- `php artisan eyrie:warm` traduce tutte le query di `paths`, ed elenca quelle che non possono essere tradotte, con il loro file e la loro riga. Fallisce quando ne trova una: eseguilo in CI.
- `php artisan optimize` esegue `eyrie:warm`, e `php artisan optimize:clear` esegue `eyrie:clear`, che rimuove le query tradotte.

## Migrazioni

`eyrie:migrations:generate`, `eyrie:migrations:run`, `eyrie:migrations:status` e `eyrie:schema:check` gestiscono le tabelle delle entità: vedi [Migrazioni](migrations.md).
