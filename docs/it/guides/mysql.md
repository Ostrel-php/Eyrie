---
title: MySQL e MariaDB
description: "Usare Eyrie su MySQL 8.4 o MariaDB 10.11, o successivi: connessione, testi, date, migrazioni, trigger e procedure."
source_blob: e384e419b5e4
---

Eyrie funziona su MySQL 8.4 o successivo, e su MariaDB 10.11 o successivo, con l'estensione `pdo_mysql`. Le entità e le closure sono le stesse che su PostgreSQL, e hanno lo stesso significato:

```php
use Eyrie\Database;

$pdo = \PDO::connect('mysql:host=localhost;dbname=app;charset=utf8mb4', 'app', 'secret', [\Pdo\Mysql::ATTR_FOUND_ROWS => true]);
$db = new Database($pdo, __DIR__.'/var/eyrie');
```

- **`charset=utf8mb4`** è obbligatorio: Eyrie rifiuta una connessione con un altro set di caratteri.
- **`ATTR_FOUND_ROWS`** fa restituire a `update()` il numero di righe trovate, come su PostgreSQL, e non solo di quelle i cui valori cambiano.

Quando una closure apre la connessione, indica il driver:

```php
$db = new Database(fn() => \PDO::connect('mysql:...'), __DIR__.'/var/eyrie', driver: 'mysql');
```

In un framework, tutto questo viene dalla configurazione: un URL `mysql://app:secret@localhost:3306/app` per [Symfony](symfony.md), una connessione `mysql` per [Laravel](laravel.md).

Eyrie modifica la sessione della sua connessione: modalità strict, UTC, e nomi tra virgolette doppie, come nell'SQL standard. Non condividere questa connessione con codice che scrive testi tra virgolette doppie.

**Per MariaDB,** indica il driver `mariadb`: nel costruttore, in un URL `mariadb://`, o con una connessione `mariadb` di Laravel. Funziona anche un URL `mysql://` che contiene `serverVersion=11.8.10-MariaDB`, come per Doctrine. Eyrie solleva un'eccezione quando il server non è quello indicato dal driver.

## I testi

Per impostazione predefinita, MySQL ignora maiuscole e accenti: `'ada' = 'ÀDA'`. Le tabelle create da Eyrie confrontano i testi esattamente, come PHP, con la collation `utf8mb4_0900_bin`, o `utf8mb4_nopad_bin` su MariaDB. Vale anche per i gruppi e i vincoli di unicità.

Una `string` è un `LONGTEXT`. In una chiave, un indice, un vincolo di unicità o una chiave esterna, è un `VARCHAR(255)`, perché MySQL indicizza solo un testo di dimensione limitata. `#[Column]` dà un'altra dimensione:

```php
#[Entity(table: 'customers')]
#[Index('name')]
final class Customer
{
    public private(set) int $id;

    public string $name;                                             // VARCHAR(255): indicizzata

    #[Unique, Column(type: 'VARCHAR(100)')]
    public string $email;                                            // VARCHAR(100)

    #[Column(type: 'VARCHAR(50) COLLATE utf8mb4_unicode_ci')]
    public string $city;                                             // ignora maiuscole e accenti

    public string $notes;                                            // LONGTEXT
}
```

Un testo più lungo viene rifiutato, mai tagliato. Per `#[Index(expression: 'lower(email)')]`, dai alla colonna un tipo `VARCHAR`.

## Cosa cambia rispetto a PostgreSQL

- **Le date** sono colonne `DATETIME(6)` in UTC. Scrivile in questo modo se inserisci righe senza Eyrie.
- **I fusi orari:** `format()`, `modify()` e `setTimezone()` hanno bisogno dei fusi orari del server quando quello di PHP non è UTC. Caricali una volta, con `mariadb-tzinfo-to-sql` su MariaDB:

```bash
mysql_tzinfo_to_sql /usr/share/zoneinfo | mysql --user=root --password mysql
```

