---
title: Errori e risoluzione dei problemi
description: Ogni eccezione che Eyrie lancia, quando viene lanciata e cosa fare, e le soluzioni ai problemi frequenti.
source_blob: 6bbf9acca551
---

Eyrie fallisce presto e in modo evidente: una closure che non può essere tradotta, un mapping errato o un uso scorretto lancia un'eccezione con un messaggio che nomina la classe, la proprietà o la riga responsabile. Nulla viene valutato di nascosto in PHP al suo posto, e nulla viene caricato a tua insaputa.

Questa pagina elenca le eccezioni, poi i problemi frequenti con la loro causa e la loro soluzione. Il [riferimento dell'API delle eccezioni](../api/exceptions.md) fornisce le loro dichiarazioni.

## Catturare gli errori di Eyrie

Ogni eccezione di Eyrie implementa l'interfaccia `Eyrie\Exception\EyrieException`, ed estende un'eccezione di PHP (`\LogicException`, `\InvalidArgumentException`, `\RuntimeException` o `\PDOException`). Ciascuna può essere catturata tramite la propria classe, tramite la classe di PHP che estende, o tutte insieme:

```php
use Eyrie\Exception\EyrieException;
use Eyrie\Exception\StaleEntityException;

try {
    $db->update($profile);
} catch (StaleEntityException $e) {
    // one case
} catch (EyrieException $e) {
    // any other exception of Eyrie
} catch (\PDOException $e) {
    // an error of the database, such as a duplicate key
}
```

Gli errori del database stesso non vengono incapsulati: sono la `\PDOException` di PDO (vedi [Errori del database](#errori-del-database)), e la `MongoDB\Driver\Exception\Exception` dell'estensione per i [documenti](documents.md). Anche due eccezioni di Eyrie estendono `\PDOException`, `LockNotAvailableException` e `TransactionCancelledException`: metti il loro `catch` prima di quello di `\PDOException`.

## Classi di eccezione

Tutte le classi si trovano nel namespace `Eyrie\Exception`.

| Eccezione | Estende | Lanciata quando | Cosa fare |
|---|---|---|---|
| `UntranslatableExpression` | `\LogicException` | Una closure di query non può essere tradotta in SQL, o per MongoDB: quando la query viene eseguita per la prima volta, da `toSql()` o `toCommand()`, o da `warm()`. Il messaggio fornisce l'espressione, il suo file e la sua riga. | Riscrivi l'espressione con ciò che [la traduzione supporta](translation.md). La [regola PHPStan e `eyrie:lint`](code-tools.md#phpstan) la segnalano prima che il codice venga eseguito. |
| `MappingException` | `\LogicException` | Gli attributi o i tipi di un'entità non sono validi, come una chiave primaria mancante, un tipo di proprietà che non può essere salvato, un `#[Version]` che non è un `int`, due proprietà su una colonna. Lanciata quando l'entità viene usata per la prima volta. Lanciata anche quando una colonna contiene un valore che non può essere letto nella sua proprietà (non JSON, un oggetto valore incompleto). | Correggi l'entità: il messaggio nomina la classe e la proprietà. Vedi [Tipi delle proprietà](types.md) e [Relazioni](relations.md). |
| `StaleEntityException` | `\RuntimeException` | `update()`, `delete()`, `softDelete()`, `restore()` o `Tracker::save()` non ha trovato alcuna riga per un'entità con un `#[Version]` (modificata o eliminata da quando è stata caricata), o per un'entità con un `#[Tenant]` (riga di un altro tenant, o mancante). La sua proprietà pubblica `$entity` è l'entità rifiutata. | Ricarica l'entità, poi applica di nuovo la modifica, o mostra il conflitto. Vedi [Rilevare le modifiche concorrenti](writes.md#rilevare-le-modifiche-concorrenti). |
| `LockNotAvailableException` | `\PDOException` | Una query con `forUpdate(noWait: true)` o `forShare(noWait: true)` ha incontrato righe bloccate da un'altra transazione. | Riprova più tardi, o comunica all'utente che le righe sono in corso di modifica. Vedi [Bloccare le righe](queries.md#bloccare-le-righe). |
| `TransactionCancelledException` | `\PDOException` | MySQL o MariaDB ha annullato l'intera transazione dopo un deadlock: lanciata dall'istruzione che lo ha subito, con lo SQLSTATE `40001`, e da ogni istruzione inviata dopo di essa nella stessa transazione. | Esegui di nuovo l'intera transazione dal suo inizio. Vedi [Deadlock](writes.md#deadlock-su-mysql-e-mariadb). |
| `WriteConflictException` | `\RuntimeException` | Su [MongoDB](documents.md#transazioni), un'altra transazione ha modificato lo stesso documento: l'intera transazione viene annullata. | Esegui di nuovo l'intera transazione dall'inizio, con i documenti ricaricati. |
| `InvalidCursorException` | `\InvalidArgumentException` | Il cursore fornito a `Query::page()` è malformato, o è stato costruito per una query con un altro ordinamento: `The cursor is invalid, or was built for another sort.` | Il cursore proviene di solito da un URL: rispondi con un HTTP 400, o ricomincia dalla prima pagina. |
| `MigrationException` | `\RuntimeException` | Una migrazione non può essere generata o eseguita: una migrazione modificata dopo essere stata eseguita, una migrazione non ancora eseguita durante il confronto, un'istruzione fallita, una migrazione con soli commenti, nessuna entità trovata. | Leggi il messaggio: nomina la migrazione e la soluzione. Vedi [Migrazioni](migrations.md). |
| `LogicException` | `\LogicException` | Un uso scorretto di Eyrie, da correggere nel codice: una query senza il suo tenant, `forUpdate()` fuori da una transazione, la lettura di un riferimento, una relazione sconosciuta, l'`include()` di una relazione che non può essere nulla la cui riga appartiene a un altro tenant, una query dentro una closure su un'altra copia del database, `upsert()` su un'entità con `#[Version]`, una funzionalità che il database non ha. | Correggi il codice: il messaggio dice che cosa ci si aspetta. |
| `InvalidArgumentException` | `\InvalidArgumentException` | Un valore che Eyrie non accetta: un driver non supportato, un parametro di SQL grezzo che non è uno scalare, entità di classi diverse in un solo `upsert()`, una destinazione della classe sbagliata in `link()`, un nome di procedura non valido, una dimensione di pagina inferiore a 1. | Correggi il valore fornito: il messaggio lo nomina. |
| `RuntimeException` | `\RuntimeException` | Un errore dell'ambiente, come una directory di cache in cui non si può scrivere. | Correggi l'ambiente, come i permessi della directory di cache. |

## Errori del database

Eyrie non verifica ciò che verifica il database. Un vincolo violato lancia la `\PDOException` di PDO, con lo SQLSTATE in `getCode()` e il messaggio del database:

| Problema | PostgreSQL | MySQL, MariaDB | SQLite |
|---|---|---|---|
| Chiave primaria o valore univoco duplicato | `23505` | `23000` | `23000` |
| Chiave esterna che non fa riferimento ad alcuna riga, o riga ancora referenziata | `23503` | `23000` | `23000` |
| `null` in una colonna `NOT NULL` | `23502` | `23000` | `23000` |

Questi valori SQLSTATE sono definiti da ogni database ([PostgreSQL][pg-errors], [MySQL][mysql-errors]). Su MySQL, MariaDB e SQLite, `$e->errorInfo[1]` contiene il numero di errore preciso del driver.

```php
try {
    $db->insert(new User('ada@example.com'));
} catch (\PDOException $e) {
    if ('23505' === $e->getCode()) {   // PostgreSQL
        // the email is taken
    } else {
        throw $e;
    }
}
```

Per evitare l'errore invece di catturarlo, [`insertMissing()`](writes.md#inserire-o-aggiornare-tramite-una-chiave-univoca) lascia invariate le righe esistenti.

## Risoluzione dei problemi

### "Typed property ... must not be accessed before initialization"

```
Error: Typed property App\Entity\Order::$user must not be accessed before initialization
```

Questo `\Error` proviene da PHP, non da Eyrie. Alla proprietà non è mai stato dato un valore. Tre cause sono frequenti:

- **Una relazione che non è stata caricata.** Eyrie non carica mai una relazione di sua iniziativa: aggiungila alla query con `include(fn(Order $o) => $o->user)`. Vedi [Caricare le relazioni](relations.md#caricare-le-relazioni).
- **Una chiave primaria letta prima dell'inserimento.** Un id generato riceve il suo valore da `insert()`.
- **Una colonna riempita dal database.** Una proprietà lasciata non inizializzata all'inserimento riceve il valore predefinito della sua colonna nella riga, ma resta non inizializzata nell'oggetto. Dalle un valore in PHP, marcala `#[Generated]` per rileggerla, o ricarica l'entità.

### "lambdas have the same signature on lines ..."

```
2 lambdas have the same signature on lines 42-42 of src/Repository/OrderQueries.php: put them on separate lines
```

PHP fornisce solo la riga di una closure, non la sua colonna. Quando due query su una riga hanno closure con lo stesso operatore, gli stessi parametri e le stesse variabili, Eyrie non può sapere quale viene eseguita. Metti ogni chiamata della query su una riga propria, o lascia che lo faccia la [regola PHP-CS-Fixer o Rector](code-tools.md#php-cs-fixer).

### "has a #[Tenant]: choose it with forTenant()"

```
App\Entity\Invoice has a #[Tenant]: choose it with forTenant(), or read every tenant with allTenants()
```

Una `Eyrie\Exception\LogicException`. L'entità ha un `#[Tenant]`, e al database non è stato detto quale tenant leggere o scrivere. Usa la copia restituita da `$db->forTenant($customer)`, o `$db->allTenants()` per l'amministrazione e i comandi. Vedi [Tenant](soft-delete-and-tenants.md#tenant).

### "forUpdate() needs a transaction"

```
forUpdate() needs a transaction: the rows would be unlocked at once
```

Una `Eyrie\Exception\LogicException`, anche per `forShare()`. Un lock dura fino alla fine della transazione: al di fuori di una transazione, terminerebbe con l'istruzione. Esegui la query, e le scritture che si basano sul lock, all'interno di [`$db->transaction()`](writes.md#transazioni).

### "This ... is a reference"

```
This App\Entity\Customer is a reference: only its primary key is known, load it to read the rest
```

Una `Eyrie\Exception\LogicException`. L'oggetto proviene da [`$db->reference()`](writes.md#fare-riferimento-a-unentità-senza-caricarla), che conosce solo la chiave primaria. Carica l'entità con una query quando ti servono le sue altre proprietà.

### "has no primary key value: insert it first"

```
App\Entity\User has no primary key value: insert it first
```

Una `Eyrie\Exception\LogicException`. L'entità è stata fornita a `update()`, `delete()` o come relazione prima di essere inserita. Inseriscila prima, o nella stessa chiamata `insert()` delle entità che vi fanno riferimento.

### Una chiave esterna è diventata NULL dopo update()

Non viene lanciato alcun errore. L'entità è stata letta con `include()` da un database con un [filtro](queries.md#filtri-per-ogni-query) o un [tenant](soft-delete-and-tenants.md#tenant) che nasconde l'entità correlata, quindi la sua proprietà è `null`. Poi ne è stata aggiornata una **copia**: un `clone`, o un'entità ripresa da una sessione, una cache o una coda. Eyrie protegge solo la chiave esterna dell'oggetto restituito dalla query.

Scrivi la copia con [`$db->track($copy)`](queries.md#aggiornare-la-copia-di-unentità-con-una-relazione-nascosta), che scrive solo le colonne modificate.

### Query che non corrispondono al codice dopo un deploy

Dopo un deploy o un aggiornamento di Eyrie, le query falliscono con una colonna sconosciuta, o non vedono una modifica di un'entità. In produzione (`autoReload` impostato a `false`, come fanno i bridge fuori dalla modalità debug), una closure tradotta viene letta dalla directory di cache senza verificarne il file sorgente. Una cache rimasta dalla versione precedente conserva l'SQL precedente.

Svuota la directory di cache a ogni deploy, poi riscaldala: `bin/console cache:clear` con Symfony, `php artisan optimize:clear` poi `php artisan optimize` con Laravel, oppure elimina la directory fornita a `new Database()` e chiama [`$db->warm()`](runtimes.md#riscaldare-la-cache).

### "Cannot write in the cache directory"

Una `Eyrie\Exception\RuntimeException`. L'utente che esegue PHP non può creare file nella directory di cache fornita a `new Database()`. Correggi i suoi permessi, o scegli un'altra directory.

### "eyrie.php must return the migrations"

```
No eyrie.php in /app: run the commands from the directory of this file, which ends with return new Eyrie\Schema\Migrations($database, __DIR__.'/migrations', [__DIR__.'/src']);
/app/eyrie.php must return the migrations: return new Eyrie\Schema\Migrations($database, __DIR__.'/migrations', [__DIR__.'/src']);
```

`vendor/bin/eyrie` cerca un file `eyrie.php` nella directory corrente, che deve restituire (`return`) un oggetto `Migrations`. Esegui il comando dalla radice del progetto, e verifica che il file termini con `return new Migrations(...)`. Vedi [Senza framework](migrations.md#senza-framework).

### "Eyrie needs the character set utf8mb4"

```
Eyrie needs the character set utf8mb4: add charset=utf8mb4 to the DSN of the connection
```

Una `Eyrie\Exception\LogicException`, su MySQL e MariaDB. Aggiungi `charset=utf8mb4` al DSN: `mysql:host=localhost;dbname=app;charset=utf8mb4`. Gli URL dei bridge Symfony e Laravel lo aggiungono già. Vedi [MySQL e MariaDB](mysql.md).

### "The connection uses the driver ..."

Eyrie ha scelto il suo dialetto SQL per un database, e la connessione è di un altro. Due messaggi:

```
The connection uses the driver mysql, not pgsql: the driver is only needed with a closure
```

Una `Eyrie\Exception\InvalidArgumentException` dal costruttore: è stato fornito un `\PDO` con un argomento `driver:` diverso da esso. Rimuovi l'argomento, dato che il driver viene letto dalla connessione.

```
The connection uses the driver mysql: give it to the constructor, new Database(..., driver: 'mysql'). In Symfony or Laravel, use a URL of this database, such as mariadb:// or ?serverVersion=11.8-MariaDB
```

Una `Eyrie\Exception\LogicException` alla prima istruzione: la connessione viene aperta da una closure, e l'argomento `driver:` manca (il suo valore predefinito è `pgsql`) o è sbagliato. Fornisci il driver della connessione: `pgsql`, `mysql`, `mariadb` o `sqlite`. Per un server MariaDB, il driver è `mariadb`, non `mysql`.

### Deadlock su MySQL e MariaDB

Un'istruzione lancia una `Eyrie\Exception\TransactionCancelledException`, il cui SQLSTATE è `40001`: `The database cancelled the transaction after a deadlock: run it again from its beginning`. MySQL e MariaDB hanno annullato l'intera transazione. Cattura l'errore al di fuori di `$db->transaction()`, ed esegui di nuovo l'intera transazione: vedi [l'esempio di nuovo tentativo](writes.md#deadlock-su-mysql-e-mariadb). Bloccare le righe nello stesso ordine in ogni transazione rende i deadlock più rari.

[pg-errors]: https://www.postgresql.org/docs/current/errcodes-appendix.html
[mysql-errors]: https://dev.mysql.com/doc/mysql-errors/8.4/en/server-error-reference.html
