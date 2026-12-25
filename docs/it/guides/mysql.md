---
title: MySQL e MariaDB
description: "Eseguire Eyrie su MySQL 8.4 o MariaDB 10.11, o versioni successive: connessione, testi, date, migrazioni, trigger e procedure."
source_blob: 4df15257f1bd
---

Eyrie funziona su MySQL 8.4 o successivo, e su MariaDB 10.11 o successivo, con l'estensione `pdo_mysql`. Le entità e le closure sono le stesse che su PostgreSQL, e hanno lo stesso significato:

```php
use Eyrie\Database;

$pdo = \PDO::connect('mysql:host=localhost;dbname=app;charset=utf8mb4', 'app', 'secret', [
    \Pdo\Mysql::ATTR_FOUND_ROWS => true,
    \Pdo\Mysql::ATTR_MULTI_STATEMENTS => false,
]);
$db = new Database($pdo, __DIR__.'/var/eyrie');
```

- **`charset=utf8mb4`** è obbligatorio: Eyrie rifiuta una connessione con un altro set di caratteri, con una `Eyrie\Exception\LogicException`.
- **`ATTR_FOUND_ROWS`** fa sì che `update()` restituisca il numero di righe trovate, come su PostgreSQL, e non solo di quelle i cui valori cambiano.
- **`ATTR_MULTI_STATEMENTS => false`** è consigliato: con più istruzioni in un solo testo, PDO segnalerebbe solo gli errori della prima.

