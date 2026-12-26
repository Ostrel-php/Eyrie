---
title: Per iniziare
description: Installa Eyrie, mappa un'entità, crea la sua tabella, inserisci una riga e scrivi una prima query.
source_blob: 82355b056b46
---

Questa pagina costruisce un piccolo progetto da zero: installa Eyrie, mappa una classe su una tabella, crea la tabella, inserisce una riga, poi la interroga. Seguiti nell'ordine, tutti i passaggi funzionano così come sono scritti. Gli esempi usano PostgreSQL; le guide [MySQL](guides/mysql.md) e [SQLite](guides/sqlite.md) indicano le differenze degli altri database.

:::note
Eyrie segue il versionamento semantico dalla 1.0: una versione minore o di correzione non rompe l'API pubblica. Se vieni dalla 0.12, leggi la [guida all'aggiornamento](guides/upgrading.md).
:::

## Requisiti

- PHP 8.4.28 o superiore sul ramo 8.4, 8.5.13 o superiore sul ramo 8.5, oppure PHP 8.6
- PostgreSQL con l'estensione `pdo_pgsql`, [MySQL](guides/mysql.md) 8.4 o MariaDB 10.11 con `pdo_mysql`, o [SQLite](guides/sqlite.md) 3.40 con `pdo_sqlite`
- L'estensione `mbstring`

## Installazione

```bash
composer require ostrel-php/eyrie
```

In un'applicazione Symfony o Laravel, segui la guida [Symfony](guides/symfony.md) o [Laravel](guides/laravel.md) invece di creare l'oggetto `Database` qui sotto: è il framework a crearlo per te, e fornisce i comandi come `bin/console eyrie:...` o `php artisan eyrie:...`.

Le entità devono essere caricate dall'autoloader di Composer: Eyrie le trova tramite il nome della classe. Questa pagina le mette in `src/`, sotto il namespace `App\`. Se il tuo `composer.json` non ha ancora una sezione `autoload`, aggiungine una, poi esegui `composer dump-autoload`:

```json
{
    "autoload": {
        "psr-4": {
            "App\\": "src/"
        }
    }
}
```

Alla fine di questa pagina, il progetto contiene questi file:

```
composer.json
bootstrap.php            creates the Database object
eyrie.php                configures the migration commands
index.php                your code
src/Entity/User.php
src/Entity/UserStatus.php
migrations/              the SQL migrations, generated
var/eyrie/               the cache of the translated queries, generated
```

## Mappare un'entità

Un'entità è una classe con l'attributo `#[Entity]`. Le sue proprietà vengono mappate su colonne con il nome in snake case: `createdAt` viene letta da `created_at`.

```php
<?php

// src/Entity/User.php
namespace App\Entity;

use Eyrie\Mapping\Column;
use Eyrie\Mapping\Entity;

#[Entity(table: 'users')]
final class User
{
    public private(set) int $id;

    public function __construct(
        public string $email,
        public int $age,
        public UserStatus $status,
        public ?string $nickname,
        #[Column(name: 'registered_at')]
        public \DateTimeImmutable $createdAt,
    ) {}
}
```

Lo stato è una backed enum. Eyrie salva il valore dei suoi casi, qui una stringa, e lo riconverte nel caso quando legge la riga:

```php
<?php

// src/Entity/UserStatus.php
namespace App\Entity;

enum UserStatus: string
{
    case Active = 'active';
    case Banned = 'banned';
}
```

- Senza `table`, il nome della tabella è il nome della classe in snake case: `OrderLine` legge la tabella `order_line`.
- `#[Column(name: ...)]` imposta il nome di una colonna che non segue la convenzione.
- La chiave primaria è la proprietà `id`, a meno che altre proprietà abbiano l'attributo `#[PrimaryKey]`.
- L'`id` viene generato dal database. È dichiarato fuori dal costruttore, con la visibilità asimmetrica di PHP 8.4: il tuo codice può leggerlo, ed Eyrie lo assegna dopo l'inserimento.
- Ogni proprietà non statica viene mappata, tranne una proprietà con l'attributo `#[NotMapped]` e una proprietà virtuale (una proprietà con hook che non memorizza alcun valore, come `public string $label { get => ...; }`).
- I tipi principali sono `int`, `float`, `bool`, `string`, `array` (salvato come JSON), `\DateTimeImmutable` e le backed enum. Un tipo nullable, come `?string`, mappa una colonna nullable. Gli oggetti valore, come una classe `Uuid` o `Money`, sono descritti in [Tipi delle proprietà](guides/types.md).

