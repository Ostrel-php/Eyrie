---
title: Test
description: "Creare le tabelle nei test, isolare ogni test in una transazione, eseguire test veloci su SQLite, e verificare l'SQL e il numero di istruzioni."
source_blob: 55d5d9c7e147
---

Questa pagina mostra come testare il codice che usa Eyrie: creare le tabelle, mantenere i test indipendenti, scegliere il database, e verificare l'SQL che una query invia. Gli esempi usano [PHPUnit][phpunit].

## Creare le tabelle

Un database di test non ha bisogno di migrazioni. `createTables()` crea le tabelle, gli indici e le chiavi esterne delle entità trovate nei file o nelle directory forniti, su PostgreSQL, MySQL, MariaDB e SQLite:

```php
use Eyrie\Database;
use PHPUnit\Framework\TestCase;

final class UserRepositoryTest extends TestCase
{
    private Database $db;

    protected function setUp(): void
    {
        $this->db = new Database(\PDO::connect('sqlite::memory:'), sys_get_temp_dir().'/eyrie-tests');
        $this->db->createTables([__DIR__.'/../src/Entity']);
    }
}
```

- **Richiede un database vuoto.** Crea ogni tabella senza verificare cosa esiste: una tabella già presente fa lanciare al database una `\PDOException`.
- **Lancia `Eyrie\Exception\LogicException` quando non viene trovata alcuna entità** nei percorsi forniti, per esempio dopo un errore di battitura nella directory.
- **Non crea le funzioni del database.** Su PostgreSQL, MySQL e MariaDB, un'entità con un [`#[Trigger]`](database.md#trigger) gli fa lanciare `Eyrie\Exception\LogicException`: esegui invece le [migrazioni](migrations.md), con `$migrations->run()`. SQLite non ha trigger.
- **Su MySQL e MariaDB, non può essere eseguito in una transazione:** il database esegue il commit della transazione quando viene creata una tabella, quindi `createTables()` lancia `Eyrie\Exception\LogicException` quando una transazione è aperta. Crea le tabelle prima di avviare la transazione del test.

Per testare le migrazioni stesse, eseguile al posto di `createTables()`: `$migrations->run()` crea le stesse tabelle a partire dai file della directory delle migrazioni, e `$migrations->check()` restituisce `[]` quando il database corrisponde alle entità. Vedi [Migrazioni](migrations.md#da-php).

## Annullare ogni test

Creare le tabelle per ogni test è lento su un server di database. Creale una volta, poi esegui ogni test in una transazione annullata in `tearDown()`: ogni test parte dagli stessi dati, e nulla resta nel database. I test di Eyrie stesso usano questo schema:

```php
use Eyrie\Database;
use PHPUnit\Framework\TestCase;

final class OrderServiceTest extends TestCase
{
    private static Database $db;

    public static function setUpBeforeClass(): void
    {
        self::$db = new Database(\PDO::connect('pgsql:host=localhost;dbname=app_test', 'app', 'secret'), sys_get_temp_dir().'/eyrie-tests');
        // the tables are created by the migrations once, before the test suite, or here:
        // self::$db->createTables([__DIR__.'/../src/Entity']);
    }

    protected function setUp(): void
    {
        self::$db->pdo->beginTransaction();
        self::$db->insert(new Customer('Ada'), new Customer('Grace'));   // the data of the test
    }

    protected function tearDown(): void
    {
        self::$db->pdo->rollBack();
    }
}
```

- **La transazione viene aperta sull'oggetto `PDO`,** tramite `$db->pdo`. Eyrie vede che una transazione è aperta: `$db->transaction()`, e le scritture di più entità, che vengono eseguite in una transazione, usano un savepoint al suo interno. Il loro comportamento è lo stesso che in produzione, e tutto viene comunque annullato alla fine.
- **Su MySQL e MariaDB,** un'istruzione `CREATE` o `ALTER` esegue il commit della transazione. Crea le tabelle prima di essa, non durante il test.
- **Un test che usa la propria connessione,** come un secondo processo o un secondo oggetto `PDO`, non vede le righe della transazione aperta.

## SQLite in memoria

Un database in memoria non richiede alcun server, e ogni connessione parte vuota: è il modo più veloce per testare il codice che costruisce le query.

```php
use Eyrie\Database;

$db = new Database(\PDO::connect('sqlite::memory:'), sys_get_temp_dir().'/eyrie-tests');
$db->createTables([__DIR__.'/../src/Entity']);
```

SQLite fornisce gli stessi risultati degli altri database per le query che supporta, ma non per tutto: nessuna funzione memorizzata né trigger, altre regole per dimensioni, numeri e lock. Usalo come primo livello, e mantieni dei test sul database di produzione. [SQLite](sqlite.md#cosa-cambia-rispetto-a-postgresql) elenca le differenze.

### In un'applicazione Symfony

Imposta l'URL dell'ambiente di test:

```yaml
# config/packages/eyrie.yaml
when@test:
    eyrie:
        url: 'sqlite:///:memory:'
```

Un database in memoria termina con la sua connessione. Il client di test di Symfony avvia un nuovo kernel per ogni richiesta, con una nuova connessione, e le tabelle vanno perse: chiama `$client->disableReboot()`, o usa un file, come `sqlite:///%kernel.project_dir%/var/test.db`.

## Verificare l'SQL di una query

`toSql()` traduce una query senza eseguirla, e restituisce l'SQL e i suoi parametri. Non serve alcuna connessione:

```php
use Eyrie\Database;

$minimum = 18;
[$sql, $params] = $db->from(User::class)->where(fn(User $u) => $u->age >= $minimum)->toSql();

self::assertStringContainsString('"age" >= ?', $sql);
self::assertSame([18], $params);
```

Il tenant, i filtri e la condizione di `#[SoftDelete]` fanno parte dell'SQL, il che rende `toSql()` utile per verificare che una query sia limitata al suo tenant. L'SQL esatto che Eyrie genera può cambiare in qualsiasi versione: verifica le parti che contano piuttosto che l'intera istruzione. Vedi il [riferimento dell'API](../api/query.md#tosql).

## Contare le istruzioni

Un [`QueryLogger`](../api/extension.md#querylogger) riceve ogni istruzione riuscita. Un logger che le conserva verifica quante istruzioni invia un frammento di codice, per esempio che un `include()` carichi una relazione senza un'istruzione per entità (il problema "N+1"):

```php
use Eyrie\Database;
use Eyrie\QueryLogger;

final class StatementLog implements QueryLogger
{
    /** @var list<string> */
    public array $statements = [];

    public function log(string $sql, array $params, float $milliseconds): void
    {
        $this->statements[] = $sql;
    }
}

$log = new StatementLog();
$db = new Database(\PDO::connect('sqlite::memory:'), sys_get_temp_dir().'/eyrie-tests', logger: $log);
$db->createTables([__DIR__.'/../src/Entity']);
$log->statements = [];

$orders = $db->from(Order::class)->include(fn(Order $o) => $o->customer)->toList();

self::assertCount(1, $log->statements);   // the orders and their customers, with a join
```

## Errori di traduzione

Una closure che non può essere tradotta lancia `Eyrie\Exception\UntranslatableExpression` quando la query viene eseguita per la prima volta. Per trovarle tutte senza eseguire ogni query, esegui `bin/console eyrie:lint` (Symfony), `php artisan eyrie:warm` (Laravel) o la regola PHPStan in CI: vedi [Strumenti di qualità del codice](code-tools.md) e [Cache e runtime](runtimes.md#riscaldare-la-cache).

[phpunit]: https://phpunit.de
