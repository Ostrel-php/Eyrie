---
title: SQLite
description: "Usare Eyrie su SQLite, per una piccola applicazione o per test senza server."
source_blob: 5381bbdbff54
---

Eyrie funziona su SQLite 3.40 o successivo, con l'estensione `pdo_sqlite`. Le entità e le closure sono le stesse che su PostgreSQL, e hanno lo stesso significato:

```php
use Eyrie\Database;

$db = new Database(\PDO::connect('sqlite::memory:'), __DIR__.'/var/eyrie');
$db = new Database(\PDO::connect('sqlite:'.__DIR__.'/var/app.db'), __DIR__.'/var/eyrie');
```

Quando una closure apre la connessione, indica il driver:

```php
$db = new Database(fn() => \PDO::connect('sqlite:app.db'), __DIR__.'/var/eyrie', driver: 'sqlite');
```

In un framework, il driver viene dalla configurazione: un URL `sqlite:///%kernel.project_dir%/var/app.db` per [Symfony](symfony.md), una connessione `sqlite` per [Laravel](laravel.md).

## Test senza server

`createTables()` crea le tabelle delle entità, senza migrazioni. Funziona anche su PostgreSQL:

```php
protected function setUp(): void
{
    $this->db = new Database(\PDO::connect('sqlite::memory:'), sys_get_temp_dir().'/eyrie-tests');
    $this->db->createTables([__DIR__.'/../src/Entity']);
}
```

In Symfony, imposta l'URL dell'ambiente di test:

```yaml
# config/packages/eyrie.yaml
when@test:
    eyrie:
        url: 'sqlite:///:memory:'
```

Un database in memoria finisce con la sua connessione. Il client di test di Symfony ne apre una nuova a ogni richiesta: chiama `$client->disableReboot()`, o usa un file.

Questi test sono un primo passo veloce. Tienine alcuni sul database di produzione, come spiega la sezione seguente.

## Cosa cambia rispetto a PostgreSQL

- **Funzioni:** ciò che manca a SQLite è fatto da PHP, chiamato dalla query: `mb_strtolower()`, `format()`, `modify()`. Una condizione di questo tipo non usa indici.
- **`#[SqlFunction]`:** la query esegue il corpo PHP della [funzione](database.md#funzioni-nelle-closure), e non quella del database. Un corpo che solleva un'eccezione fa fallire la query.
- **Le date** sono testi in UTC, `2026-12-16 10:00:00.000000+00:00`, perché il loro ordine sia quello del tempo. Scrivile in questo modo se inserisci righe senza Eyrie.
- **Le colonne `NUMERIC`** sono numeri in virgola mobile: salva un importo esatto in un `int` di centesimi.
- **Le dimensioni** non vengono controllate: un `VARCHAR(50)` accetta un testo più lungo.
- **L'ordinamento dei testi** segue i codici dei caratteri, come in PHP, e non l'alfabeto di una lingua.
- **Una divisione per zero** dà `null`, mentre PostgreSQL solleva un errore.
- **`forUpdate()` e `forShare()`** non hanno effetto: una sola connessione scrive alla volta, e una transazione che ha letto un valore modificato nel frattempo non può scrivere. `skipLocked: true` e `noWait: true` sollevano un'eccezione.
- **`insert()`** esegue un'istruzione per ogni entità, in una transazione: circa 50 ms per 1.000 entità.

SQLite non ha codice memorizzato. I [trigger](database.md), le procedure, le funzioni che restituiscono righe, `#[Generated]` senza espressione e l'opzione `using` di un indice vengono rifiutati.

## Modificare le tabelle

Le [migrazioni](migrations.md) vengono generate e controllate come su PostgreSQL. SQLite non può modificare la maggior parte delle colonne: la migrazione crea la tabella con un altro nome, copia le righe, poi sostituisce la precedente. Le colonne, gli indici, i trigger e le chiavi esterne che l'entità non conosce vengono mantenuti.

- **`-- eyrie: foreign-keys-off`,** all'inizio di un file di questo tipo, disattiva le chiavi esterne durante l'esecuzione. Altrimenti SQLite eliminerebbe le righe che fanno riferimento alla tabella. Vengono controllate alla fine: una riga che non fa riferimento a nulla annulla la migrazione. Mantieni questa riga, e aggiungila ai tuoi file che eliminano una tabella.
- **Un vincolo che Eyrie non scrive,** come `CHECK`, viene segnalato, e le istruzioni restano in un commento: completale.
- **Le tabelle di un altro strumento,** come [Doctrine](doctrine.md), vengono convertite allo stesso modo. Le loro date sono lette nel fuso orario di PHP.
