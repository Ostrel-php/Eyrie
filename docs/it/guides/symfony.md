---
title: Symfony
description: Usare Eyrie in un'applicazione Symfony, con il riscaldamento della cache, un comando di lint e un pannello del profiler.
source_blob: ca70129dc1b9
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

Per impostazione predefinita, Eyrie si connette al database PostgreSQL, [MySQL](mysql.md), MariaDB o [SQLite](sqlite.md) di `DATABASE_URL`. Ogni chiave è facoltativa; i valori qui sotto sono quelli predefiniti, a parte gli esempi di `url`, `documents`, `ignored_tables` e `ignored_columns`:

```yaml
# config/packages/eyrie.yaml
eyrie:
    url: '%env(EYRIE_DATABASE_URL)%'             # default: '%env(resolve:DATABASE_URL)%'
    persistent: false                            # true: keeps the connection of each php-fpm process
    request_database: Eyrie\Database             # il database degli argomenti dei controller e di UniqueEntity
    documents: '%env(MONGODB_URL)%'              # predefinito: null, vedi Documenti di MongoDB più sotto
    request_documents: Eyrie\Document\DocumentStore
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
        $user = $this->security->getUser(); // null quando nessuno è autenticato

        return $user instanceof User ? $this->db->forTenant($user->tenant) : $this->db;
    }
}
```

