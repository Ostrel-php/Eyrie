---
title: Per iniziare
description: Mappa un'entità e scrivi una prima query con Eyrie.
source_blob: d72114a47a9c
---

Questa pagina mappa una classe su una tabella, poi la interroga.

:::caution
Eyrie è uno spike tecnico: non è ancora pubblicato su Packagist, e ogni API può cambiare.
:::

## Requisiti

- PHP 8.4.28 o superiore sul ramo 8.4, 8.5.13 o superiore sul ramo 8.5, oppure PHP 8.6
- L'estensione `pdo`, con PostgreSQL (altri database seguiranno)

## Mappare un'entità

Un'entità è una classe con l'attributo `#[Entity]`. Ogni proprietà non statica viene mappata su una colonna con il nome in snake case: `createdAt` viene letta da `created_at`.

```php
use Eyrie\Mapping\Column;
use Eyrie\Mapping\Entity;

#[Entity(table: 'users')]
final class User
{
    public function __construct(
        public readonly int $id,
        public string $email,
        public int $age,
        public UserStatus $status,
        public ?string $nickname,
        #[Column(name: 'registered_at')]
        public \DateTimeImmutable $createdAt,
    ) {}
}
```

- Senza `table`, il nome della tabella è il nome della classe in snake case.
- `#[Column(name: ...)]` imposta il nome di una colonna che non segue la convenzione.
- Tipi supportati: `int`, `float`, `bool`, `string`, `DateTimeImmutable` e backed enum. Un tipo nullable mappa una colonna nullable.

Le entità vengono create senza chiamarne il costruttore, quindi le proprietà readonly e private sono supportate.

## Creare l'oggetto database

`Database` riceve una connessione PDO e una directory di cache, in cui vengono salvate le query tradotte:

```php
use Eyrie\Database;

$db = new Database(
    new \PDO('pgsql:host=localhost;dbname=app', 'app', 'secret'),
    __DIR__ . '/var/cache/eyrie',
);
```

`Database` non conserva alcuno stato legato a una richiesta: crealo una sola volta, anche in modalità worker.

## Una prima query

```php
$adults = $db->from(User::class)
    ->where(fn(User $u) => $u->age >= 18)
    ->orderBy(fn(User $u) => $u->email)
    ->toList();
```

`toList()` restituisce oggetti `User`. La closure non viene mai chiamata: Eyrie ne legge il codice e lo traduce in SQL.

Per vedere l'SQL generato senza eseguirlo, chiama `toSql()`:

```php
[$sql, $parameters] = $db->from(User::class)
    ->where(fn(User $u) => $u->age >= $min)
    ->toSql();
// SELECT t0."id", ... FROM "users" t0 WHERE (t0."age" >= ?)   [18]
```

## Prossimi passi

- [Scrivere query](guides/queries.md): filtri, ordinamento, paginazione e proiezioni.
- [Relazioni](guides/relations.md): mappare, navigare e caricare le relazioni.
- [Scrivere dati](guides/writes.md): inserimento, aggiornamento, eliminazione e transazioni.
- [Regole di traduzione](guides/translation.md): cosa si può scrivere in una closure.
- [Cache e runtime](guides/runtimes.md): php-fpm, FrankenPHP e modalità worker.
