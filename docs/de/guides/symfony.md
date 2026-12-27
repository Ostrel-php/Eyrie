---
title: Symfony
description: Eyrie in einer Symfony-Anwendung verwenden, mit dem Aufwärmen des Caches, einem Lint-Befehl und einem Profiler-Panel.
source_blob: ca70129dc1b9
---

Eyrie liefert ein Symfony-Bundle für Symfony 8.2 und neuer mit.

## Installation

Eyrie hat sein eigenes Recipe-Repository für [Symfony Flex][flex], da die Contrib-Recipes von Symfony nur Pakete unter der MIT- oder BSD-Lizenz akzeptieren. Trage es einmal in der `composer.json` deiner Anwendung ein. Wenn sie bereits eine `endpoint`-Liste hat, etwa für Ostrel, füge die erste Adresse hinzu:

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

Installiere dann Eyrie:

```bash
composer require ostrel-php/eyrie
```

Das Recipe registriert das Bundle, erstellt `config/packages/eyrie.yaml` mit jeder Option und zeigt in `.env`, wie `DATABASE_URL` definiert wird.

### Ohne Flex

Registriere das Bundle in `config/bundles.php`:

```php
return [
    // ...
    Eyrie\Bridge\Symfony\EyrieBundle::class => ['all' => true],
];
```

### Konfiguration

Standardmäßig verbindet sich Eyrie mit der PostgreSQL-, [MySQL](mysql.md)-, MariaDB- oder [SQLite](sqlite.md)-Datenbank aus `DATABASE_URL`. Jeder Schlüssel ist optional; die folgenden Werte sind die Standardwerte, abgesehen von den Beispielen für `url`, `documents`, `ignored_tables` und `ignored_columns`:

```yaml
# config/packages/eyrie.yaml
eyrie:
    url: '%env(EYRIE_DATABASE_URL)%'             # default: '%env(resolve:DATABASE_URL)%'
    persistent: false                            # true: keeps the connection of each php-fpm process
    request_database: Eyrie\Database             # die Datenbank der Controller-Argumente und von UniqueEntity
    documents: '%env(MONGODB_URL)%'              # Standard: null, siehe Dokumente in MongoDB weiter unten
    request_documents: Eyrie\Document\DocumentStore
    paths: ['%kernel.project_dir%/src']          # the entities, and the queries to warm up and lint
    migrations: '%kernel.project_dir%/migrations' # directory of the SQL migrations
    ignored_tables: ['messenger_*']              # default: []
    ignored_columns: ['users.legacy_code']       # default: []
    functions: '%kernel.project_dir%/database'   # functions and procedures, one .sql file each
    ignored_functions: []
```