- **Un numero confrontato con un testo:** MySQL da solo considera `'1abc'` uguale a `1`, e `'abc'` uguale a `0`. Eyrie confronta i testi, e rifiuta un testo che non è un numero per una colonna di numeri.
- **Le chiavi:** una chiave calcolata da un valore predefinito, come `(UUID())`, non può essere riletta. Assegnala in PHP.
- **`#[Generated]`:** i valori vengono riletti con una query in più per ogni entità.
- **Le chiavi esterne** vengono controllate subito, e non alla fine della transazione. Inserisci due entità che si riferiscono l'una all'altra una senza l'altra, poi aggiorna.
- **`foreach` su una query:** il driver tiene tutto il risultato in memoria, circa 5 MB per 100.000 righe di tre colonne.
- **Una divisione per zero** dà `null` in una query, mentre PostgreSQL solleva un errore.
- **JSON:** `->>` richiede un'altra sintassi in [`#[SqlFunction]`](types.md#json):

```php
#[SqlFunction(expression: "JSON_UNQUOTE(JSON_EXTRACT({0}, CONCAT('$.', {1})))")]
public static function text(array $json, string $key): ?string
```

`from(function: ...)` e le opzioni `where` e `using` di un indice vengono rifiutati.

## Cosa cambia su MariaDB

- **I valori calcolati:** le chiavi e i valori di `#[Generated]` vengono restituiti da `insert()` stesso, anche per una chiave come `(UUID())`.
- **Gli indici:** un indice su un'espressione non esiste. Dai l'espressione a una proprietà, `#[Generated('lower(email)')]`, e indicizza questa proprietà.
- **`forUpdate()` e `forShare()`** bloccano anche le righe lette con `include()` o attraverso una relazione. `forShare()` si scrive `LOCK IN SHARE MODE`.
- **Il JSON** è conservato come un testo, con l'ordine delle sue chiavi. Due valori vengono comunque confrontati senza quest'ordine.

## Modificare le tabelle

Le [migrazioni](migrations.md) vengono generate e controllate come su PostgreSQL, con queste differenze:

- **Una migrazione che fallisce non viene annullata:** MySQL conferma dopo ogni `CREATE` e `ALTER`. `eyrie:migrations:status` la mostra come `failed`. Correggi il file a partire dall'istruzione che è fallita, poi esegui `eyrie:migrations:run`: riprende da lì.
- **Sulle tabelle esistenti,** i tipi che contengono gli stessi valori vengono mantenuti, come `INT` o `DATETIME`. I testi che ignorano le maiuscole vengono convertiti: controlla prima i valori unici, e indica la collation delle colonne da lasciare come sono. Ogni `MODIFY COLUMN` copia la tabella: raggruppali in un solo `ALTER TABLE` se è grande.
- **`createTables()`** non può essere eseguito in una transazione.
- **Una connessione persistente** mantiene le tabelle temporanee e le variabili della richiesta precedente.

## Funzioni, procedure e trigger

Funzionano come in [Funzioni e trigger](database.md), con l'SQL di MySQL nei file. Una funzione o una procedura si scrive così com'è, senza `DELIMITER`:

```sql
-- database/initials.sql
CREATE FUNCTION initials(name TEXT) RETURNS TEXT DETERMINISTIC
BEGIN
    RETURN UPPER(LEFT(name, 2));
END
```

Un trigger di MySQL contiene il proprio codice: `function` indica il file del suo corpo.

```php
#[Trigger(before: ['insert', 'update'], function: 'set_line_total')]
```

```sql
-- database/set_line_total.sql
SET NEW.total = NEW.unit_price * NEW.quantity
```

- Viene creato un trigger per ogni operazione, con il nome della tabella: `order_lines_set_line_total_insert`.
- Le opzioni `when` e `each: 'statement'` e l'operazione `truncate` vengono rifiutate: scrivi la condizione nel corpo, con `IF`.
- **I permessi:** con il suo log binario, attivo per impostazione predefinita, MySQL lascia creare una funzione o un trigger solo a un amministratore. Esegui le migrazioni con un utente di questo tipo, o attiva `log_bin_trust_function_creators`. Le procedure non hanno bisogno di questo permesso.
