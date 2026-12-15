---
title: Symfony
description: Usa Eyrie in un'applicazione Symfony, con il riscaldamento della cache, un comando di lint e un pannello nel profiler.
source_blob: 927135168b9b
---

Eyrie include un bundle Symfony, per Symfony 8.2 e versioni successive.

## Installazione

Registra il bundle in `config/bundles.php`:

```php
return [
    // ...
    Eyrie\Bridge\Symfony\EyrieBundle::class => ['all' => true],
];
```

Per impostazione predefinita, Eyrie si connette al database PostgreSQL di `DATABASE_URL`. Per usarne un altro, o per cambiare dove vengono cercate le query:

```yaml
# config/packages/eyrie.yaml
eyrie:
    url: '%env(EYRIE_DATABASE_URL)%'   # default: '%env(DATABASE_URL)%'
    paths: ['%kernel.project_dir%/src'] # where the warm-up searches the queries
    migrations: '%kernel.project_dir%/migrations'
    ignored_tables: ['messenger_*']
    ignored_columns: ['users.legacy_code']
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