Senza utente, è il database senza tenant: le pagine pubbliche funzionano, e una query su un'entità con `#[Tenant]` lancia un'eccezione, senza mai restituire le righe di tutti i tenant. `$user->tenant` deve essere caricato: il [provider `eyrie`](#autenticazione) carica la relazione contrassegnata con `#[Tenant]`.

`forTenant()` lancia `Eyrie\Exception\InvalidArgumentException` quando l'oggetto non è né un'entità né un valore salvato come intero o testo, come un `Uuid` o una backed enum. Ogni chiamata restituisce una nuova copia, che condivide la connessione: nulla passa da una richiesta all'altra in modalità worker.

## Entità nei controller

Un argomento di controller tipizzato con un'entità riceve quella indicata dalla rotta. La sua chiave primaria è il parametro della rotta con il nome dell'argomento, o `id`:

```php
use App\Entity\Post;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

#[Route('/posts/{id}')]
public function show(Post $post): Response
```

Un'altra proprietà si indica nella rotta, prima dell'argomento, con la [sintassi di Symfony][route-mapping]:

```php
#[Route('/blog/{slug:post}')]
public function read(Post $post): Response
```

Il `#[MapEntity]` di Eyrie indica un altro parametro, o più proprietà:

```php
use Eyrie\Bridge\Symfony\Attribute\MapEntity;

#[Route('/posts/{post_id}/comments/{id}')]
public function comment(#[MapEntity(id: 'post_id')] Post $post, Comment $comment): Response

#[Route('/shops/{shop}/posts/{slug}')]
public function readInShop(#[MapEntity(mapping: ['shop' => 'shop', 'slug' => 'slug'])] Post $post): Response
```

- Un'entità non trovata dà un 404, il cui testo in sviluppo è il `message:` di `#[MapEntity]`. Un argomento che può essere nullo, `?Post $post`, riceve `null`.
- Il commento qui sopra viene letto con la propria chiave primaria: nulla verifica che appartenga all'articolo. Confrontali nel controller quando è importante.
- Un'entità la cui chiave primaria ha più colonne richiede un `mapping:`. Una relazione, come `shop` qui sopra, è data dalla chiave primaria della sua entità.
- Un tuo resolver per un'entità viene prima quando la rotta ha solo un `id`: ha una priorità di 0 per impostazione predefinita, e quello di Eyrie -10. Quando la rotta nomina l'argomento, come `{post}` o `{slug:post}`, o con `#[MapEntity]`, Eyrie viene prima, a 110.
- Le relazioni non vengono caricate, tranne quelle di `include:`, come `#[MapEntity(include: ['author', 'comments.author'])]`. Interroga l'entità nel controller quando serve una closure di [`include()`](relations.md#caricare-le-relazioni), per caricare una parte di una collezione.
- `#[MapEntity(disabled: true)]` lascia l'argomento agli altri resolver. Una classe che non è un'entità di Eyrie viene sempre lasciata a loro, come un'entità ancora mappata da Doctrine.

## Valori univoci

`#[UniqueEntity]` verifica, durante la [validazione][validation], che nessun'altra entità abbia lo stesso valore. Richiede `symfony/validator`:

```php
use Eyrie\Bridge\Symfony\Validator\UniqueEntity;
use Eyrie\Mapping\Entity;
use Eyrie\Mapping\Unique;

#[Entity(table: 'users')]
#[UniqueEntity(['email'], message: 'The address {{ value }} is already used.')]
final class User
{
    public private(set) int $id;

    #[Unique]
    public string $email;
}
```

Più proprietà sono univoche insieme: `#[UniqueEntity(['shop', 'slug'], errorPath: 'slug')]`. Un'entità con un `null` in una di esse è valida, a meno di `ignoreNull: false`. Un'entità letta dal database può mantenere il proprio valore: viene riconosciuta dalla sua chiave primaria, che per questo motivo il vincolo non può verificare.

La verifica legge le stesse righe della chiave univoca del database:

- quelle che un [filtro](queries.md#filtri-per-ogni-query) nasconde;
- quelle eliminate con un [`#[SoftDelete]`](soft-delete-and-tenants.md#soft-delete), a meno che il `#[Unique]` le escluda, con `where: 'deleted_at IS NULL'`;
- nel tenant della richiesta, o in tutti i tenant con `allTenants: true`.

Mantieni il [`#[Unique]`](migrations.md#descrivere-le-tabelle) del database: due richieste possono eseguire la verifica nello stesso momento, prima che una delle due scriva.

## Autenticazione

Il provider `eyrie` carica gli utenti da un'entità che implementa `UserInterface`, e `PasswordAuthenticatedUserInterface` quando ha una password. Richiede `symfony/security-bundle`:

```yaml
# config/packages/security.yaml
security:
    password_hashers:
        App\Entity\User: auto
    providers:
        users:
            eyrie:
                class: App\Entity\User
                property: email               # ciò che restituisce getUserIdentifier()
                password_property: password   # facoltativo
```

- Con una sessione, l'utente viene riletto a ogni richiesta, per chiave primaria.
- `password_property` indica la proprietà che contiene l'hash. Quando cambia l'algoritmo o il suo costo, Symfony ricalcola l'hash della password all'accesso successivo, ed Eyrie scrive solo questa colonna. Senza di essa, o quando la proprietà è `readonly`, viene mantenuto l'hash precedente: dichiarala `private(set)`.
- L'utente viene caricato con la relazione contrassegnata con `#[Tenant]`, e nessun'altra. Un'entità con il proprio `__serialize()` deve mantenere la sua chiave primaria nella sessione.
- Il provider legge gli utenti di **tutti i tenant**, poiché di solito il tenant deriva dall'utente. `property` deve quindi essere univoca tra tutti: due utenti trovati lanciano una `Eyrie\Exception\LogicException`. Metti un `#[Unique]` solo su questa proprietà, che `eyrie:schema:check` segnala perché non contiene il tenant, e `#[UniqueEntity(['email'], allTenants: true)]`. Quando un indirizzo può essere usato da più tenant, scrivi un [provider tuo][user-provider], che trovi prima il tenant, per esempio dall'host.

## Il database di una richiesta

`#[MapEntity]` e `#[UniqueEntity]` leggono il servizio `Eyrie\Database`. Un'entità con un [`#[Tenant]`](soft-delete-and-tenants.md#tenant) vi lancia un'eccezione, perché il tenant non è scelto. Fornisci loro il database della richiesta, qui quello del `TenantDatabase` [visto sopra](#filtrare-in-base-allutente-corrente):

```yaml
# config/services.yaml
services:
    app.request_database:
        class: Eyrie\Database
        factory: ['@App\TenantDatabase', 'get']
        shared: false   # uno per ogni utilizzo: mai conservato per la richiesta successiva

# config/packages/eyrie.yaml
eyrie:
    request_database: app.request_database
```

Un articolo di un altro tenant è allora un 404, e un indirizzo è univoco nel suo tenant. I [filtri](queries.md#filtri-per-ogni-query) di `filtered()` nascondono allo stesso modo le entità degli argomenti; `#[UniqueEntity]` legge le righe che nascondono.

## Entità nei form

Un `ChoiceType` elenca entità, senza un tipo proprio:

```php
$builder->add('category', ChoiceType::class, [
    'choices' => $this->db->from(Category::class)->orderBy(fn(Category $c) => $c->name)->toList(),
    'choice_value' => 'id',
    'choice_label' => 'name',
]);
```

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

## Documenti di MongoDB

Il [mapper di documenti](documents.md), ancora sperimentale, ha la sua connessione. Il suo URL nomina il database:

```yaml
# config/packages/eyrie.yaml
eyrie:
    documents: '%env(MONGODB_URL)%'   # mongodb://user:password@mongodb:27017/shop?replicaSet=rs0
```

Inietta `Eyrie\Document\DocumentStore` dove ti serve. Un'applicazione che usa solo MongoDB non deve definire `DATABASE_URL`.

Ciò che questa pagina descrive per le entità vale anche per i documenti:

- `#[MapEntity]`, `#[UniqueEntity]` e il provider `eyrie` leggono l'attributo della classe, `#[Entity]` o `#[Document]`, per scegliere il database. `request_documents` è l'equivalente di `request_database`, con un servizio della classe `Eyrie\Document\DocumentStore`.
- `cache:warmup`, `eyrie:lint` e il pannello del profiler includono le query sui documenti.
- `eyrie:indexes:check` e `eyrie:indexes:create` sostituiscono le migrazioni: vedi [Indici](documents.md#indici).

L'utente e la password dell'URL sono quelli del database che nomina. Quando sono definiti in `admin`, come nell'immagine Docker di MongoDB, aggiungi `authSource=admin` alle sue opzioni.

[flex]: https://symfony.com/doc/current/setup/flex.html
[route-mapping]: https://symfony.com/doc/current/routing.html#parameter-conversion
[validation]: https://symfony.com/doc/current/validation.html
[user-provider]: https://symfony.com/doc/current/security/user_providers.html#creating-a-custom-user-provider
