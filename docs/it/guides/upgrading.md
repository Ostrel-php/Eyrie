---
title: Aggiornamento
description: "Cosa fare dopo ogni aggiornamento di Eyrie, e le modifiche da verificare quando si aggiorna dalla 0.12."
source_blob: be84e19f4352
---

Questa pagina indica cosa fare dopo aver aggiornato Eyrie, ed elenca le modifiche che possono richiedere un cambiamento nel tuo codice. Il [changelog][changelog] elenca ogni modifica di ogni versione.

## Dopo ogni aggiornamento

1. **Leggi il changelog** di ogni versione tra la tua e la nuova. Le modifiche che possono rompere il tuo codice si trovano in "Changed" e "Removed", con la modifica da apportare.
2. **Svuota e riscalda la cache** delle query tradotte. Il formato dei file compilati può cambiare in qualsiasi versione, e una nuova versione può tradurre una closure in modo diverso.
   - Symfony: `bin/console cache:clear`, che riscalda anche la cache.
   - Laravel: `php artisan optimize:clear`, poi `php artisan optimize`.
   - Senza framework: elimina i file della directory di cache, poi chiama `$db->warm()`: vedi [Cache e runtime](runtimes.md#senza-framework).
3. **Verifica le query e lo schema** in CI: `eyrie:lint` (Symfony) o `eyrie:warm` (Laravel), poi `eyrie:schema:check`. Una nuova versione può indicizzare o tipizzare una colonna in modo diverso: quando `eyrie:schema:check` fallisce, genera una migrazione e rivedila. Vedi [Migrazioni](migrations.md).

## Regole di compatibilità

L'API pubblica è ciò che la documentazione descrive, elencato nell'[ADR 0014][adr-0014]. Le classi e i metodi marcati `@internal` non ne fanno parte, così come l'SQL generato, il contenuto della directory di cache, il pannello del profiler e i messaggi di errore.

- **Prima della 1.0,** una versione minore, come la 0.13, può rompere l'API pubblica. Ogni rottura è elencata nel changelog in "Changed" o "Removed".
- **Dalla 1.0,** una versione minore o patch non rompe nulla. Una funzionalità viene deprecata per almeno una versione minore prima di essere rimossa in una versione maggiore, e ogni versione maggiore è accompagnata da un file `UPGRADE-x.0.md`.

Per restare su una versione minore prima della 1.0, richiedila con una tilde: `composer require ostrel-php/eyrie:~0.12.2` accetta 0.12.x e rifiuta 0.13.

## Dalla 0.12 alla versione successiva

Queste modifiche si trovano nella sezione `[Unreleased]` del changelog, e faranno parte della prossima versione.

### Eccezioni

Ogni eccezione che Eyrie lancia ora implementa `Eyrie\Exception\EyrieException`. Gli usi scorretti lanciano `Eyrie\Exception\LogicException` o `Eyrie\Exception\InvalidArgumentException`, che estendono `\LogicException` e `\InvalidArgumentException`.

- **I blocchi `catch` esistenti funzionano ancora:** `catch (\LogicException $e)` e `catch (\InvalidArgumentException $e)` catturano ancora queste eccezioni.
- **`catch (EyrieException $e)`** ora cattura ogni eccezione di Eyrie. Non cattura gli errori di PDO e del database, che restano `\PDOException`.
- **Un deadlock che annulla una transazione su MySQL** lancia `Eyrie\Exception\TransactionCancelledException`, che estende `\PDOException`.

Vedi [Errori](errors.md) e il [riferimento dell'API](../api/exceptions.md).

### Driver fornito a `new Database()`

`new Database()` ora lancia `Eyrie\Exception\InvalidArgumentException` quando il suo `driver` differisce da quello di un oggetto `PDO` fornito così com'è. In precedenza l'argomento veniva ignorato.

```php
use Eyrie\Database;

// throws now: the connection is PostgreSQL
new Database(\PDO::connect('pgsql:host=localhost;dbname=app'), __DIR__.'/var/eyrie', driver: 'mysql');

// with a PDO object, leave the driver out: it is read from the connection
new Database(\PDO::connect('pgsql:host=localhost;dbname=app'), __DIR__.'/var/eyrie');
```

Con una closure, nulla cambia: il driver è ancora `pgsql` per impostazione predefinita, e una closure che apre una connessione di un altro driver lancia `Eyrie\Exception\LogicException` alla prima istruzione.

### Scritture di più entità in una transazione

`insert()`, `update()`, `delete()`, `softDelete()` e `restore()` con più entità, e `Tracker::save()`, vengono eseguiti in una transazione: tutte le entità vengono scritte, oppure nessuna. In precedenza, su PostgreSQL e MySQL, un errore in un'istruzione successiva poteva lasciare scritta una parte delle entità.

- Il codice che catturava l'errore per mantenere le entità già scritte deve ora scriverle una chiamata alla volta.
- All'interno della tua `$db->transaction()`, le scritture usano un savepoint: il comportamento della tua transazione non cambia.

Vedi [Scrivere dati](writes.md#transazioni).

### Costruttori interni

I costruttori di `Query` e `Tracker`, e `UntranslatableExpression::at()`, sono interni. Crea una query con `$db->from()` e un tracker con `$db->track()`. Il codice che chiamava `new Query(...)` o `new Tracker(...)` deve usare questi metodi.

### `wherePath()` con un operatore sconosciuto

`wherePath()` con un operatore che non esiste lancia `Eyrie\Exception\InvalidArgumentException`. In precedenza lanciava un `\UnhandledMatchError`. Sostituisci un eventuale `catch (\UnhandledMatchError $e)` che lo circonda.

## All'interno della 0.12

Le versioni 0.12.0 e 0.12.1 sono state ritirate: i loro tag puntavano a commit rimossi dalla cronologia. La 0.12.2 contiene lo stesso codice della 0.12.1. Richiedi `~0.12.2`.

Dalla 0.11, le versioni 0.12 hanno modificato questi comportamenti:

- **`upsert()` e `insertMissing()` rifiutano un'entità con `#[SoftDelete]`,** la cui riga eliminata corrisponderebbe alla chiave. Anche una chiamata con una sola entità viene eseguita in una transazione.
- **Tenant:** i join di `orderByPath()`, `wherePath()`, dei filtri e degli `include()` filtrati hanno la condizione del tenant. `orderByPath()` o `wherePath()` attraverso un'entità filtrata lancia un'eccezione, come fa una closure. `link()` e `unlink()` rifiutano un'entità o una destinazione di un altro tenant.
- **MySQL e MariaDB:** `update()` di un'entità invariata con un `#[Tenant]` non lancia più `Eyrie\Exception\StaleEntityException` su una connessione aperta senza `ATTR_FOUND_ROWS`.
- **`Database::$compiler`** è interno, come la sua classe: solo le sue `stats` possono essere lette.
- **Le closure compilate sono cambiate:** svuota e riscalda la cache al deploy.

[adr-0014]: https://github.com/Ostrel-php/Eyrie/blob/main/docs/adr/0014-public-api-and-compatibility.md
[changelog]: https://github.com/Ostrel-php/Eyrie/blob/main/CHANGELOG.md
