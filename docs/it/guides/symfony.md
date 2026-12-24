---
title: Symfony
description: Usa Eyrie in un'applicazione Symfony, con il riscaldamento della cache, un comando di lint e un pannello nel profiler.
source_blob: 6d8ec5825c91
---

Eyrie include un bundle Symfony, per Symfony 8.2 e versioni successive.

## Installazione

Eyrie ha un proprio repository di ricette [Symfony Flex][flex], perché le ricette contribuite di Symfony accettano solo pacchetti con licenza MIT o BSD. Dichiaralo una volta nel `composer.json` della tua applicazione. Se ha già un elenco `endpoint`, per Ostrel ad esempio, aggiungi il primo indirizzo:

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

La ricetta registra il bundle, crea `config/packages/eyrie.yaml` con tutte le opzioni e mostra in `.env` come definire `DATABASE_URL`.

### Senza Flex

Registra il bundle in `config/bundles.php`:

```php
return [
    // ...
    Eyrie\Bridge\Symfony\EyrieBundle::class => ['all' => true],
];
```

### Configurazione

Per impostazione predefinita, Eyrie si connette al database PostgreSQL, [MySQL](mysql.md), MariaDB o [SQLite](sqlite.md) di `DATABASE_URL`. Per usarne un altro, o per cambiare dove vengono cercate le query:

```yaml
# config/packages/eyrie.yaml
eyrie:
    url: '%env(EYRIE_DATABASE_URL)%'   # default: '%env(DATABASE_URL)%'
    persistent: false                  # true: keeps the connection on php-fpm
    paths: ['%kernel.project_dir%/src'] # where the warm-up searches the queries
    migrations: '%kernel.project_dir%/migrations'
    ignored_tables: ['messenger_*']
    ignored_columns: ['users.legacy_code']
    functions: '%kernel.project_dir%/database'
    ignored_functions: []
```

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

Il [tenant](queries.md#soft-delete-e-tenant) e i [filtri](queries.md#filtri-per-ogni-query) dipendono dalla richiesta: costruisci il database della richiesta quando serve, a partire dall'utente corrente, invece di conservarlo in un servizio.

```php
use Eyrie\Database;
use Symfony\Bundle\SecurityBundle\Security;

final readonly class TenantDatabase
{
    public function __construct(private Database $db, private Security $security)
    {
    }

    public function get(): Database
    {
        $user = $this->security->getUser() ?? throw new \LogicException('No user is logged in');

        return $this->db->forTenant($user->tenant);
    }
}
```

Ogni chiamata restituisce una nuova copia, che condivide la connessione: nulla passa da una richiesta alla successiva in modalità worker.

## Cache e ambienti

- Le query tradotte vengono salvate in `var/cache/<env>/eyrie`.
- In debug, una query viene tradotta di nuovo quando il suo file cambia. Altrimenti la cache viene considerata affidabile, e viene svuotata insieme alla cache di Symfony.
- `cache:warmup`, eseguito da `cache:clear`, traduce tutte le query di `paths`: la prima richiesta non ne paga il costo.

## Verificare le query

`bin/console eyrie:lint` traduce tutte le query di `paths` ed elenca quelle che non possono essere tradotte, con il loro file e la loro riga. Fallisce quando ne trova una: eseguilo in CI.

## Profiler

In debug, il profiler web mostra un pannello Eyrie: gli statement della richiesta con i loro parametri e il loro tempo, e quante closure di query sono state trovate in memoria, trovate nella cache su file, o tradotte.

## Migrazioni

`eyrie:migrations:generate`, `eyrie:migrations:run`, `eyrie:migrations:status` e `eyrie:schema:check` gestiscono le tabelle delle entità: vedi [Migrazioni](migrations.md).

[flex]: https://symfony.com/doc/current/setup/flex.html
