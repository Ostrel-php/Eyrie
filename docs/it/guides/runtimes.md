---
title: Cache e runtime
description: Come Eyrie mette in cache le sue query su php-fpm e FrankenPHP, inclusa la modalità worker.
source_blob: 3c23b3a0831a
---

Eyrie funziona su php-fpm dietro nginx, su [FrankenPHP][frankenphp] in modalità classica e su FrankenPHP in modalità worker. Ogni runtime è stato verificato con PHP 8.4, 8.5 e 8.6.

## Come viene messa in cache una query

Tradurre una closure significa leggere e analizzare il suo file sorgente: qualche millisecondo, una sola volta per closure. Il risultato viene conservato su due livelli:

| Livello | Durata | Usato da |
|---|---|---|
| Memoria | Il processo | Modalità worker, dopo la prima richiesta |
| File PHP nella directory di cache | Finché la cache non viene svuotata | php-fpm e FrankenPHP in modalità classica, condivisi da tutti i processi tramite opcache |

Una closure è identificata dalla sua posizione nel codice sorgente, quindi nulla viene analizzato di nuovo una volta che la cache è calda. Costruire una query con quattro closure richiede allora circa 5 µs dalla memoria e 15 µs dalla cache su file.

## Riscaldare la cache

La prima richiesta che usa una closure paga la sua traduzione. Per pagarla invece al deploy, traduci in cache tutte le query dell'applicazione:

```php
use Eyrie\Database;

$result = $db->warm([__DIR__.'/src']);   // ['compiled' => 42, 'errors' => []]
```

Il bundle Symfony lo fa durante `cache:warmup`, e il service provider Laravel durante `php artisan optimize`. Il riscaldamento trova le closure scritte direttamente in una query (`->where(fn(User $u) => ...)`) il cui parametro è tipizzato con un'entità. Una closure prima memorizzata in una variabile viene tradotta alla sua prima esecuzione.

