---
title: SQLite
description: "Eseguire Eyrie su SQLite, per una piccola applicazione o per test senza server."
source_blob: f87954639da4
---

Eyrie funziona su SQLite 3.40 o successivo, con l'estensione `pdo_sqlite`. Le entità e le closure sono le stesse che su PostgreSQL, e hanno lo stesso significato:

```php
use Eyrie\Database;

$db = new Database(\PDO::connect('sqlite::memory:'), __DIR__.'/var/eyrie');
$db = new Database(\PDO::connect('sqlite:'.__DIR__.'/var/app.db'), __DIR__.'/var/eyrie');
```

Quando una closure apre la connessione, indica il driver:

```php
$db = new Database(fn() => \PDO::connect('sqlite:'.__DIR__.'/var/app.db'), __DIR__.'/var/eyrie', driver: 'sqlite');
```

Senza `driver: 'sqlite'`, la closure viene letta come una connessione PostgreSQL, e la prima istruzione lancia `Eyrie\Exception\LogicException`. Costruisci il percorso del file a partire da `__DIR__`: un percorso relativo come `sqlite:app.db` viene risolto a partire dalla directory di lavoro corrente del processo, che differisce tra una richiesta web, un comando e un test.

In un framework, il driver proviene dalla configurazione: un URL `sqlite:///%kernel.project_dir%/var/app.db` per [Symfony](symfony.md), una connessione `sqlite` per [Laravel](laravel.md). Un URL con tre barre contiene un percorso relativo, e uno con quattro barre un percorso assoluto: vedi [URL di connessione](configuration.md#url-di-connessione).

## Test senza server

`createTables()` crea le tabelle delle entità, senza migrazioni. Funziona anche su PostgreSQL, MySQL e MariaDB. Lancia `Eyrie\Exception\LogicException` quando non viene trovata alcuna entità nei percorsi forniti:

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

In Symfony, imposta l'URL dell'ambiente di test:

```yaml
# config/packages/eyrie.yaml
when@test:
    eyrie:
        url: 'sqlite:///:memory:'
```

Un database in memoria termina con la sua connessione. Il client di test di Symfony ne apre una nuova per ogni richiesta: chiama `$client->disableReboot()`, o usa un file.

Questi test sono un primo passo veloce. Mantienine alcuni sul database di produzione, come indica la sezione successiva. [Test](testing.md) descrive le altre opzioni, come una transazione annullata dopo ogni test.

## Cosa cambia rispetto a PostgreSQL

- **Funzioni:** ciò che manca a SQLite viene fatto da PHP, chiamato dalla query: `mb_strtolower()`, `format()`, `modify()`. Una condizione di questo tipo non usa un indice.
- **`#[SqlFunction]`:** la query esegue il corpo PHP della [funzione](database.md#funzioni-nelle-closure), e non quello del database. Un corpo che lancia un'eccezione fa fallire la query.
- **Le date** sono testi in UTC, `2026-12-16 10:00:00.000000+00:00`, in modo che si ordinino in ordine cronologico. Scrivile in questo modo se inserisci righe senza Eyrie.
- **Le colonne `NUMERIC`** sono numeri in virgola mobile: salva un importo esatto come un `int` di centesimi.
- **Le dimensioni** non vengono verificate: un `VARCHAR(50)` accetta un testo più lungo.
- **L'ordinamento dei testi** segue i codici dei caratteri, come in PHP, e non l'alfabeto di una lingua.
- **Una divisione per zero** restituisce `null`, dove PostgreSQL lancia un errore.
- **`forUpdate()` e `forShare()`** non hanno effetto: una sola connessione scrive alla volta, e una transazione che ha letto un valore modificato da allora non può scrivere. `skipLocked: true` e `noWait: true` lanciano un'eccezione.
- **`insert()`** esegue un'istruzione per ogni entità, in una transazione: circa 50 ms per 1.000 entità.

SQLite non ha codice memorizzato. I [trigger](database.md), le procedure, le funzioni che restituiscono righe, `#[Generated]` senza espressione e l'opzione `using` di un indice vengono rifiutati.

## Modificare le tabelle

Le [migrazioni](migrations.md) vengono generate e verificate come su PostgreSQL. SQLite non può modificare la maggior parte delle colonne: la migrazione crea la tabella con un altro nome, ne copia le righe, poi sostituisce la precedente. Le colonne, gli indici, i trigger e le chiavi esterne che l'entità non conosce vengono mantenuti.

- **`-- eyrie: foreign-keys-off`,** all'inizio di un file di questo tipo, disattiva le chiavi esterne durante la sua esecuzione. Altrimenti, SQLite eliminerebbe le righe che fanno riferimento alla tabella. Vengono verificate alla fine: una riga che non fa riferimento a nulla annulla la migrazione. Mantieni questa riga, e aggiungila ai tuoi file che eliminano una tabella.
- **Un vincolo che Eyrie non ha scritto,** come un `CHECK` senza [`#[Check]`](migrations.md#vincoli-di-controllo), viene segnalato, e le istruzioni restano in un commento: completale.
- **Le tabelle di un altro strumento,** come [Doctrine](doctrine.md), vengono convertite nello stesso modo. Le loro date vengono lette nel fuso orario di PHP.
