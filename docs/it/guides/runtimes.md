---
title: Cache e runtime
description: Come Eyrie mette in cache le sue query su php-fpm e FrankenPHP, inclusa la modalità worker.
source_blob: 207aad9cc7ed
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
$result = $db->warm([__DIR__.'/src']);   // ['compiled' => 42, 'errors' => []]
```

Il bundle Symfony lo fa durante `cache:warmup`, e il service provider Laravel durante `php artisan optimize`. Il riscaldamento trova le closure scritte direttamente in una query (`->where(fn(User $u) => ...)`) il cui parametro è tipizzato con un'entità. Una closure prima memorizzata in una variabile viene tradotta alla sua prima esecuzione.

Le closure che non possono essere tradotte vengono segnalate con il loro file e la loro riga: esegui `bin/console eyrie:lint` o `php artisan eyrie:warm` in CI per trovarle prima della produzione.

## Sviluppo e produzione

Per impostazione predefinita, Eyrie controlla la data di modifica del file sorgente e traduce di nuovo una closure quando il suo file cambia. In produzione, disattiva questo controllo e svuota la directory di cache a ogni deploy:

```php
$db = new Database($pdo, $cacheDirectory, autoReload: false);
```

## Connessioni persistenti

Su php-fpm, ogni richiesta apre la propria connessione a PostgreSQL: circa 5 ms, spesso più delle query della pagina. Una connessione persistente viene mantenuta dal processo php-fpm per le richieste successive:

```yaml
# config/packages/eyrie.yaml
eyrie:
    persistent: true
```

In Laravel, imposta `EYRIE_PERSISTENT=true`. Senza framework, passa `[\PDO::ATTR_PERSISTENT => true]` all'oggetto `PDO` creato nella closure ricevuta da `Database`. Eyrie reimposta la connessione all'inizio di ogni richiesta, e la riapre se è andata persa.

PostgreSQL mantiene allora una connessione per ogni processo php-fpm: il suo `max_connections` deve essere superiore al loro numero. La modalità worker conserva comunque la sua connessione.

## Modalità worker

In modalità worker, crea l'oggetto `Database` una sola volta, prima del ciclo delle richieste:

```php
$db = new Database(static fn() => new \PDO($dsn, $user, $password), $cacheDirectory);

while (frankenphp_handle_request(static fn() => handle($db))) {
    gc_collect_cycles();
}
```

Eyrie non conserva nulla legato a una richiesta: la sua cache in memoria contiene solo closure tradotte, e il loro numero è limitato dal tuo codice sorgente, quindi la memoria resta stabile da una richiesta all'altra.

Eyrie apre la connessione alla prima istruzione: creare l'oggetto `Database` non richiede il database.

Il database può chiudere la connessione di un worker: un riavvio, un timeout, un proxy. Con una closure che crea la connessione, come sopra, Eyrie la verifica prima di un'istruzione che segue un secondo di inattività o un errore, e la riapre se è andata persa. Nessuna istruzione viene eseguita due volte, e una transazione non continua mai su un'altra connessione: l'istruzione che perde la connessione lancia la sua `PDOException`. Un oggetto `PDO` passato al posto della closure non viene mai sostituito.

Il bundle Symfony e il service provider Laravel forniscono una closure di questo tipo. Apri le transazioni con `$db->transaction()`, e non sull'oggetto `PDO`, in modo che Eyrie ne sia a conoscenza.

[frankenphp]: https://frankenphp.dev/