Le closure che non possono essere tradotte vengono segnalate con il loro file e la loro riga: esegui `bin/console eyrie:lint` o `php artisan eyrie:warm` in CI per trovarle prima della produzione. Il [riferimento della configurazione](configuration.md#comandi) fa corrispondere questi comandi per ogni integrazione.

### Senza framework

A ogni deploy, svuota la directory di cache, poi riscaldala. Un piccolo script fa entrambe le cose, e termina con un codice diverso da zero quando una query non può essere tradotta, il che interrompe il deploy:

```php
<?php
// bin/warm.php
use Eyrie\Database;

require dirname(__DIR__).'/vendor/autoload.php';

$cacheDir = dirname(__DIR__).'/var/eyrie';

// the translated closures of the previous version
array_map(unlink(...), glob($cacheDir.'/*.php') ?: []);

// the closure is not called: warming up does not need the database
$db = new Database(static fn (): \PDO => throw new \LogicException('Not needed to warm up'), $cacheDir, autoReload: false, driver: 'pgsql');

$result = $db->warm([dirname(__DIR__).'/src']);
foreach ($result['errors'] as $error) {
    fwrite(\STDERR, $error."\n");
}
echo $result['compiled']." query closure(s) translated\n";

exit([] === $result['errors'] ? 0 : 1);
```

```bash
php bin/warm.php
```

Fornisci lo stesso `driver` dell'applicazione: l'SQL scritto nella cache dipende da esso. Esegui lo script con l'utente che esegue PHP, o rendi la directory di cache scrivibile da esso.

## Sviluppo e produzione

Per impostazione predefinita, Eyrie controlla la data di modifica del file sorgente e traduce di nuovo una closure quando il suo file cambia. In produzione, disattiva questo controllo e svuota la directory di cache a ogni deploy:

```php
$db = new Database($pdo, $cacheDirectory, autoReload: false);
```

Con `autoReload: false`, una closure il cui file è cambiato mantiene la sua traduzione precedente finché la cache non viene svuotata. Il bundle Symfony segue `kernel.debug`, e il service provider Laravel `APP_DEBUG`.

## Connessioni persistenti

Su php-fpm, ogni richiesta apre la propria connessione a PostgreSQL: circa 5 ms, spesso più delle query della pagina. Una connessione persistente viene mantenuta dal processo php-fpm per le sue richieste successive:

```yaml
# config/packages/eyrie.yaml
eyrie:
    persistent: true
```

In Laravel, imposta `EYRIE_PERSISTENT=true`. Senza framework, fornisci `[\PDO::ATTR_PERSISTENT => true]` all'oggetto `PDO` creato nella closure ricevuta da `Database`:

```php
$db = new Database(
    static fn (): \PDO => \PDO::connect('pgsql:host=db;dbname=app', 'app', 'secret', [\PDO::ATTR_PERSISTENT => true]),
    $cacheDirectory,
    autoReload: false,
);
```

Una connessione persistente può ancora contenere lo stato della richiesta precedente. Eyrie la prepara ogni volta che la sua closure restituisce una connessione, il che avviene alla prima istruzione di ogni oggetto `Database`, quindi una volta per richiesta su php-fpm:

- **PostgreSQL:** `DISCARD ALL`, quando la connessione è persistente. Elimina le tabelle temporanee, le istruzioni preparate, le impostazioni di sessione e gli advisory lock della richiesta precedente.
- **MySQL e MariaDB:** le impostazioni di sessione di Eyrie vengono reimpostate (modalità SQL, fuso orario UTC, collation). Le tabelle temporanee e le variabili utente della richiesta precedente vengono conservate.
- **SQLite:** le chiavi esterne vengono attivate, e le funzioni PHP di Eyrie vengono registrate.

Se la preparazione della connessione fallisce con una `\PDOException`, come con una connessione persistente chiusa dal server, Eyrie chiama la closure ancora una volta e prepara la nuova connessione. Una connessione fornita come oggetto `PDO`, invece che come closure, viene preparata una sola volta nel costruttore, senza `DISCARD ALL`.

PostgreSQL mantiene allora una connessione per ogni processo php-fpm: il suo `max_connections` deve essere superiore al loro numero. La modalità worker mantiene comunque la sua connessione.

## Modalità worker

In modalità worker, crea l'oggetto `Database` una sola volta, prima del ciclo delle richieste:

```php
use Eyrie\Database;

// pgsql by default: add driver: 'mysql', 'mariadb' or 'sqlite' for the other databases. A closure that opens a connection
// of another driver throws Eyrie\Exception\LogicException at the first statement.
$db = new Database(static fn() => new \PDO($dsn, $user, $password), $cacheDirectory, autoReload: false);

while (frankenphp_handle_request(static fn() => handle($db))) {
    gc_collect_cycles();
}
```

Eyrie non conserva nulla di legato a una richiesta: la sua cache in memoria contiene solo closure tradotte, e il loro numero è limitato dal tuo codice sorgente, quindi la memoria resta stabile da una richiesta all'altra.

Eyrie apre la connessione per la prima istruzione: creare l'oggetto `Database` non richiede il database.

Il database può chiudere la connessione di un worker: un riavvio, un timeout, un proxy. Con una closure che crea la connessione, come sopra, Eyrie la verifica prima di un'istruzione che segue un secondo di inattività o un errore, e la riapre quando è persa. Nessuna istruzione viene eseguita due volte, e una transazione non prosegue mai su un'altra connessione: l'istruzione che perde la connessione lancia la sua `PDOException`. Un oggetto `PDO` fornito al posto della closure non viene mai sostituito.

Nel dettaglio, prima di un'istruzione eseguita al di fuori di una transazione aperta da Eyrie, la connessione viene verificata con `SELECT 1` quando l'istruzione precedente è fallita, o quando nessuna istruzione è stata eseguita per più di un secondo e nessuna transazione è aperta sulla connessione. Se la verifica fallisce, la closure viene chiamata di nuovo e la nuova connessione viene preparata come descritto in [Connessioni persistenti](#connessioni-persistenti). All'interno di `$db->transaction()`, la connessione non viene mai verificata né sostituita.

Il bundle Symfony e il service provider Laravel forniscono una closure di questo tipo. Apri le tue transazioni con `$db->transaction()`, non sull'oggetto `PDO`, in modo che Eyrie ne sia a conoscenza.

[frankenphp]: https://frankenphp.dev/