- **`paths`** ist der Ort, an dem das Aufwärmen des Caches und `eyrie:lint` die Abfragen suchen, und auch der Ort, an dem die Migrationen und `eyrie:schema:check` die Entitäten finden. Eine Entität außerhalb dieser Pfade ist für die Migrationen unsichtbar: Ihre Tabelle wird nie erstellt.
- **`url`** akzeptiert URLs mit `postgresql://`, `mysql://`, `mariadb://` und `sqlite://`. Ihr Query-String wird ignoriert, abgesehen von der Erkennung von MariaDB über `serverVersion`: Optionen wie `?sslmode=require` oder `?charset=utf8` einer Doctrine-`DATABASE_URL` haben keine Wirkung. Siehe [Verbindungs-URLs](configuration.md#verbindungs-urls).

`bin/console config:dump-reference eyrie` gibt jeden Schlüssel mit seiner Beschreibung aus. Die [Konfigurationsreferenz](configuration.md#symfony-bundle) nennt ihre Typen und Standardwerte.

## Die Datenbank verwenden

Injiziere `Eyrie\Database` dort, wo du es brauchst:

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

Der Service hält keinen an eine Anfrage gebundenen Zustand: Er ist im Worker-Modus von FrankenPHP sicher.

## Nach dem aktuellen Benutzer filtern

Der [Mandant](soft-delete-and-tenants.md#mandanten) und die [Filter](queries.md#filter-für-jede-abfrage) hängen von der Anfrage ab: Baue die Datenbank der Anfrage bei Bedarf aus dem aktuellen Benutzer auf, anstatt sie in einem Service zu speichern.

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
        $user = $this->security->getUser(); // null, wenn niemand angemeldet ist

        return $user instanceof User ? $this->db->forTenant($user->tenant) : $this->db;
    }
}
```

Ohne Benutzer ist dies die Datenbank ohne Mandanten: Die öffentlichen Seiten funktionieren, und eine Abfrage auf einer Entität mit einem `#[Tenant]` wirft eine Exception und gibt niemals die Zeilen aller Mandanten zurück. `$user->tenant` muss geladen sein: Der [Provider `eyrie`](#authentifizierung) lädt die mit `#[Tenant]` markierte Relation.

`forTenant()` löst `Eyrie\Exception\InvalidArgumentException` aus, wenn das Objekt weder eine Entität noch ein als Ganzzahl oder Text gespeicherter Wert ist, etwa eine `Uuid` oder ein Backed Enum. Jeder Aufruf gibt eine neue Kopie zurück, die die Verbindung teilt: Im Worker-Modus geht nichts von einer Anfrage zur nächsten über.

## Entitäten in Controllern

Ein mit einer Entität typisiertes Controller-Argument erhält die, die die Route nennt. Ihr Primärschlüssel ist der Parameter der Route mit dem Namen des Arguments, oder `id`:

```php
use App\Entity\Post;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

#[Route('/posts/{id}')]
public function show(Post $post): Response
```

Eine andere Eigenschaft wird in der Route vor dem Argument genannt, mit der [Syntax von Symfony][route-mapping]:

```php
#[Route('/blog/{slug:post}')]
public function read(Post $post): Response
```

Das `#[MapEntity]` von Eyrie nennt einen anderen Parameter oder mehrere Eigenschaften:

```php
use Eyrie\Bridge\Symfony\Attribute\MapEntity;

#[Route('/posts/{post_id}/comments/{id}')]
public function comment(#[MapEntity(id: 'post_id')] Post $post, Comment $comment): Response

#[Route('/shops/{shop}/posts/{slug}')]
public function readInShop(#[MapEntity(mapping: ['shop' => 'shop', 'slug' => 'slug'])] Post $post): Response
```

- Eine nicht gefundene Entität ergibt einen 404, dessen Text in der Entwicklung die `message:` von `#[MapEntity]` ist. Ein Argument, das null sein kann, `?Post $post`, erhält `null`.
- Der Kommentar oben wird anhand seines eigenen Primärschlüssels gelesen: Nichts prüft, ob er zum Artikel gehört. Vergleiche beide im Controller, wenn es darauf ankommt.
- Eine Entität, deren Primärschlüssel mehrere Spalten hat, braucht ein `mapping:`. Eine Relation, wie `shop` oben, wird durch den Primärschlüssel ihrer Entität angegeben.
- Ein eigener Resolver für eine Entität kommt zuerst, wenn die Route nur eine `id` hat: Er hat standardmäßig die Priorität 0, der von Eyrie -10. Wenn die Route das Argument nennt, wie `{post}` oder `{slug:post}`, oder mit `#[MapEntity]`, kommt Eyrie zuerst, mit 110.
- Die Relationen werden nicht geladen, außer denen von `include:`, etwa `#[MapEntity(include: ['author', 'comments.author'])]`. Frage die Entität im Controller ab, wenn eine Closure von [`include()`](relations.md#relationen-laden) nötig ist, um einen Teil einer Collection zu laden.
- `#[MapEntity(disabled: true)]` überlässt das Argument den anderen Resolvern. Eine Klasse, die keine Entität von Eyrie ist, wird ihnen immer überlassen, etwa eine noch von Doctrine gemappte Entität.

## Eindeutige Werte

`#[UniqueEntity]` prüft während der [Validierung][validation], dass keine andere Entität denselben Wert hat. Es braucht `symfony/validator`:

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

Mehrere Eigenschaften sind gemeinsam eindeutig: `#[UniqueEntity(['shop', 'slug'], errorPath: 'slug')]`. Eine Entität mit einem `null` in einer davon ist gültig, außer mit `ignoreNull: false`. Eine aus der Datenbank gelesene Entität darf ihren eigenen Wert behalten: Sie wird an ihrem Primärschlüssel erkannt, den der Constraint aus diesem Grund nicht prüfen kann.

Die Prüfung liest dieselben Zeilen wie der eindeutige Schlüssel der Datenbank:

- die, die ein [Filter](queries.md#filter-für-jede-abfrage) verbirgt;
- die mit einem [`#[SoftDelete]`](soft-delete-and-tenants.md#soft-delete) gelöschten, es sei denn, das `#[Unique]` lässt sie aus, mit `where: 'deleted_at IS NULL'`;
- im Mandanten der Anfrage, oder in allen Mandanten mit `allTenants: true`.

Behalte das [`#[Unique]`](migrations.md#die-tabellen-beschreiben) der Datenbank: Zwei Anfragen können die Prüfung gleichzeitig ausführen, bevor eine von beiden schreibt.

## Authentifizierung

Der Provider `eyrie` lädt die Benutzer aus einer Entität, die `UserInterface` implementiert, und `PasswordAuthenticatedUserInterface`, wenn sie ein Passwort hat. Er braucht `symfony/security-bundle`:

```yaml
# config/packages/security.yaml
security:
    password_hashers:
        App\Entity\User: auto
    providers:
        users:
            eyrie:
                class: App\Entity\User
                property: email               # was getUserIdentifier() zurückgibt
                password_property: password   # optional
```

- Mit einer Session wird der Benutzer bei jeder Anfrage erneut gelesen, anhand des Primärschlüssels.
- `password_property` nennt die Eigenschaft, die den Hash enthält. Wenn sich der Algorithmus oder seine Kosten ändern, hasht Symfony das Passwort bei der nächsten Anmeldung neu, und Eyrie schreibt nur diese Spalte. Ohne sie, oder wenn die Eigenschaft `readonly` ist, bleibt der bisherige Hash erhalten: Deklariere sie als `private(set)`.
- Der Benutzer wird mit der durch `#[Tenant]` markierten Relation geladen, und mit keiner anderen. Eine Entität mit eigenem `__serialize()` muss ihren Primärschlüssel in der Session behalten.
- Der Provider liest die Benutzer **aller Mandanten**, da der Mandant meist vom Benutzer kommt. `property` muss dann unter allen eindeutig sein: Zwei gefundene Benutzer werfen eine `Eyrie\Exception\LogicException`. Setze ein `#[Unique]` auf diese Eigenschaft allein, das `eyrie:schema:check` meldet, da es den Mandanten nicht enthält, und `#[UniqueEntity(['email'], allTenants: true)]`. Wenn eine Adresse von mehreren Mandanten verwendet werden kann, schreibe einen [eigenen Provider][user-provider], der zuerst den Mandanten findet, etwa anhand des Hosts.

## Die Datenbank einer Anfrage

`#[MapEntity]` und `#[UniqueEntity]` lesen den Service `Eyrie\Database`. Eine Entität mit einem [`#[Tenant]`](soft-delete-and-tenants.md#mandanten) wirft dort eine Exception, da der Mandant nicht gewählt ist. Gib ihnen die Datenbank der Anfrage, hier die der `TenantDatabase` [von oben](#nach-dem-aktuellen-benutzer-filtern):

```yaml
# config/services.yaml
services:
    app.request_database:
        class: Eyrie\Database
        factory: ['@App\TenantDatabase', 'get']
        shared: false   # eine für jede Verwendung: nie für die nächste Anfrage behalten

# config/packages/eyrie.yaml
eyrie:
    request_database: app.request_database
```

Ein Artikel eines anderen Mandanten ist dann ein 404, und eine Adresse ist in ihrem Mandanten eindeutig. Die [Filter](queries.md#filter-für-jede-abfrage) von `filtered()` verbergen die Entitäten der Argumente auf dieselbe Weise; `#[UniqueEntity]` liest die Zeilen, die sie verbergen.

## Entitäten in Formularen

Ein `ChoiceType` listet Entitäten auf, ohne einen eigenen Typ:

```php
$builder->add('category', ChoiceType::class, [
    'choices' => $this->db->from(Category::class)->orderBy(fn(Category $c) => $c->name)->toList(),
    'choice_value' => 'id',
    'choice_label' => 'name',
]);
```

## Cache und Umgebungen

- Die übersetzten Abfragen werden in `var/cache/<env>/eyrie` gespeichert.
- `autoReload` folgt `kernel.debug`. Im Debug-Modus wird eine Abfrage erneut übersetzt, wenn sich ihre Datei ändert. Andernfalls wird dem Cache vertraut, und er wird mit dem Symfony-Cache geleert (`cache:clear`).
- `cache:warmup`, das von `cache:clear` ausgeführt wird, übersetzt jede Abfrage aus `paths`: Die erste Anfrage bezahlt dafür nicht. Eine Abfrage, die nicht übersetzt werden kann, wird übersprungen, ohne dass das Aufwärmen fehlschlägt: `eyrie:lint` meldet sie.
- Das Aufwärmen öffnet die Verbindung nicht: Es läuft, wenn das Image eines Containers gebaut wird, ohne Datenbank.

## Die Abfragen prüfen

`bin/console eyrie:lint` übersetzt jede Abfrage aus `paths` und listet die auf, die nicht übersetzt werden können, mit ihrer Datei und Zeile. Es schreibt nichts in den Cache und beendet sich mit einem Code ungleich null, wenn eine gefunden wird: Führe es in der CI aus.

## Profiler

Im Debug-Modus zeigt der Web-Profiler ein Eyrie-Panel: die Anweisungen der Anfrage mit ihren Parametern und ihrer Dauer sowie wie viele Abfrage-Closures im Speicher gefunden, im Datei-Cache gefunden oder übersetzt wurden. Außerhalb des Debug-Modus wird keine Anweisung protokolliert.

Das Bundle hat keine Option für deinen eigenen [`QueryLogger`](../api/extension.md#querylogger).

## Migrationen

`eyrie:migrations:generate`, `eyrie:migrations:run`, `eyrie:migrations:status` und `eyrie:schema:check` verwalten die Tabellen der Entitäten: siehe [Migrationen](migrations.md).

Das Bundle registriert außerdem `Eyrie\Schema\Migrations` als Service, der aus der obigen Konfiguration gebaut wird. Injiziere ihn, um die Migrationen aus PHP auszuführen, in einem Deployment-Skript oder einem Test:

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

Der Service `Database` ist auch als öffentlicher Service `eyrie` verfügbar, ein Alias von `Eyrie\Database`.

## Dokumente in MongoDB

Der [Dokumenten-Mapper](documents.md), noch experimentell, hat seine eigene Verbindung. Seine URL nennt die Datenbank:

```yaml
# config/packages/eyrie.yaml
eyrie:
    documents: '%env(MONGODB_URL)%'   # mongodb://user:password@mongodb:27017/shop?replicaSet=rs0
```

Injiziere `Eyrie\Document\DocumentStore`, wo du ihn brauchst. Eine Anwendung, die nur MongoDB verwendet, muss `DATABASE_URL` nicht definieren.

Was diese Seite für die Entitäten beschreibt, gilt auch für die Dokumente:

- `#[MapEntity]`, `#[UniqueEntity]` und der Provider `eyrie` lesen das Attribut der Klasse, `#[Entity]` oder `#[Document]`, um die Datenbank zu wählen. `request_documents` ist das Gegenstück zu `request_database`, mit einem Service der Klasse `Eyrie\Document\DocumentStore`.
- `cache:warmup`, `eyrie:lint` und das Profiler-Panel schließen die Abfragen auf den Dokumenten ein.
- `eyrie:indexes:check` und `eyrie:indexes:create` ersetzen die Migrationen: siehe [Indizes](documents.md#indizes).

Benutzer und Passwort der URL sind die der Datenbank, die sie nennt. Sind sie in `admin` definiert, wie im Docker-Image von MongoDB, füge ihren Optionen `authSource=admin` hinzu.

[flex]: https://symfony.com/doc/current/setup/flex.html
[route-mapping]: https://symfony.com/doc/current/routing.html#parameter-conversion
[validation]: https://symfony.com/doc/current/validation.html
[user-provider]: https://symfony.com/doc/current/security/user_providers.html#creating-a-custom-user-provider
