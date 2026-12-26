---
title: Funzioni e trigger
description: Conserva funzioni, procedure e trigger di PostgreSQL insieme al codice, usali dalle entità e dalle query, ed esegui SQL grezzo.
source_blob: 203b966a84e4
---

Alcune regole è meglio che le custodisca il database, come un totale che deve restare corretto qualunque cosa scriva la riga. Eyrie conserva il loro SQL nel tuo progetto, ne segue le modifiche nelle migrazioni, e permette alle entità e alle closure di usarle.

Questa pagina mostra l'SQL di PostgreSQL. [Su MySQL](mysql.md#funzioni-procedure-e-trigger), i file vengono scritti in un altro modo; SQLite non ha codice memorizzato.

## Funzioni e procedure

Scrivi ciascuna in un file `.sql` della directory delle funzioni, con `CREATE OR REPLACE`. Questa directory è impostata dall'opzione `functions`:

| Configurazione | Opzione | Predefinito |
|---|---|---|
| Symfony | `eyrie.functions` in `config/packages/eyrie.yaml` | `%kernel.project_dir%/database` |
| Laravel | `functions` in `config/eyrie.php` | `database_path('functions')` |
| [Senza framework](migrations.md#senza-framework) | l'argomento `functions:` di `new Migrations()` | nessuno: nessuna funzione viene seguita |

Vedi [Configurazione](configuration.md) per ogni opzione.

```sql
-- database/set_line_total.sql
CREATE OR REPLACE FUNCTION set_line_total() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    NEW.total := NEW.unit_price * NEW.quantity;
    RETURN NEW;
END $$;
```

`eyrie:migrations:generate` esegue questi file in una transazione che poi annulla, e chiede a PostgreSQL cosa è cambiato: una nuova funzione, o un altro corpo, finisce nella migrazione successiva. `eyrie:schema:check` fa lo stesso in CI. Un file può usare una funzione di un altro, qualunque siano i loro nomi. Non eseguire questi comandi su un database di produzione sotto carico: bloccano per un momento le tabelle dei trigger.

Quando il file di una funzione scompare, la migrazione successiva propone di eliminarla, come commento. L'opzione `ignored_functions` (`ignoredFunctions:` di `new Migrations()`) elenca le funzioni e i trigger da conservare, per nome o pattern, come `pgcrypto_*`: la loro rimozione non viene mai proposta.

## Trigger

Un trigger viene dichiarato sulla sua entità, e la sua funzione scritta in un file:

```php
#[Entity(table: 'order_lines')]
#[Trigger(before: ['insert', 'update'], function: 'set_line_total')]
final class OrderLine
{
    public private(set) int $id;

    #[Generated]
    public private(set) int $total;

    public function __construct(public int $unitPrice, public int $quantity)
    {
    }
}

$db->insert($line);
echo $line->total;   // computed by the trigger
```

| Opzione | Significato |
|---|---|
| `before`, `after` | Le operazioni: `insert`, `update`, `delete`, `truncate` |
| `function` | La funzione da eseguire |
| `name` | Il nome del trigger, per impostazione predefinita quello della funzione |
| `when` | Una condizione SQL, come `'NEW.price <> OLD.price'` |
| `each` | `row`, per impostazione predefinita, o `statement` |

I trigger richiedono PostgreSQL 14 o successivo. Una nuova versione di una funzione non ricalcola le righe esistenti: aggiungi un `UPDATE` alla migrazione quando è importante.

## Valori calcolati dal database

Una proprietà con `#[Generated]` non viene mai scritta. Viene riletta dopo ogni `insert()`, `update()` e `save()`, senza un'altra query.

Per un calcolo sulla stessa riga, non serve alcun trigger: `#[Generated('unit_price * quantity')]` crea una colonna calcolata da PostgreSQL. Viene riletto solo il lavoro di un trigger `before`: ricarica l'entità dopo un trigger `after` che la modifica.

## Funzioni nelle closure

Un metodo statico o una funzione con `#[SqlFunction]` rappresenta una funzione del database. La sua firma fornisce i tipi:

```php
use Eyrie\Mapping\SqlFunction;

final class Text
{
    #[SqlFunction('similarity')]
    public static function similarity(string $a, string $b): float
    {
        throw new \LogicException('Only available in a query');
    }

    #[SqlFunction(expression: '{0} ILIKE {1}')]
    public static function like(string $text, string $pattern): bool
    {
        throw new \LogicException('Only available in a query');
    }
}

$db->from(Product::class)->where(fn(Product $p) => Text::similarity($p->name, $search) > 0.4);
```

Una query non chiama mai il corpo PHP (tranne su [SQLite](sqlite.md#cosa-cambia-rispetto-a-postgresql), che lo esegue): può lanciare un'eccezione, o fare lo stesso calcolo, per le closure che usi anche sulle entità caricate.

L'attributo riceve o `name`, la funzione del database chiamata con gli argomenti nell'ordine, o `expression`, qualsiasi SQL con `{0}`, `{1}`... per gli argomenti in base alla posizione, che copre gli operatori. Fornirli entrambi, o nessuno dei due, lancia una `Eyrie\Exception\InvalidArgumentException` quando l'attributo viene letto.

## Procedure

`call()` esegue una procedura, e ne restituisce i parametri `OUT` e `INOUT` per nome:

```php
$result = $db->call('close_month', 2026, 3);          // CALL close_month(?, ?)
$result = $db->call('close_month', year: 2026, month: 3);
```

- Gli argomenti sono i parametri `IN` e `INOUT`, per posizione o per nome. Vengono inviati come parametri, convertiti come nelle query (date, enum, oggetti valore).
- Il risultato è un array dei parametri `OUT` e `INOUT`, per nome, così come li restituisce il database. Una procedura senza tali parametri restituisce `[]`.
- Il nome, eventualmente con il suo schema (`accounting.close_month`), non può essere un parametro: viene verificato, e un nome che non è un identificatore valido lancia una `Eyrie\Exception\InvalidArgumentException`.
- Su SQLite, che non ha codice memorizzato, `call()` lancia una `Eyrie\Exception\LogicException`.
- Su MySQL e MariaDB, un argomento `IN` o `INOUT` mancante, o un argomento che la procedura non ha, lancia una `Eyrie\Exception\InvalidArgumentException`.
- Un errore sollevato dalla procedura lancia la `\PDOException` di PDO.

Vedi [`call()`](../api/database.md#call) nel riferimento dell'API.

## Funzioni che restituiscono righe

Una funzione che restituisce le righe di una tabella (`RETURNS SETOF customers`) viene interrogata come la tabella:

```php
$db->from(Customer::class, function: 'inactive_customers', arguments: [$since])
    ->where(fn(Customer $c) => $c->phone !== null)
    ->toList();                                       // FROM inactive_customers(?) t0
```

Gli argomenti vengono inviati come parametri. La funzione deve restituire le colonne della tabella dell'entità. Solo PostgreSQL ha funzioni di questo tipo: su MySQL, MariaDB e SQLite, `from()` con una `function` lancia una `Eyrie\Exception\LogicException`.

## SQL grezzo

Per un'istruzione che una query non può esprimere, tre metodi eseguono l'SQL così come è scritto:

```php
use Eyrie\Database;

$rows = $db->fetchAll('SELECT id, email FROM users WHERE age >= ?', [18]);
// [[1, 'ada@example.com'], [2, 'alan@example.com']]

foreach ($db->iterate('SELECT id, email FROM users WHERE status = ?', [UserStatus::Active->value]) as [$id, $email]) {
    // one row at a time
}

$count = $db->execute('UPDATE users SET status = ? WHERE id = ?', ['disabled', 7]);
```

| Metodo | Restituisce |
|---|---|
| [`fetchAll($sql, $params)`](../api/database.md#fetchall) | tutte le righe, come lista di liste: i valori di ogni riga nell'ordine della `SELECT`, così come li restituisce PDO (nessuna entità, nessuna conversione dei risultati) |
| [`iterate($sql, $params)`](../api/database.md#iterate) | un `Generator` delle stesse righe, una alla volta |
| [`execute($sql, $params)`](../api/database.md#execute) | il numero di righe interessate, per un'istruzione che non ne restituisce |

- Ogni parametro è scritto `?` nell'SQL, e fornito nella lista `$params`, nello stesso ordine. I valori vengono associati da PDO, mai concatenati nell'SQL.
- Un parametro è un `int`, un `float`, un `bool`, una `string`, `null`, o un oggetto convertito come nelle query: una data viene scritta nel formato in cui Eyrie la salva (con il suo fuso orario su PostgreSQL, in UTC su MySQL, MariaDB e SQLite), una enum fornisce il suo valore, un oggetto valore il suo valore salvato, e un oggetto con `__toString()` il suo testo. Per una colonna di tipo `DATE`, fornisci `$date->format('Y-m-d')`. Un array lancia una `Eyrie\Exception\InvalidArgumentException` (`A value of type array cannot be sent to the database`): fornisci i suoi valori uno per uno, o codificalo con `json_encode()`.
- `iterate()` non copia le righe in un array PHP, ma PostgreSQL invia l'intero risultato a PDO prima della prima riga, e così fa MySQL. Per un risultato di grandi dimensioni, un [`foreach` su una query](queries.md#leggere-molte-righe) lo legge invece a blocchi.
- MySQL e MariaDB contano le righe i cui valori sono cambiati, non le righe trovate, a meno che la connessione non sia stata aperta con `\Pdo\Mysql::ATTR_FOUND_ROWS`, come fanno i bridge Symfony e Laravel (vedi [MySQL](mysql.md)).
- Per ottenere entità, usa [`fromSql()`](queries.md#entità-da-sql-grezzo): il tenant, la cancellazione logica e i filtri si applicano alle sue righe.
- Eyrie non modifica l'SQL di questi metodi: i [filtri](queries.md#filtri-per-ogni-query), i [tenant e la cancellazione logica](soft-delete-and-tenants.md) **non** vengono applicati. Aggiungi tu le loro condizioni.
- Le istruzioni vengono fornite al [logger delle query](#registrare-le-istruzioni), ed eseguite nella transazione corrente: racchiudine diverse in [`$db->transaction()`](writes.md#transazioni) per renderle atomiche.
- Un'istruzione rifiutata dal database lancia la `\PDOException` di PDO.

Per tutto il resto, `$db->pdo` è la connessione PDO stessa, aperta al primo utilizzo quando al database è stata fornita una closure. Preferisci i metodi sopra, che passano per il logger, la riconnessione dei worker e il rilevamento dei deadlock; e non avviare mai una transazione su di essa, usa `$db->transaction()`.

## Registrare le istruzioni

Ogni istruzione che Eyrie esegue, dalle query, dalle scritture e dall'SQL grezzo, viene fornita a un logger dopo essere riuscita. Un logger implementa [`Eyrie\QueryLogger`](../api/extension.md#querylogger), e viene passato al costruttore:

```php
use Eyrie\Database;
use Eyrie\QueryLogger;

final class EchoLogger implements QueryLogger
{
    public function log(string $sql, array $params, float $milliseconds): void
    {
        printf("%.1f ms  %s\n", $milliseconds, $sql);
    }
}

$db = new Database($pdo, __DIR__.'/var/eyrie', logger: new EchoLogger());
```

`$sql` è l'istruzione così come è stata inviata al database, `$params` i valori dei suoi parametri dopo la conversione, e `$milliseconds` la sua durata. Un'istruzione che fallisce non viene registrata: lancia invece un'eccezione.

In Symfony, il bundle passa il proprio logger in modalità debug, che alimenta il [profiler](symfony.md#profiler). In produzione non ne passa alcuno.

Come esempio, un adattatore verso un logger PSR-3, che richiede il pacchetto `psr/log` (non una dipendenza di Eyrie):

```php
use Eyrie\QueryLogger;
use Psr\Log\LoggerInterface;

final class PsrQueryLogger implements QueryLogger
{
    public function __construct(private LoggerInterface $logger)
    {
    }

    public function log(string $sql, array $params, float $milliseconds): void
    {
        $this->logger->debug($sql, ['params' => $params, 'ms' => $milliseconds]);
    }
}
```

## Quando usare un trigger

Un trigger rallenta ogni scrittura della sua tabella, e i test PHP non vedono la sua logica. Riservalo all'integrità dei dati, e lascia le regole dell'applicazione in PHP.
