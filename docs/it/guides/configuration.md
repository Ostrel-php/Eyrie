---
title: Riferimento della configurazione
description: "Ogni impostazione di Eyrie in un unico posto: i costruttori di Database e Migrations, le chiavi di Symfony e Laravel, gli URL di connessione e i comandi."
source_blob: f5c02a75bc5f
---

Questa pagina elenca ogni impostazione di Eyrie, con il suo tipo e il suo valore predefinito, per i tre modi di usarlo: PHP puro, il bundle Symfony e il service provider Laravel. Le guide spiegano quando modificarle: [Symfony](symfony.md), [Laravel](laravel.md), [Migrazioni](migrations.md), [Cache e runtime](runtimes.md).

## L'oggetto Database

`new Database()` incapsula una connessione. Il bundle e il service provider lo creano per te a partire dalla loro configurazione.

```php
use Eyrie\Database;

$db = new Database(
    pdo: static fn (): \PDO => \PDO::connect('pgsql:host=localhost;dbname=app', 'app', 'secret'),
    cacheDir: __DIR__.'/var/eyrie',
    autoReload: false,
    logger: null,
    driver: 'pgsql',
);
```

| Parametro | Tipo | Predefinito | Descrizione |
|---|---|---|---|
| `pdo` | `\PDO` o `\Closure(): \PDO` | obbligatorio | La connessione, o una closure che la apre. La closure viene chiamata per la prima istruzione, e di nuovo quando un worker trova la connessione persa: vedi [Cache e runtime](runtimes.md#modalità-worker). Un oggetto `\PDO` non viene mai sostituito. |
| `cacheDir` | `string` | obbligatorio | Directory delle closure tradotte, creata se manca: un file PHP per ogni closure, letto da opcache. Svuotala a ogni deploy. |
| `autoReload` | `bool` | `true` | Traduce di nuovo una closure quando il suo file sorgente cambia. Usa `true` in sviluppo e `false` in produzione. |
| `logger` | `?QueryLogger` | `null` | Riceve ogni istruzione riuscita, con i suoi parametri e la sua durata: vedi [QueryLogger](../api/extension.md#querylogger). |
| `driver` | `?string` | `null` | `pgsql`, `mysql`, `mariadb` o `sqlite`. Necessario con una closure, che senza di esso viene letta come `pgsql`. Con un oggetto `\PDO`, il driver viene letto dalla connessione: omettilo. |

Il driver determina il dialetto SQL prima che la connessione venga aperta. Due errori lanciano un'eccezione:

- Un `driver` diverso da quello di un oggetto `\PDO` lancia `Eyrie\Exception\InvalidArgumentException` nel costruttore.
- Una closure che apre una connessione di un driver diverso da quello dichiarato (per esempio una connessione MySQL senza `driver: 'mysql'`) lancia `Eyrie\Exception\LogicException` quando la prima istruzione la apre.

Creare un `Database` con una closure non invia nulla al database: la connessione viene aperta dalla prima istruzione. Vedi il [riferimento dell'API](../api/database.md#constructor).

## L'oggetto Migrations

`new Migrations()` descrive dove si trovano le entità e le migrazioni. Il bundle e il service provider lo costruiscono a partire dalle chiavi delle sezioni seguenti; senza framework, lo restituisce il file `eyrie.php` (vedi [Migrazioni](migrations.md#senza-framework)).

| Parametro | Tipo | Predefinito | Chiave Symfony | Chiave Laravel |
|---|---|---|---|---|
| `db` | `Database` | obbligatorio | (il servizio `Database`) | (il singleton `Database`) |
| `directory` | `string` | obbligatorio | `migrations` | `migrations` |
| `paths` | `list<string>` | obbligatorio | `paths` | `paths` |
| `ignoredTables` | `list<string>` | `[]` | `ignored_tables` | `ignored_tables` |
| `ignoredColumns` | `list<string>` | `[]` | `ignored_columns` | `ignored_columns` |
| `functions` | `?string` | `null` | `functions` | `functions` |
| `ignoredFunctions` | `list<string>` | `[]` | `ignored_functions` | `ignored_functions` |

- **`directory`:** dove vengono scritte e lette le migrazioni `.sql`. Viene creata se manca.
- **`paths`:** i file o le directory che contengono le entità. Le migrazioni e la verifica dello schema conoscono solo le entità trovate lì: un'entità al di fuori di questi percorsi è invisibile per loro, e la sua tabella non viene mai creata.
- **`ignoredTables`:** tabelle che non vengono mai confrontate, anche quando un'entità le usa. Nomi, o pattern con `*`, come `messenger_*`.
- **`ignoredColumns`:** colonne che non vengono mai confrontate, scritte `table.column`, o un pattern come `*.legacy_*`. Un valore senza punto lancia `Eyrie\Exception\InvalidArgumentException`.
- **`functions`:** la directory delle funzioni e delle procedure del database, una per ogni file `.sql`: vedi [Funzioni e trigger](database.md).
- **`ignoredFunctions`:** funzioni e trigger la cui rimozione non viene mai proposta. Nomi o pattern.

Vedi il [riferimento dell'API](../api/migrations.md#constructor).

## Bundle Symfony

Le chiavi di `config/packages/eyrie.yaml`. `bin/console config:dump-reference eyrie` stampa lo stesso riferimento a partire dalla versione installata.

| Chiave | Tipo | Predefinito | Descrizione |
|---|---|---|---|
| `url` | `string` | `'%env(resolve:DATABASE_URL)%'` | URL di connessione: vedi [URL di connessione](#url-di-connessione). Non può essere vuoto. |
| `persistent` | `bool` | `false` | Mantiene la connessione di un processo php-fpm per le sue richieste successive: vedi [Connessioni persistenti](runtimes.md#connessioni-persistenti). |
| `request_database` | `string` | `Eyrie\Database` | Il servizio che fornisce il database di una richiesta agli argomenti dei controller e a `#[UniqueEntity]`: un `Eyrie\Database` con `shared: false`. Vedi [Il database di una richiesta](symfony.md#il-database-di-una-richiesta). |
| `documents` | `?string` | `null` | URL di MongoDB, che nomina il database, per il [mapper di documenti](documents.md). Senza, non c'è il servizio `DocumentStore`. |
| `request_documents` | `string` | `Eyrie\Document\DocumentStore` | Lo stesso di `request_database`, per i documenti. |
| `paths` | `list<string>` | `['%kernel.project_dir%/src']` | Dove si trovano le entità, per le migrazioni e la verifica dello schema, e dove il riscaldamento della cache e `eyrie:lint` cercano le query. |
| `migrations` | `string` | `'%kernel.project_dir%/migrations'` | Directory delle migrazioni SQL. Non può essere vuota. |
| `ignored_tables` | `list<string>` | `[]` | Vedi `ignoredTables` sopra. |
| `ignored_columns` | `list<string>` | `[]` | Vedi `ignoredColumns` sopra. |
| `functions` | `string` | `'%kernel.project_dir%/database'` | Vedi `functions` sopra. |
| `ignored_functions` | `list<string>` | `[]` | Vedi `ignoredFunctions` sopra. |

Alcune impostazioni non sono chiavi: seguono `kernel.debug`.

| Impostazione | Con `kernel.debug: true` | Con `kernel.debug: false` |
|---|---|---|
| `autoReload` | `true` | `false` |
| `logger` | il logger del pannello del profiler | nessuno |
| `cacheDir` | `%kernel.cache_dir%/eyrie` | `%kernel.cache_dir%/eyrie` |

Il bundle non ha alcuna chiave per un tuo `QueryLogger`.

## Service provider Laravel

Le chiavi di `config/eyrie.php`, pubblicato con `php artisan vendor:publish --tag=eyrie-config`.

| Chiave | Tipo | Predefinito | Variabile d'ambiente | Descrizione |
|---|---|---|---|---|
| `url` | `?string` | `env('EYRIE_DATABASE_URL')` | `EYRIE_DATABASE_URL` | URL di connessione: vedi [URL di connessione](#url-di-connessione). Quando è vuoto, viene usata la connessione qui sotto. |
| `connection` | `?string` | `env('EYRIE_CONNECTION')` | `EYRIE_CONNECTION` | Nome di una connessione di `config/database.php`. Quando è vuoto, viene usata la connessione predefinita (`database.default`). |
| `persistent` | `bool` | `env('EYRIE_PERSISTENT', false)` | `EYRIE_PERSISTENT` | Mantiene la connessione di un processo php-fpm per le sue richieste successive. `EYRIE_PERSISTENT=true` la attiva: Laravel legge `true` e `false` in un file `.env` come booleani. |
| `documents` | `?string` | `env('EYRIE_DOCUMENTS_URL')` | `EYRIE_DOCUMENTS_URL` | URL di MongoDB, che nomina il database, per il [mapper di documenti](documents.md). |
| `paths` | `list<string>` | `[app_path()]` | | Dove si trovano le entità, per le migrazioni e la verifica dello schema, e dove `eyrie:warm` cerca le query. |
| `cache_path` | `string` | `storage_path('framework/cache/eyrie')` | | La `cacheDir` del `Database`. |
| `migrations` | `string` | `database_path('eyrie')` | | Directory delle migrazioni SQL. |
| `ignored_tables` | `list<string>` | `[]` | | Vedi `ignoredTables` sopra. |
| `ignored_columns` | `list<string>` | `[]` | | Vedi `ignoredColumns` sopra. |
| `functions` | `?string` | `database_path('functions')` | | Vedi `functions` sopra. |
| `ignored_functions` | `list<string>` | `[]` | | Vedi `ignoredFunctions` sopra. |

`autoReload` segue `app.debug` (`APP_DEBUG`). Il service provider non imposta alcun logger.

La connessione viene scelta in quest'ordine:

1. `eyrie.url`, quando non è vuoto.
2. Altrimenti, la connessione indicata da `eyrie.connection`, o la connessione predefinita. Se questa connessione ha un `url` non vuoto, viene usato l'URL.
3. Altrimenti, i suoi `driver`, `host`, `port`, `database`, `username` e `password`. Il driver deve essere `pgsql`, `mysql`, `mariadb` o `sqlite`; un altro lancia `Eyrie\Exception\InvalidArgumentException` quando la connessione viene aperta. Le altre chiavi della connessione, come `charset`, `sslmode` o `options`, non vengono lette.

## URL di connessione

L'`url` di Symfony, l'`url` di Laravel e `Eyrie\Bridge\ConnectionFactory::fromUrl()` accettano questi URL:

| Database | URL | Note |
|---|---|---|
| PostgreSQL | `postgresql://user:password@host:5432/database` | Funzionano anche gli schemi `postgres://` e `pgsql://`. La porta predefinita è 5432. |
| MySQL | `mysql://user:password@host:3306/database` | La porta predefinita è 3306. |
| MariaDB | `mariadb://user:password@host:3306/database` | Oppure un URL `mysql://` la cui query string ha un `serverVersion` che contiene `mariadb`, come `?serverVersion=11.8.10-MariaDB`, così come lo scrive Doctrine. |
| SQLite, file relativo | `sqlite:///var/app.db` | Tre barre: il percorso `var/app.db` è relativo alla directory di lavoro corrente del processo. |
| SQLite, file assoluto | `sqlite:////srv/app/var/app.db` | Quattro barre: il percorso è `/srv/app/var/app.db`. In Symfony, anche `sqlite:///%kernel.project_dir%/var/app.db` fornisce un percorso assoluto: il valore predefinito `%env(resolve:DATABASE_URL)%` sostituisce il parametro, che inizia con una barra. |
| SQLite, in memoria | `sqlite:///:memory:` | Il database termina con la sua connessione. |

- **L'host** è `localhost` quando l'URL non ne ha.
- **L'utente e la password** sono codificati per URL: scrivi `%40` per `@`, `%2F` per `/`, `%3A` per `:`.
- **La query string viene ignorata.** Il suo unico uso è il rilevamento di MariaDB tramite `serverVersion`. Opzioni come `?sslmode=require`, `?charset=utf8` o `?serverVersion=16` non hanno alcun effetto. Un `DATABASE_URL` scritto per Doctrine viene accettato così com'è, ma le sue opzioni non vengono applicate.
- **Un altro schema** lancia `Eyrie\Exception\InvalidArgumentException` quando la connessione viene aperta. Una connessione fallita lancia `\PDOException`.

## Opzioni PDO impostate dalle integrazioni

`ConnectionFactory`, usata dal bundle e dal service provider, apre la connessione con queste impostazioni. Senza framework, impostale tu quando sono rilevanti (vedi [MySQL e MariaDB](mysql.md)).

| Impostazione | Database | Perché |
|---|---|---|
| `\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION` | tutti | PDO lancia `\PDOException` in caso di errore. PHP 8 lo fa già per impostazione predefinita. |
| `\PDO::ATTR_PERSISTENT` | tutti | Il valore di `persistent`. |
| `charset=utf8mb4` nel DSN | MySQL, MariaDB | Eyrie rifiuta una connessione con un altro set di caratteri. |
| `\Pdo\Mysql::ATTR_FOUND_ROWS => true` | MySQL, MariaDB | `update()` conta le righe trovate, come fanno gli altri database, e non solo le righe i cui valori cambiano. |
| `\Pdo\Mysql::ATTR_MULTI_STATEMENTS => false` | MySQL, MariaDB | Con più istruzioni in un solo testo, PDO segnalerebbe solo gli errori della prima. |

Vedi il [riferimento dell'API](../api/bridges.md#connectionfactory).

## Comandi

Gli stessi compiti hanno nomi diversi in ogni integrazione. Senza framework, `vendor/bin/eyrie` fornisce solo i comandi delle migrazioni e degli indici, e richiede `symfony/console`.

| Compito | Symfony | Laravel | Senza framework |
|---|---|---|---|
| Generare una migrazione | `bin/console eyrie:migrations:generate [name]` | `php artisan eyrie:migrations:generate [name]` | `vendor/bin/eyrie migrations:generate [name]` |
| Eseguire le migrazioni in sospeso | `bin/console eyrie:migrations:run` | `php artisan eyrie:migrations:run` | `vendor/bin/eyrie migrations:run` |
| Elencare le migrazioni e il loro stato | `bin/console eyrie:migrations:status` | `php artisan eyrie:migrations:status` | `vendor/bin/eyrie migrations:status` |
| Verificare il database rispetto alle entità | `bin/console eyrie:schema:check` | `php artisan eyrie:schema:check` | `vendor/bin/eyrie schema:check` |
| Verificare gli indici dei [documenti](documents.md#indici) | `bin/console eyrie:indexes:check` | `php artisan eyrie:indexes:check` | `vendor/bin/eyrie indexes:check` |
| Creare gli indici mancanti | `bin/console eyrie:indexes:create` | `php artisan eyrie:indexes:create` | `vendor/bin/eyrie indexes:create` |
| Verificare che ogni query possa essere tradotta | `bin/console eyrie:lint` | `php artisan eyrie:warm` | `$db->warm()` in uno script: vedi [Cache e runtime](runtimes.md#senza-framework) |
| Tradurre le query nella cache | `bin/console cache:warmup` (eseguito anche da `cache:clear`) | `php artisan eyrie:warm` (eseguito anche da `php artisan optimize`) | `$db->warm()` in uno script |
| Svuotare le query tradotte | `bin/console cache:clear` | `php artisan eyrie:clear` (eseguito anche da `php artisan optimize:clear`) | eliminare i file della directory di cache |

- `eyrie:migrations:generate` e `eyrie:schema:check` accettano l'opzione `--detect-removed-entities`: vedi [Migrazioni](migrations.md#rimuovere-o-rinominare-unentità).
- `eyrie:lint` si limita a verificare: non scrive nulla nella cache. `php artisan eyrie:warm` verifica e scrive. Entrambi terminano con un codice diverso da zero quando una query non può essere tradotta.
- `cache:warmup` in Symfony salta le query che non possono essere tradotte senza fallire: esegui `eyrie:lint` in CI per trovarle.