Eyrie crea le entità che legge senza chiamarne il costruttore, poi ne assegna le proprietà: le proprietà readonly e private sono supportate.

## Creare l'oggetto database

`Database` è il punto di ingresso di Eyrie. Riceve una connessione e una directory di cache, in cui vengono salvate le query tradotte. Crealo in un file richiesto dal resto del codice:

```php
<?php

// bootstrap.php
use Eyrie\Database;

require_once __DIR__.'/vendor/autoload.php';

return new Database(
    new \PDO('pgsql:host=localhost;dbname=app', 'app', 'secret'),
    __DIR__.'/var/eyrie',
);
```

`Database` non conserva alcuno stato legato a una richiesta: crealo una sola volta per processo, anche in modalità worker.

Eyrie si basa sul fatto che PDO lanci una `\PDOException` quando il database rifiuta un'istruzione. È la modalità di errore predefinita di PDO da PHP 8.0 (`PDO::ERRMODE_EXCEPTION`): non modificarla.

### Opzioni del costruttore

| Argomento | Predefinito | Descrizione |
|---|---|---|
| `pdo` | obbligatorio | Un oggetto `\PDO`, o una closure che ne restituisce uno. Con una closure, la connessione viene aperta dalla prima istruzione, e riaperta in un worker di lunga durata quando il database l'ha chiusa. Vedi [Cache e runtime](guides/runtimes.md#modalità-worker). |
| `cacheDir` | obbligatorio | La directory delle query tradotte, creata se non esiste. Svuotala a ogni deploy, poi riscaldala: vedi [Cache e runtime](guides/runtimes.md#riscaldare-la-cache). |
| `autoReload` | `true` | Verifica la data di modifica dei file sorgente, e traduce di nuovo una closure quando il suo file è cambiato. Impostalo a `false` in produzione. |
| `logger` | `null` | Un `Eyrie\QueryLogger`, che riceve ogni istruzione con i suoi parametri e la sua durata. |
| `driver` | `null` | Il database, necessario solo con una closure, dato che la connessione non è ancora aperta: `pgsql` (predefinito), `mysql`, `mariadb` o `sqlite`. Con un oggetto `\PDO`, il driver viene letto da esso, e un valore diverso lancia una `Eyrie\Exception\InvalidArgumentException`. |

Ogni metodo di `Database` è descritto nel [riferimento dell'API](api/database.md).

## Creare la tabella

Eyrie scrive la tabella come migrazione SQL, a partire dalle entità. I comandi di migrazione vengono eseguiti da `vendor/bin/eyrie`, che richiede il componente console di Symfony e un file `eyrie.php`.

`eyrie.php` restituisce un oggetto `Eyrie\Schema\Migrations`: il database, la directory delle migrazioni e le directory delle entità:

```php
<?php

// eyrie.php
use Eyrie\Schema\Migrations;

$db = require __DIR__.'/bootstrap.php';

return new Migrations($db, __DIR__.'/migrations', [__DIR__.'/src']);
```

`vendor/bin/eyrie` legge `eyrie.php` nella directory corrente: esegui i comandi dalla directory che lo contiene, qui la radice del progetto.

```bash
composer require symfony/console
vendor/bin/eyrie migrations:generate create_users
vendor/bin/eyrie migrations:run
```

Il primo comando scrive un file come `migrations/20261224101558_create_users.sql`, da rivedere e da committare insieme al codice:

```sql
-- Generated by Eyrie from the entities: review it before running it.

CREATE TABLE "users" (
    "id" BIGINT GENERATED BY DEFAULT AS IDENTITY PRIMARY KEY,
    "email" TEXT NOT NULL,
    "age" BIGINT NOT NULL,
    "status" TEXT NOT NULL,
    "nickname" TEXT,
    "registered_at" TIMESTAMPTZ NOT NULL
);
```

Il secondo lo esegue. La guida [Migrazioni](guides/migrations.md) descrive gli altri comandi e opzioni, e come adottare un database esistente.

## Inserire una riga

`insert()` scrive l'entità immediatamente. Dopo la chiamata, l'`id` generato dal database viene assegnato all'entità:

```php
<?php

// index.php
use App\Entity\User;
use App\Entity\UserStatus;

$db = require __DIR__.'/bootstrap.php';

$user = new User('ada@example.com', 36, UserStatus::Active, null, new \DateTimeImmutable());
$db->insert($user);      // INSERT INTO "users" (...) VALUES (...) RETURNING "id"

echo $user->id;          // 1
```

Non esistono né unit of work né `flush()`: ogni metodo di scrittura esegue le sue istruzioni quando viene chiamato. La guida [Scrivere dati](guides/writes.md) tratta aggiornamenti, eliminazioni e transazioni.

## Una prima query

Aggiungi la query a `index.php`:

```php
$min = 18;

$adults = $db->from(User::class)
    ->where(fn(User $u) => $u->age >= $min)
    ->orderBy(fn(User $u) => $u->email)
    ->toList();
```

`toList()` restituisce una lista di oggetti `User`. La closure non viene mai chiamata: Eyrie ne legge il codice, lo traduce in SQL, e invia il valore di `$min` come parametro. [Come funziona Eyrie](guides/concepts.md) spiega questa traduzione, e quando avviene.

Per vedere l'SQL generato senza eseguirlo, chiama `toSql()`. Restituisce l'SQL e la lista dei suoi parametri:

```php
[$sql, $parameters] = $db->from(User::class)
    ->where(fn(User $u) => $u->age >= $min)
    ->toSql();

// $sql:        SELECT t0."id", t0."email", t0."age", t0."status", t0."nickname", t0."registered_at" FROM "users" t0 WHERE (t0."age" >= ?)
// $parameters: [18]
```

Una closure che non può essere tradotta, come una che chiama un metodo dell'entità, lancia una `Eyrie\Exception\UntranslatableExpression` con il suo file e la sua riga. Le [Regole di traduzione](guides/translation.md) elencano ciò che una closure può contenere.

## Prossimi passi

Inizia da qui:

- [Come funziona Eyrie](guides/concepts.md): la traduzione delle closure, la cache, quando vengono eseguite le query, le scritture e il caricamento.

Guide:

- [Scrivere query](guides/queries.md): filtri, ordinamento, paginazione, proiezioni, raggruppamento e lock.
- [Regole di traduzione](guides/translation.md): gli operatori e le funzioni che una closure può usare.
- [Relazioni](guides/relations.md): mappare, navigare e caricare le relazioni.
- [Scrivere dati](guides/writes.md): inserimento, aggiornamento, eliminazione, upsert, tracciamento delle modifiche e transazioni.
- [Soft delete e tenant](guides/soft-delete-and-tenants.md): nascondere le righe eliminate, e isolare le righe di ogni tenant.
- [Tipi delle proprietà](guides/types.md): JSON, oggetti valore e tipi personalizzati.
- [Migrazioni](guides/migrations.md): creare e modificare le tabelle a partire dalle entità, e verificare il database nella CI.
- [Funzioni e trigger](guides/database.md): conservare il codice del database insieme all'applicazione.
- [Cache e runtime](guides/runtimes.md): php-fpm, FrankenPHP, modalità worker e riscaldamento della cache.
- [Test](guides/testing.md): testare il codice che usa Eyrie.
- [MySQL e MariaDB](guides/mysql.md) e [SQLite](guides/sqlite.md): le differenze di questi database.
- [Strumenti di qualità del codice](guides/code-tools.md): PHPStan, PHP-CS-Fixer e Rector.
- [Venire da Doctrine](guides/doctrine.md): convertire un'applicazione da Doctrine.
- [Eyrie vs Doctrine](guides/eyrie-vs-doctrine.md): i due ORM a confronto, funzionalità per funzionalità, con misurazioni.
- [Errori e risoluzione dei problemi](guides/errors.md): le eccezioni di Eyrie, e come risolverle.
- [Riferimento della configurazione](guides/configuration.md): ogni opzione, con e senza framework.
- [Aggiornamento](guides/upgrading.md): le modifiche da apportare tra due versioni.

Integrazioni:

- [Symfony](guides/symfony.md), [Laravel](guides/laravel.md) e [Ostrel](guides/ostrel.md): usare Eyrie nel tuo framework.

Riferimento:

- [Riferimento dell'API](api/index.md): ogni classe e metodo pubblico di Eyrie.
