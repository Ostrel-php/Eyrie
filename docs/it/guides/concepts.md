---
title: Come funziona Eyrie
description: Come Eyrie traduce le closure, le mette in cache, esegue le query, scrive le entità, carica le relazioni e gestisce la connessione.
source_blob: bed2fe853a2f
---

Questa pagina spiega in un unico posto le idee alla base di Eyrie. Le altre guide si basano su di esse: leggila una volta, poi tornaci quando un comportamento ti sorprende.

## Le closure vengono tradotte, mai eseguite

Una query è costruita a partire da closure, come `fn(User $u) => $u->age >= $min`. Eyrie non le chiama mai. Legge il file sorgente di ogni closure, ne analizza il codice e traduce l'espressione in SQL:

```php
use App\Entity\User;
use App\Entity\UserStatus;
use Eyrie\Database;

/** @var Database $db */
$min = 18;

$adults = $db->from(User::class)
    ->where(fn(User $u) => $u->age >= $min)
    ->toList();
// SELECT t0."id", ... FROM "users" t0 WHERE (t0."age" >= ?)   parameters: [18]
```

L'entità `User` e l'enum `UserStatus` sono definite in [Per iniziare](../getting-started.md#mappare-unentità).

- Le parti dell'espressione che leggono l'entità (`$u->age`) diventano SQL.
- Le parti che non la leggono (`$min`, `$this->limit`, `new \DateTimeImmutable('-30 days')`, una costante) vengono calcolate in PHP quando la query viene eseguita, e inviate come parametri. Un valore non viene mai scritto nell'SQL, quindi l'SQL tradotto non cambia da una chiamata all'altra.
- Un'espressione che non ha equivalente SQL, come una chiamata a un metodo dell'entità, lancia una `Eyrie\Exception\UntranslatableExpression`, con l'espressione, il suo file e la sua riga. Nulla viene valutato in memoria al suo posto: una query o viene eseguita nel database, o fallisce.

Le [Regole di traduzione](translation.md) elencano gli operatori e le funzioni che una closure può usare.

### Quando avviene la traduzione

Costruire una query (`where()`, `orderBy()`, `select()`...) memorizza soltanto le closure. Queste vengono tradotte:

- quando la query viene eseguita per la prima volta, o quando viene chiamato su di essa `toSql()`;
- in anticipo, da `Database::warm()`, che il bundle Symfony esegue durante `cache:warmup` e il service provider Laravel durante `php artisan optimize` (vedi [Cache e runtime](runtimes.md#riscaldare-la-cache));
- senza eseguire l'applicazione, dalla [regola PHPStan](code-tools.md#phpstan) e dal comando `eyrie:lint` del bundle Symfony.

Esegui uno degli ultimi due in CI: una closure non traducibile viene così trovata prima della produzione.

## La cache

Tradurre una closure significa analizzarne il file sorgente: qualche millisecondo. Eyrie lo fa una sola volta per closure, poi conserva il risultato:

- in memoria, per tutta la durata del processo (la modalità worker lo riusa per ogni richiesta);
- come un file PHP per closure nella directory di cache fornita a `Database`, letto tramite opcache da ogni processo php-fpm.

Una closure è identificata dalla sua posizione nel codice sorgente: il suo file e le sue righe. PHP fornisce solo la riga di una closure, quindi due query sulla stessa riga non sempre possono essere distinte. Mettile su righe separate, o lascia che lo faccia [PHP-CS-Fixer o Rector](code-tools.md) ([limiti](translation.md#errori)).

Con `autoReload: true` (il valore predefinito), Eyrie verifica la data di modifica del file sorgente, e traduce di nuovo una closure quando il suo file è cambiato. In produzione, imposta `autoReload: false`, svuota la directory di cache a ogni deploy, poi riscaldala. La guida [Cache e runtime](runtimes.md) fornisce i dettagli per ogni runtime.

## Le query vengono eseguite solo da un metodo terminale

Ogni operatore restituisce una nuova `Query` e lascia invariata l'originale: una query può essere memorizzata, passata in giro ed estesa senza effetti collaterali.

```php
$active = $db->from(User::class)->where(fn(User $u) => $u->status === UserStatus::Active);
$adults = $active->where(fn(User $u) => $u->age >= 18);   // $active is unchanged
```

Nulla viene inviato al database finché non viene chiamato un metodo terminale:

| Metodo terminale | Esegue |
|---|---|
| `toList()`, `first()` | una `SELECT` delle righe, o della prima (`null` quando non ce n'è nessuna) |
| `foreach ($query as $row)` | una `SELECT` letta a blocchi di 1.000 righe |
| `count()`, `any()` | una `SELECT COUNT(*)`, o una `SELECT EXISTS (...)` |
| `sum()`, `average()`, `min()`, `max()` | un'aggregazione |
| `page()` | una pagina di righe, con i cursori della pagina successiva e di quella precedente |
| `delete()`, `update()`, `softDelete()` | una sola `DELETE` o `UPDATE` su insiemi di righe, senza caricare le righe |
| `groupBy(...)->toList()`, `->first()`, `->count()` | una query `GROUP BY` |

`toSql()` traduce la query e ne restituisce l'SQL e i parametri, senza eseguirla. Ogni metodo terminale esegue di nuovo la query: i risultati non vengono messi in cache. Il [riferimento dell'API](../api/query.md) descrive ogni metodo.

## Le scritture sono esplicite

Eyrie non ha una unit of work: caricare un'entità non la traccia, e non esiste `flush()`. Ogni metodo di scrittura esegue le sue istruzioni quando viene chiamato, e solo per le entità che riceve:

```php
$user->nickname = 'ada';
$db->update($user);            // UPDATE "users" SET ... WHERE "id" = ?
```

- `insert()`, `update()`, `delete()`, `softDelete()` e `restore()` ricevono una o più entità. Con più entità, le loro istruzioni vengono eseguite in un'unica transazione: ogni entità viene scritta, oppure nessuna. `upsert()` viene sempre eseguito in una transazione.
- `transaction()` raggruppa le tue chiamate: confermata (commit) quando la closure termina, annullata (rollback) quando lancia un'eccezione. Su MySQL e MariaDB, un deadlock lancia una `Eyrie\Exception\TransactionCancelledException`: esegui di nuovo l'intera closure.
- Il tracciamento delle modifiche è facoltativo: `$db->track($user)` cattura un'istantanea, e `save()` sul `Tracker` restituito scrive solo le colonne modificate da allora, in un'unica transazione.

La guida [Scrivere dati](writes.md) tratta ogni scrittura.

## Le relazioni vengono caricate esplicitamente

Eyrie non carica mai una relazione di sua iniziativa: non esiste il lazy loading, quindi nessuna query nascosta viene eseguita per ogni entità (il problema "N+1"). Una query carica le relazioni indicate da `include()`:

```php
// Order has a many-to-one relation $user, mapped as in the Relations guide
$orders = $db->from(Order::class)->include(fn(Order $o) => $o->user)->toList();
```

Una relazione che non è stata caricata resta non inizializzata, e leggerla lancia un `Error` di PHP ("must not be accessed before initialization"). La soluzione è aggiungere la relazione a `include()`. Vedi [Caricare le relazioni](relations.md#caricare-le-relazioni).

## Copie del database

Alcuni metodi di `Database` restituiscono una copia, e lasciano invariato l'originale:

- `filtered(...$filters)` aggiunge le condizioni di oggetti `Eyrie\Filter` a ogni query della copia ([Filtri per ogni query](queries.md#filtri-per-ogni-query));
- `forTenant($tenant)` legge e scrive solo le righe di un tenant, e `allTenants()` le righe di ogni tenant ([Soft delete e tenant](soft-delete-and-tenants.md)).

Una copia condivide con l'originale la connessione, la cache e lo stato della transazione: una scrittura tramite la copia, all'interno di `$db->transaction()`, fa parte di quella transazione.

## La connessione

`Database` riceve un oggetto `\PDO`, oppure una closure che ne restituisce uno:

- Un oggetto `\PDO` viene usato così com'è, e mai sostituito.
- Una closure viene chiamata dalla prima istruzione, quindi creare l'oggetto `Database` non richiede il database. In un worker di lunga durata, Eyrie verifica la connessione prima di un'istruzione che segue un secondo di inattività o un errore, e chiama di nuovo la closure quando la connessione è stata persa. Un'istruzione non viene mai eseguita due volte, e una transazione non prosegue mai su un'altra connessione: l'istruzione che ha perso la connessione lancia la sua `\PDOException`.

Con una closure, fornisci l'argomento `driver` quando il database non è PostgreSQL, dato che la connessione non è ancora aperta per determinarlo. Gli errori del database vengono lanciati come `\PDOException`; gli errori di Eyrie implementano `Eyrie\Exception\EyrieException` ([Errori e risoluzione dei problemi](errors.md)).
