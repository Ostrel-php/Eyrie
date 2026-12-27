---
title: Laravel
description: Usare Eyrie in un'applicazione Laravel, Octane incluso, con il riscaldamento della cache in php artisan optimize.
source_blob: 1bd3cb49b14e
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
    'documents' => env('EYRIE_DOCUMENTS_URL'),             // MongoDB: vedi Documenti di MongoDB più sotto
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
        $user = Auth::user(); // null quando nessuno è autenticato

        return $user instanceof User ? $this->db->forTenant($user->tenant) : $this->db;
    }
}
```

`User` è la classe del `model` di `config/auth.php`, qui un'entità del [driver `eyrie`](#autenticazione), che carica la sua relazione contrassegnata con `#[Tenant]`. Senza utente, è il database senza tenant: le pagine pubbliche funzionano, e una query su un'entità con `#[Tenant]` lancia un'eccezione, senza mai restituire le righe di tutti i tenant.

Ogni chiamata restituisce una nuova copia, che condivide la connessione: nulla passa da una richiesta all'altra con Octane.

## Entità nelle rotte

Laravel risolve da solo i modelli Eloquent di una rotta, non le entità. Indicagli come trovarne una:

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

Per un'entità con un [`#[Tenant]`](soft-delete-and-tenants.md#tenant), usa il database della richiesta: `app(TenantDatabase::class)->get()`.

## Validazione

Le regole `Unique` ed `Exists` di Eyrie leggono una proprietà di un'entità, con i messaggi delle regole `unique` ed `exists` di Laravel:

```php
use Eyrie\Bridge\Laravel\Rules\Exists;
use Eyrie\Bridge\Laravel\Rules\Unique;

$request->validate([
    'email' => ['required', 'email', new Unique(User::class, 'email')],
    'category' => ['required', new Exists(Category::class, 'id')],
]);
```

- `ignore:` fornisce l'entità in corso di aggiornamento, che può mantenere il suo valore: `new Unique(User::class, 'email', ignore: $user)`.
- `Unique` legge le stesse righe della chiave univoca del database: quelle che un filtro nasconde, e quelle eliminate con un [`#[SoftDelete]`](soft-delete-and-tenants.md#soft-delete), a meno che il `#[Unique]` le escluda, con `where: 'deleted_at IS NULL'`.
- Un valore che la proprietà non può contenere, come `abc` per un `int`, non esiste da nessuna parte: `Exists` lo rifiuta, e `Unique` lo lascia alle altre regole.
- `db:` fornisce il database della richiesta, per un tenant o dei [filtri](queries.md#filtri-per-ogni-query): `new Unique(User::class, 'email', db: $tenantDatabase->get())`. Il valore è allora univoco in questo tenant, o in tutti i tenant con `$db->allTenants()`.
- Mantieni il [`#[Unique]`](migrations.md#descrivere-le-tabelle) del database: due richieste possono eseguire la regola nello stesso momento, prima che una delle due scriva.

## Autenticazione

Il driver `eyrie` carica gli utenti da un'entità:

```php
// config/auth.php
'providers' => [
    'users' => [
        'driver' => 'eyrie',
        'model' => App\Entities\User::class,
    ],
],
```

L'entità implementa `Illuminate\Contracts\Auth\Authenticatable`. I suoi nomi sono quelli delle proprietà, e `getAuthIdentifier()` restituisce il valore di quella indicata da `getAuthIdentifierName()`:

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

`Auth::attempt(['email' => $email, 'password' => $password])` trova l'utente in base alle proprietà fornite, a parte la password. Il token «ricordami», e una password di cui si ricalcola l'hash quando cambia la configurazione, vengono scritti da soli, nella loro colonna. Una password `readonly` mantiene l'hash precedente: dichiarala `private(set)`. L'utente viene caricato con la relazione contrassegnata con `#[Tenant]`, e nessun'altra.

Il provider legge gli utenti di **tutti i tenant**, poiché di solito il tenant deriva dall'utente. L'indirizzo deve quindi essere univoco tra tutti: due utenti trovati lanciano una `Eyrie\Exception\LogicException`.

## Cache

- Con `APP_DEBUG=true`, una query viene tradotta di nuovo quando il suo file cambia. Altrimenti la cache è considerata affidabile.
- `php artisan eyrie:warm` traduce ogni query di `paths` in `cache_path`, ed elenca quelle che non possono essere tradotte, con il loro file e la loro riga. Termina con un codice diverso da zero quando ne trova una: eseguilo in CI e al deploy.
- `php artisan optimize` esegue `eyrie:warm`, e `php artisan optimize:clear` esegue `eyrie:clear`, che rimuove le query tradotte. `optimize` può mostrare il riscaldamento come riuscito anche quando una query non può essere tradotta: in CI e negli script di deploy, esegui `php artisan eyrie:warm` da solo, che fallisce.
- Laravel non ha `eyrie:lint`: anche `eyrie:warm` verifica le query. Il [riferimento della configurazione](configuration.md#comandi) fa corrispondere i comandi di ogni integrazione.

Il service provider non imposta alcun [`QueryLogger`](../api/extension.md#querylogger).

## Migrazioni

`eyrie:migrations:generate`, `eyrie:migrations:run`, `eyrie:migrations:status` ed `eyrie:schema:check` gestiscono le tabelle delle entità: vedi [Migrazioni](migrations.md). Sono separati dalle migrazioni di Laravel, `php artisan migrate`, e conservano i loro file in `database/eyrie` per impostazione predefinita.

Il service provider registra anche `Eyrie\Schema\Migrations` come singleton, costruito a partire dalla configurazione: risolvilo per eseguire le migrazioni da PHP, con `app(Eyrie\Schema\Migrations::class)->run()`.

## Documenti di MongoDB

Il [mapper di documenti](documents.md), ancora sperimentale, ha la sua connessione. Il suo URL nomina il database:

```bash
# .env
EYRIE_DOCUMENTS_URL="mongodb://user:password@mongodb:27017/shop?replicaSet=rs0"
```

Inietta `Eyrie\Document\DocumentStore` dove ti serve: un singleton, come `Database`.

- Il driver `eyrie` di `config/auth.php` e le regole `Unique` ed `Exists` leggono l'attributo della classe, `#[Entity]` o `#[Document]`, per scegliere il database. Il loro `db:` accetta un `DocumentStore`, come quello di un tenant.
- `eyrie:warm` include le query sui documenti.
- `eyrie:indexes:check` e `eyrie:indexes:create` sostituiscono le migrazioni: vedi [Indici](documents.md#indici).

L'utente e la password dell'URL sono quelli del database che nomina. Quando sono definiti in `admin`, come nell'immagine Docker di MongoDB, aggiungi `authSource=admin` alle sue opzioni.
