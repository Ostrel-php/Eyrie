---
title: Symfony
description: Usare Eyrie in un'applicazione Symfony, con il riscaldamento della cache, un comando di lint e un pannello del profiler.
source_blob: db2b1f348256
---

Eyrie include un bundle Symfony, per Symfony 8.2 e successivi.

## Installazione

Eyrie ha un proprio repository di ricette [Symfony Flex][flex], dato che le ricette contribuite di Symfony accettano solo pacchetti con licenza MIT o BSD. Dichiaralo una volta nel `composer.json` della tua applicazione. Se ha già una lista `endpoint`, per Ostrel per esempio, aggiungi a essa il primo indirizzo:

```json
{
    "extra": {
        "symfony": {
            "endpoint": [
                "https://api.github.com/repos/Ostrel-php/eyrie-recipes/contents/index.json",
                "flex://defaults"
            ]
        }
    }
}
```

Poi installa Eyrie:

```bash
composer require ostrel-php/eyrie
```

La ricetta registra il bundle, crea `config/packages/eyrie.yaml` con ogni opzione, e mostra in `.env` come definire `DATABASE_URL`.

### Senza Flex

Registra il bundle in `config/bundles.php`:

```php
return [
    // ...
    Eyrie\Bridge\Symfony\EyrieBundle::class => ['all' => true],
];
```

### Configurazione

Per impostazione predefinita, Eyrie si connette al database PostgreSQL, [MySQL](mysql.md), MariaDB o [SQLite](sqlite.md) di `DATABASE_URL`. Ogni chiave è facoltativa; i valori qui sotto sono quelli predefiniti, a parte gli esempi di `url`, `ignored_tables` e `ignored_columns`:

```yaml
# config/packages/eyrie.yaml
eyrie:
    url: '%env(EYRIE_DATABASE_URL)%'             # default: '%env(resolve:DATABASE_URL)%'
    persistent: false                            # true: keeps the connection of each php-fpm process
    paths: ['%kernel.project_dir%/src']          # the entities, and the queries to warm up and lint
    migrations: '%kernel.project_dir%/migrations' # directory of the SQL migrations
    ignored_tables: ['messenger_*']              # default: []
    ignored_columns: ['users.legacy_code']       # default: []
    functions: '%kernel.project_dir%/database'   # functions and procedures, one .sql file each
    ignored_functions: []
```

- **`paths`** è dove il riscaldamento della cache ed `eyrie:lint` cercano le query, e anche dove le migrazioni ed `eyrie:schema:check` trovano le entità. Un'entità al di fuori di questi percorsi è invisibile per le migrazioni: la sua tabella non viene mai creata.
- **`url`** accetta URL `postgresql://`, `mysql://`, `mariadb://` e `sqlite://`. La sua query string viene ignorata, a parte il rilevamento di MariaDB tramite `serverVersion`: opzioni come `?sslmode=require` o `?charset=utf8` di un `DATABASE_URL` di Doctrine non hanno alcun effetto. Vedi [URL di connessione](configuration.md#url-di-connessione).

`bin/console config:dump-reference eyrie` stampa ogni chiave con la sua descrizione. Il [riferimento della configurazione](configuration.md#bundle-symfony) fornisce i loro tipi e valori predefiniti.

## Usare il database

Inietta `Eyrie\Database` dove ti serve:

```php
use Eyrie\Database;

final readonly class UserRepository
{
    public function __construct(private Database $db)
    {
    }

    /** @return list<User> */
    public function adults(): array
    {
        return $this->db->from(User::class)->where(fn(User $u) => $u->age >= 18)->toList();
    }
}
```

Il servizio non conserva alcuno stato legato a una richiesta: è sicuro nella modalità worker di FrankenPHP.

## Filtrare in base all'utente corrente

Il [tenant](soft-delete-and-tenants.md#tenant) e i [filtri](queries.md#filtri-per-ogni-query) dipendono dalla richiesta: costruisci il database della richiesta quando serve, a partire dall'utente corrente, invece di memorizzarlo in un servizio.

```php
use Eyrie\Database;
use App\Entity\User;
use Symfony\Bundle\SecurityBundle\Security;

final readonly class TenantDatabase
{
    public function __construct(private Database $db, private Security $security)
    {
    }

    public function get(): Database
    {
        $user = $this->security->getUser();
        if (!$user instanceof User) { // getUser() returns a UserInterface, or null when nobody is logged in
            throw new \LogicException('No user of the application is logged in');
        }

        return $this->db->forTenant($user->tenant);
    }
}
```

`forTenant()` lancia `Eyrie\Exception\InvalidArgumentException` quando l'oggetto non è né un'entità né un valore salvato come intero o testo, come un `Uuid` o una backed enum. Ogni chiamata restituisce una nuova copia, che condivide la connessione: nulla passa da una richiesta all'altra in modalità worker.

## Cache e ambienti

- Le query tradotte vengono salvate in `var/cache/<env>/eyrie`.
- `autoReload` segue `kernel.debug`. In debug, una query viene tradotta di nuovo quando il suo file cambia. Altrimenti la cache è considerata affidabile, e viene svuotata con la cache di Symfony (`cache:clear`).
- `cache:warmup`, eseguito da `cache:clear`, traduce ogni query di `paths`: la prima richiesta non ne paga il costo. Una query che non può essere tradotta viene saltata senza far fallire il riscaldamento: `eyrie:lint` la segnala.
- Il riscaldamento non apre la connessione: viene eseguito quando l'immagine di un container viene costruita, senza database.

## Verificare le query

`bin/console eyrie:lint` traduce ogni query di `paths` ed elenca quelle che non possono essere tradotte, con il loro file e la loro riga. Non scrive nulla nella cache, e termina con un codice diverso da zero quando ne trova una: eseguilo in CI.

## Profiler

In debug, il web profiler mostra un pannello Eyrie: le istruzioni della richiesta con i loro parametri e il loro tempo, e quante closure di query sono state trovate in memoria, trovate nella cache su file, o tradotte. Fuori dal debug, nessuna istruzione viene registrata.

Il bundle non ha alcuna opzione per un tuo [`QueryLogger`](../api/extension.md#querylogger).

## Migrazioni

`eyrie:migrations:generate`, `eyrie:migrations:run`, `eyrie:migrations:status` ed `eyrie:schema:check` gestiscono le tabelle delle entità: vedi [Migrazioni](migrations.md).

Il bundle registra anche `Eyrie\Schema\Migrations` come servizio, costruito a partire dalla configurazione sopra. Iniettalo per eseguire le migrazioni da PHP, in uno script di deploy o in un test:

```php
use Eyrie\Schema\Migrations;

final readonly class Deployer
{
    public function __construct(private Migrations $migrations)
    {
    }

    /** @return list<string> the migrations that were run */
    public function migrate(): array
    {
        return $this->migrations->run();
    }
}
```

Il servizio `Database` è disponibile anche come servizio pubblico `eyrie`, un alias di `Eyrie\Database`.

[flex]: https://symfony.com/doc/current/setup/flex.html