Queste impostazioni contano solo senza framework. Il bundle [Symfony](symfony.md) e il service provider [Laravel](laravel.md) aprono già la connessione con `charset=utf8mb4`, `ATTR_FOUND_ROWS` e `ATTR_MULTI_STATEMENTS => false`: vedi [Opzioni PDO impostate dalle integrazioni](configuration.md#opzioni-pdo-impostate-dalle-integrazioni).

Quando una closure apre la connessione, indica il driver. Senza di esso, la closure viene letta come una connessione PostgreSQL, e la prima istruzione lancia `Eyrie\Exception\LogicException`:

```php
$db = new Database(fn() => \PDO::connect('mysql:...'), __DIR__.'/var/eyrie', driver: 'mysql');
```

In un framework, tutto questo proviene dalla configurazione: un URL `mysql://app:secret@localhost:3306/app` per [Symfony](symfony.md), una connessione `mysql` per [Laravel](laravel.md). La query string di un URL viene ignorata: `?charset=` non ha alcun effetto, dato che le integrazioni usano sempre `utf8mb4`.

Eyrie modifica la sessione della sua connessione: modalità strict, UTC, e nomi tra virgolette doppie, come nell'SQL standard. Non condividere questa connessione con codice che scrive testi tra virgolette doppie.

**Per MariaDB,** indica il driver `mariadb`: nel costruttore, in un URL `mariadb://`, o con una connessione `mariadb` di Laravel. Funziona anche un URL `mysql://` che ha `serverVersion=11.8.10-MariaDB`, come per Doctrine. Eyrie lancia un'eccezione quando il server non è quello indicato dal driver: `Eyrie\Exception\InvalidArgumentException` nel costruttore per un oggetto `PDO`, `Eyrie\Exception\LogicException` alla prima istruzione per una closure.

## I testi

Per impostazione predefinita, MySQL ignora maiuscole e accenti: `'ada' = 'ÀDA'`. Le tabelle create da Eyrie confrontano i testi esattamente, come fa PHP, con la collation `utf8mb4_0900_bin`, o `utf8mb4_nopad_bin` su MariaDB. Questo vale anche per i gruppi e i vincoli univoci.

Una `string` è un `LONGTEXT`. In una chiave, un indice, un vincolo univoco o una chiave esterna, è un `VARCHAR(255)`, perché MySQL indicizza solo un testo di dimensione limitata. `#[Column]` fornisce un'altra dimensione:

```php
#[Entity(table: 'customers')]
#[Index('name')]
final class Customer
{
    public private(set) int $id;

    public string $name;                                             // VARCHAR(255): indexed

    #[Unique, Column(type: 'VARCHAR(100)')]
    public string $email;                                            // VARCHAR(100)

    #[Column(type: 'VARCHAR(50) COLLATE utf8mb4_unicode_ci')]
    public string $city;                                             // ignores case and accents

    public string $notes;                                            // LONGTEXT
}
```

Un testo più lungo viene rifiutato, mai troncato. Per `#[Index(expression: 'lower(email)')]`, assegna alla colonna un tipo `VARCHAR`.

## Cosa cambia rispetto a PostgreSQL

- **Le date** sono colonne `DATETIME(6)` in UTC. Scrivile in questo modo se inserisci righe senza Eyrie.
- **Fusi orari:** `format()`, `modify()` e `setTimezone()` richiedono i fusi orari del server quando quello di PHP non è UTC. Caricali una volta, con `mariadb-tzinfo-to-sql` su MariaDB:

```bash
mysql_tzinfo_to_sql /usr/share/zoneinfo | mysql --user=root --password mysql
```

- **Un numero confrontato con un testo:** solo MySQL trova che `'1abc'` è uguale a `1`, e `'abc'` è uguale a `0`. Eyrie confronta i testi, e rifiuta un testo che non è un numero per una colonna di numeri.
- **Chiavi:** una chiave calcolata da un valore predefinito, come `(UUID())`, non può essere riletta. Forniscila in PHP.
- **`#[Generated]`:** i valori vengono riletti con una query in più per ogni entità.
- **Le chiavi esterne** vengono verificate subito, e non alla fine della transazione. Inserisci due entità che fanno riferimento l'una all'altra una senza l'altra, poi aggiorna.
- **`foreach` su una query:** il driver mantiene l'intero risultato in memoria, circa 5 MB per 100.000 righe di tre colonne.
- **Una divisione per zero** restituisce `null` in una query, dove PostgreSQL lancia un errore.
- **JSON:** `->>` richiede un'altra sintassi in [`#[SqlFunction]`](types.md#json):

```php
#[SqlFunction(expression: "JSON_UNQUOTE(JSON_EXTRACT({0}, CONCAT('$.', {1})))")]
public static function text(array $json, string $key): ?string
```

`from(function: ...)` e le opzioni `where` e `using` di un indice vengono rifiutate.

## Cosa cambia su MariaDB

- **Valori calcolati:** le chiavi e i valori di `#[Generated]` vengono restituiti da `insert()` stesso, anche per una chiave come `(UUID())`.
- **Indici:** un indice su un'espressione non esiste. Assegna l'espressione a una proprietà, `#[Generated('lower(email)')]`, e indicizza questa proprietà.
- **`forUpdate()` e `forShare()`** bloccano anche le righe lette tramite `include()` o una relazione. `forShare()` viene scritto `LOCK IN SHARE MODE`.
- **Il JSON** viene conservato come testo, con l'ordine delle sue chiavi. Due valori vengono comunque confrontati senza tenere conto di quest'ordine.

## Modificare le tabelle

Le [migrazioni](migrations.md) vengono generate e verificate come su PostgreSQL, con queste differenze:

- **Una migrazione che fallisce non viene annullata:** MySQL esegue il commit dopo ogni `CREATE` e `ALTER`. `eyrie:migrations:status` la mostra come `failed`. Correggi il file a partire dall'istruzione fallita, poi esegui `eyrie:migrations:run`: riprende da lì.
- **Sulle tabelle esistenti,** i tipi che contengono gli stessi valori vengono mantenuti, come `INT` o `DATETIME`. I testi che ignorano le maiuscole vengono convertiti: verifica prima i valori univoci, e indica la collation delle colonne da mantenere così come sono. Ogni `MODIFY COLUMN` copia la tabella: raggruppali in un solo `ALTER TABLE` per una tabella grande.
- **`createTables()`** non può essere eseguito in una transazione: lancia `Eyrie\Exception\LogicException`, dato che MySQL eseguirebbe il commit della transazione alla creazione di una tabella. Vedi [Test](testing.md).
- **Una connessione persistente** conserva le tabelle temporanee e le variabili della richiesta precedente.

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
- Le opzioni `when` ed `each: 'statement'` e l'operazione `truncate` vengono rifiutate: scrivi la condizione nel corpo, con `IF`.
- **Diritti:** con il suo binary log, attivo per impostazione predefinita, MySQL permette solo a un amministratore di creare una funzione o un trigger. Esegui le migrazioni con un utente di questo tipo, o attiva `log_bin_trust_function_creators`. Le procedure non richiedono questo diritto.
