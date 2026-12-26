---
title: Abfragen schreiben
description: Mit Eyrie Zeilen filtern, sortieren, paginieren, projizieren, gruppieren und sperren.
source_blob: f2ef157e84c5
---

Eine Abfrage beginnt mit `$db->from(Entity::class)` und verkettet Operatoren. Jeder Operator gibt eine neue Abfrage zurück und lässt die, auf der er aufgerufen wurde, unverändert: Eine Abfrage kann aufbewahrt und als Basis wiederverwendet werden.

```php
use App\Entity\User;
use App\Entity\UserStatus;
use Eyrie\Database;

$active = $db->from(User::class)->where(fn(User $u) => $u->status === UserStatus::Active);

$recent = $active->orderByDescending(fn(User $u) => $u->createdAt)->take(10);
$adults = $active->where(fn(User $u) => $u->age >= 18);
```

`$db` ist die in [Erste Schritte](../getting-started.md#das-datenbankobjekt-erstellen) erstellte `Eyrie\Database`. `$query->entity()` gibt die Klasse zurück, die eine Abfrage liest, etwa `User::class`. Jede Methode ist in der [API-Referenz](../api/query.md) aufgeführt.

## Die Entitäten dieser Seite

Die Beispiele verwenden diese Entitäten. Die anderen, etwa `Product` oder `Job`, sind einfache Entitäten mit den Eigenschaften, die das Beispiel liest.

```php
namespace App\Entity;

use Eyrie\Mapping\Entity;
use Eyrie\Mapping\ReferencedBy;

enum UserStatus: string
{
    case Active = 'active';
    case Disabled = 'disabled';
}

#[Entity(table: 'countries')]
final class Country
{
    public int $id;
    public string $code;
}

#[Entity(table: 'users')]
final class User
{
    public int $id;
    public string $email;
    public string $firstName;
    public string $lastName;
    public int $age;
    public UserStatus $status;
    public ?Country $country;
    public \DateTimeImmutable $createdAt;

    /** @var list<Order> */
    #[ReferencedBy(Order::class, 'user')]
    public array $orders;
}

#[Entity(table: 'orders')]
final class Order
{
    public int $id;
    public int $amount;
    public User $user;
    public \DateTimeImmutable $placedAt;
}
```

[Relationen](relations.md) erklärt, wie `$country`, `$user` und `$orders` gemappt werden.

## Wann die Abfrage läuft

Das Aufbauen einer Abfrage führt kein SQL aus. Die Operatoren (`where()`, `orderBy()`, `select()`, `include()`...) speichern nur, was die Abfrage tun muss. Das SQL läuft, wenn eine terminale Methode aufgerufen wird:

| Terminale Methode | Führt aus |
|---|---|
| `toList()`, `first()` | Ein `SELECT` der Ergebnisse |
| `foreach ($query as $result)` | Ein `SELECT`, das in Blöcken gelesen wird |
| `page()` | Ein `SELECT` einer Seite |
| `count()`, `any()`, `sum()`, `average()`, `min()`, `max()` | Ein `SELECT` eines einzelnen Werts |
| `delete()`, `update()`, `softDelete()` | Ein `DELETE` oder ein `UPDATE` der passenden Zeilen |

Auch die Closures werden in diesem Moment in SQL übersetzt: Eine Closure, die nicht übersetzt werden kann, löst eine `Eyrie\Exception\UntranslatableExpression` aus, wenn die Abfrage zum ersten Mal läuft, nicht wenn `where()` aufgerufen wird. `toSql()` übersetzt, ohne auszuführen, und PHPStan oder `eyrie:lint` melden den Fehler, bevor der Code läuft (siehe [Übersetzungsregeln](translation.md#fehler)). [Konzepte](concepts.md) erklärt diesen Lebenszyklus.

## Filtern

`where()` erhält eine Closure mit einem Parameter, der Entität, die eine Bedingung zurückgibt. Mehrere `where()` werden mit `AND` verknüpft:

```php
$db->from(User::class)
    ->where(fn(User $u) => $u->age >= $min)
    ->where(fn(User $u) => str_ends_with($u->email, '@example.com'));
```

Für ein `OR` schreibst du `||` in eine Closure. Was nicht von der Entität abhängt, entscheidet PHP, was einen optionalen Filter ermöglicht: Ohne Suche filtert die zweite Zeile nichts.

```php
->where(fn(User $u) => $u->age < 18 || $u->status === UserStatus::Disabled)
->where(fn(User $u) => $search === null || str_contains($u->email, $search))
```

Wenn die Anzahl der Bedingungen erst zur Laufzeit bekannt ist, wiederholt `array_any()` eine für jedes Element einer Liste mit `OR` und `array_all()` mit `AND`:

```php
->where(fn(Product $p) => array_any($words, fn(string $w) => str_contains($p->name, $w)))
// WHERE (name LIKE ? OR name LIKE ?)
```

Von der Closure verwendete Variablen werden beim Ausführen der Abfrage gelesen und als SQL-Parameter gesendet: Sie werden nie in das SQL verkettet.

Was eine Closure enthalten darf und zu welchem SQL sie wird, listen die [Übersetzungsregeln](translation.md) auf.

## Sortieren

`orderBy()` sortiert aufsteigend, `orderByDescending()` absteigend. Jeder Aufruf fügt einen Sortierschlüssel hinzu:

```php
$db->from(User::class)
    ->orderByDescending(fn(User $u) => $u->createdAt)
    ->orderBy(fn(User $u) => strtolower($u->email));
```

`null`-Werte kommen bei aufsteigender Sortierung zuletzt und bei absteigender zuerst, auf jeder Datenbank, wie bei PostgreSQL.

`orderBy()` erhält auch eine `SortDirection`, das Enum aus PHP 8.6, das unter PHP 8.4 und 8.5 über `symfony/polyfill-php86` verfügbar ist:

```php
->orderBy(fn(User $u) => $u->age, \SortDirection::Descending)
```

Ohne `orderBy()` gibt die Datenbank die Zeilen in beliebiger Reihenfolge zurück, die sich von einer Ausführung zur nächsten ändern kann.

## Paginieren

`skip()` und `take()` werden zu `OFFSET` und `LIMIT` übersetzt:

```php
$page = $db->from(User::class)->orderBy(fn(User $u) => $u->id)->skip(40)->take(20)->toList();
```

`page()` liest eine Seite per Cursor: Sie beginnt nach der letzten Zeile der vorherigen Seite, die die Datenbank in einem Index findet. Eine Seite weit hinten in der Liste ist so schnell wie die erste, während `OFFSET` jede Zeile davor liest.

```php
$page = $db->from(User::class)
    ->orderByDescending(fn(User $u) => $u->createdAt)
    ->page(20, $cursor);

$page->items;    // the users of the page
$page->next;     // cursor of the next page, null on the last one
$page->previous; // cursor of the previous page, null on the first one
```

`page()` gibt eine [`Eyrie\Page`](../api/page.md) zurück. Die erste Seite erhält keinen Cursor oder `null`. Der Primärschlüssel schließt die Sortierung ab: Zwei gleichzeitig erstellte Benutzer stehen nie auf zwei Seiten. Ein Index auf die sortierten Spalten, gefolgt vom Primärschlüssel, bedient die Abfrage.

`page()` löst aus:

- eine `Eyrie\Exception\InvalidCursorException`, wenn der Cursor fehlerhaft ist oder für eine Abfrage mit einer anderen Sortierung erstellt wurde: Beantworte sie mit einem 400-Fehler;
- eine `Eyrie\Exception\InvalidArgumentException`, wenn die Größe kleiner als 1 ist;
- eine `Eyrie\Exception\LogicException`, wenn die Abfrage `take()`, `skip()` oder `distinct()` enthält.

Der Cursor enthält die sortierten Werte einer Zeile in Base64, die jeder lesen kann: Sortiere eine Seite per Cursor nicht nach einem Wert, der privat bleiben muss.

## Projektionen

`select()` liest nur die benötigten Spalten und baut das Ergebnis direkt auf, ohne Entitäten zu erstellen.

In eine Klasse, mit Argumenten nach Position oder nach Namen:

```php
final readonly class UserSummary
{
    public function __construct(public int $id, public string $label)
    {
    }
}

$summaries = $db->from(User::class)
    ->select(fn(User $u) => new UserSummary($u->id, label: $u->firstName . ' ' . $u->lastName))
    ->toList();
```

In ein Array oder einen einzelnen Wert:

```php
$rows = $db->from(User::class)->select(fn(User $u) => ['id' => $u->id, 'email' => $u->email])->toList();
$emails = $db->from(User::class)->select(fn(User $u) => $u->email)->toList();
```

Eine unverändert ausgewählte Eigenschaft behält ihren PHP-Typ: Ein Datum ist ein `DateTimeImmutable`, ein Enum ist ein Enum-Case. Ein Wert, der nicht von der Entität abhängt, etwa eine Variable, wird an das Ergebnis übergeben, ohne die Datenbank zu durchlaufen. `include()` wird mit `select()` ignoriert.

`distinct()` behält eines der gleichen Ergebnisse:

```php
$codes = $db->from(User::class)->select(fn(User $u) => $u->country?->code)->distinct()->toList();
```

## Zählen und aggregieren

Diese Methoden führen die Abfrage aus und geben einen einzelnen Wert zurück. Sie berücksichtigen `where()`, `take()` und `skip()`:

| Methode | Gibt zurück |
|---|---|
| `count()` | Die Anzahl der Zeilen. Nach `distinct()` die Anzahl der verschiedenen Ergebnisse |
| `any()`, `any(fn(Order $o) => ...)` | Ob eine Zeile passt. Die Closure ist eine zusätzliche Bedingung, wie in `where()` |
| `sum(fn(Order $o) => $o->amount)` | Die Summe, `0` ohne Zeilen, wie `array_sum([])` |
| `average(fn(Order $o) => $o->amount)` | Den Durchschnitt als `float` oder `null` ohne Zeilen |
| `min(...)`, `max(...)` | Den kleinsten oder größten Wert oder `null` ohne Zeilen. Eine Eigenschaft behält ihren PHP-Typ, etwa ein Datum |

Die Closure von `sum()`, `average()`, `min()` und `max()` muss einen einzelnen Wert zurückgeben. Ein Array oder ein Objekt löst eine `Eyrie\Exception\LogicException` aus.

## Gruppieren

`groupBy()` erhält den Schlüssel der Gruppen und dann eine Closure, die jede Gruppe in ein Ergebnis umwandelt. Diese Closure erhält den Schlüssel und die Zeilen der Gruppe und aggregiert sie mit den Funktionen von PHP:

```php
$totals = $db->from(Order::class)->groupBy(
    fn(Order $o) => $o->user->country?->code,
    fn(?string $country, array $orders) => [
        'country' => $country,
        'orders' => count($orders),
        'total' => array_sum(array_column($orders, 'amount')),
        'largest' => max(array_map(fn(Order $o) => $o->amount, $orders)),
    ],
)->toList();
// SELECT "t0.user.country"."code", COUNT(*), SUM(t0."amount"), MAX(t0."amount") FROM "orders" t0 ... GROUP BY 1 ORDER BY 1
```

| PHP | SQL |
|---|---|
| `count($rows)` | `COUNT(*)` |
| `array_sum(array_column($rows, 'amount'))` | `SUM(amount)` |
| `array_sum(array_map(fn($o) => ..., $rows))` | `SUM(...)` |
| `min(...)`, `max(...)` von `array_column()` oder `array_map()` | `MIN(...)`, `MAX(...)` |

Die Ergebnis-Closure behält ihre Bedeutung in PHP: Mit denselben Gruppen im Speicher gibt sie dieselben Ergebnisse zurück.

`groupBy()` löst eine `Eyrie\Exception\LogicException` aus, wenn `orderBy()`, `take()` oder `skip()` davor stehen (sie gelten für die Gruppen: Rufe sie danach auf) oder wenn die Abfrage `distinct()`, `forUpdate()` oder `forShare()` enthält.

### Mehrere Werte in einem Schlüssel

Die Closure des Schlüssels kann ein Array zurückgeben. Die Closure des Ergebnisses liest seine Werte aus dem Schlüssel:

```php
$byStatusAndCountry = $db->from(Order::class)->groupBy(
    fn(Order $o) => ['status' => $o->status, 'country' => $o->user->country?->code],
    fn(array $key, array $orders) => [
        'status' => $key['status'],
        'country' => $key['country'],
        'total' => array_sum(array_column($orders, 'amount')),
    ],
)->toList();
// ... GROUP BY 1, 2 ORDER BY 1, 2
```

Die Namen sind optional: Mit `[$o->status, $o->amount]` ist der Status `$key[0]`. Das Ergebnis gibt die Werte einzeln zurück, und nicht den ganzen `$key`.

### Gruppen filtern und sortieren

`groupBy()` gibt ein [`Eyrie\Groups`](../api/groups.md) zurück. Seine Methoden gelten für die Gruppen, und ihre Closures erhalten das Ergebnis jeder Gruppe:

| Methode | Tut |
|---|---|
| `where()` | Behält die Gruppen, deren Ergebnis passt (`HAVING` in SQL) |
| `orderBy()`, `orderByDescending()` | Sortiert die Gruppen nach ihrem Ergebnis |
| `take()`, `skip()` | Behält die ersten Gruppen oder lässt sie aus |
| `count()` | Führt die Abfrage aus und gibt die Anzahl der Gruppen zurück |
| `toList()`, `first()` | Führt die Abfrage aus und gibt die Ergebnisse zurück oder das erste bzw. `null` |
| `toSql()` | Gibt das SQL und seine Parameter zurück, ohne die Abfrage auszuführen |

Ein `where()` vor `groupBy()` filtert die Zeilen, ein `where()` danach filtert die Gruppen:

```php
final readonly class Sales
{
    public function __construct(public string $product, public int $quantity)
    {
    }
}

$bestSellers = $db->from(OrderLine::class)
    ->where(fn(OrderLine $l) => $l->order->placedAt >= $start)
    ->groupBy(
        fn(OrderLine $l) => $l->product->name,
        fn(string $product, array $lines) => new Sales($product, array_sum(array_column($lines, 'quantity'))),
    )
    ->where(fn(Sales $s) => $s->quantity > 100)
    ->orderByDescending(fn(Sales $s) => $s->quantity)
    ->take(10)
    ->toList();
```

Eine Closure liest die Schlüssel eines Arrays, die Promoted-Parameter eines Konstruktors oder den Parameter selbst bei einem einzelnen Wert. Ohne `orderBy()` und bei gleichen Ergebnissen werden die Gruppen nach Schlüssel sortiert.

Datumswerte werden nach dem Text von `format()` gruppiert, in der Zeitzone von PHP:

```php
$byMonth = $db->from(Order::class)->groupBy(
    fn(Order $o) => $o->placedAt->format('Y-m'),
    fn(string $month, array $orders) => ['month' => $month, 'total' => array_sum(array_column($orders, 'amount'))],
)->toList();
```

## Andere Entitäten

Eine Closure kann eine Entität abfragen, die keine Relation verknüpft, mit `where()` und dann `any()`, `count()`, `sum()`, `average()`, `min()` oder `max()`. Auch die Liste einer anderen Abfrage wird in derselben Anweisung gelesen:

```php
$db->from(User::class)->where(fn(User $u) => $db->from(Ban::class)->any(fn(Ban $b) => $b->email === $u->email));
// WHERE EXISTS (SELECT 1 FROM "bans" s1 WHERE (s1."email" = t0."email"))

$db->from(Product::class)->where(fn(Product $p) => $p->price > $db->from(Offer::class)->where(fn(Offer $o) => $o->sku === $p->sku)->max(fn(Offer $o) => $o->price));

$big = $db->from(Order::class)->where(fn(Order $o) => $o->amount > 1000)->select(fn(Order $o) => $o->user->id);
$db->from(User::class)->where(fn(User $u) => in_array($u->id, $big->toList(), true));
// WHERE t0."id" IN (SELECT ...)
```

Diese inneren Abfragen laufen innerhalb des SQL der äußeren: `$big->toList()` wird nicht eigenständig aufgerufen. Im Speicher würden diese Closures eine Abfrage pro Element ausführen, mit demselben Ergebnis.

## Entitäten aus rohem SQL

Manche Abfragen haben keine Closure: eine rekursive Abfrage auf einem Baum, ein `UNION`, eine Fensterfunktion. `fromSql()` nimmt das `SELECT` und beginnt eine Abfrage auf seinen Zeilen:

```php
$tree = $db->fromSql(Category::class, <<<'SQL'
    WITH RECURSIVE tree AS (
        SELECT * FROM categories WHERE id = ?
        UNION ALL
        SELECT c.* FROM categories c JOIN tree t ON c.parent_id = t.id
    )
    SELECT * FROM tree
    SQL, [$root->id]);

$tree->where(fn(Category $c) => $c->isPublished)->orderBy(fn(Category $c) => $c->name)->toList();
$tree->count();
```

Jeder Operator gilt, einschließlich `include()`, `page()` und des mengenbasierten `update()` und `delete()`. Ebenso der [Mandant, das Soft Delete](soft-delete-and-tenants.md) und die [Filter](#filter-für-jede-abfrage), die `fetchAll()` nicht kennt.

- **Die Spalten:** Das `SELECT` gibt die der Tabelle der Entität unter ihren Namen zurück, wie `SELECT *` es tut. Die anderen werden ignoriert.
- **Die Parameter** werden als `?` geschrieben und wie bei [`fetchAll()`](database.md#rohes-sql) umgewandelt.
- **Die Reihenfolge** des SQL bleibt nicht erhalten: Verwende `orderBy()`.
- **Der Mandant und die Filter gelten für die Zeilen, die das SQL zurückgibt,** nicht für die Tabellen, die es liest: Eine im SQL berechnete Summe addiert die Zeilen aller Mandanten, es sei denn, das SQL enthält die Bedingung.
- **`forUpdate()` und `forShare()`** werfen eine `Eyrie\Exception\LogicException`: Sperre die Zeilen im SQL.
- Das Warmup und PHPStan prüfen das SQL nicht.

## Zur Laufzeit filtern und sortieren

Ein von einem Client gewählter Filter oder eine Sortierung, etwa ein Feldname in einem Query-String, ist keine im Code geschriebene Closure. `wherePath()` und `orderByPath()` erhalten stattdessen den Pfad einer Eigenschaft:

```php
$query = $db->from(User::class)
    ->wherePath('age', '>=', 18)
    ->wherePath('email', 'startsWith', $search, ignoreCase: true)
    ->wherePath('country.code', 'in', ['FR', 'GB'])
    ->orderByPath('createdAt', \SortDirection::Descending);
```

Der Pfad ist ein Eigenschaftsname oder mehrere, durch Punkte getrennt, um Many-to-one-Relationen zu folgen. Er wird gegen das Mapping geprüft. Der Wert wird immer als Parameter gesendet.

| Operator | Trifft auf die Zeilen zu, in denen die Eigenschaft |
|---|---|
| `=`, `<>` | Gleich oder ungleich dem Wert ist |
| `<`, `<=`, `>`, `>=` | Mit dem Wert verglichen wird |
| `in` | Einer der Werte einer Liste ist |
| `startsWith`, `endsWith`, `contains` | Mit dem Text beginnt, endet oder ihn enthält |

`ignoreCase: true` vergleicht in Kleinbuchstaben und gilt nur für `startsWith`, `endsWith` und `contains`: Bei den anderen Operatoren wird es ignoriert. Die Regeln für `null` sind die einer Closure: `wherePath('country.code', '=', null)` wird zu `IS NULL`.

- Ein unbekannter Operator löst beim Aufruf von `wherePath()` eine `Eyrie\Exception\InvalidArgumentException` aus. Beantworte sie mit einem 400-Fehler, wenn der Operator von einem Client stammt.
- Ein Pfad, der keine Eigenschaft der Entität ist, in `wherePath()` oder `orderByPath()`, löst eine `Eyrie\Exception\MappingException` aus, wenn die Abfrage läuft oder `toSql()` aufgerufen wird.

Prüfe die Pfade, die ein Client verwenden darf, gegen eine eigene Liste, bevor du sie übergibst: Andernfalls kann jede gemappte Eigenschaft gelesen werden.

## Soft Delete und Mandanten

`#[SoftDelete]` blendet die gelöschten Zeilen aus, und `#[Tenant]` beschränkt jede Abfrage auf die Zeilen eines Mandanten. Beide gelten für die Abfragen dieser Seite ohne jeden Aufruf: Die Zeilen, die sie ausblenden, werden aus den Abfragen, den Joins, den Unterabfragen und den Collections herausgelassen. [Soft Delete und Mandanten](soft-delete-and-tenants.md) beschreibt ihre Regeln für Lese- und Schreibvorgänge, mit `withDeleted()`, `onlyDeleted()`, `forTenant()` und `allTenants()`.

## Filter für jede Abfrage

Für andere Bedingungen, die jede Abfrage einer Entität haben muss, schreibst du einen Filter: eine Klasse, die `Eyrie\Filter` implementiert und deren `condition()` die Closure einer Entität zurückgibt oder `null` für die Entitäten, die sie nicht filtert.

```php
use App\Entity\Customer;
use App\Entity\Invoice;
use App\Entity\Region;
use Eyrie\Filter;

final readonly class RegionFilter implements Filter
{
    public function __construct(private Region $region)
    {
    }

    public function condition(string $class): ?\Closure
    {
        return match ($class) {
            Invoice::class => fn(Invoice $i) => $i->region === $this->region,
            Customer::class => fn(Customer $c) => $c->region === $this->region,
            default => null,
        };
    }
}

$db = $db->filtered(new RegionFilter($region));
$db->from(Invoice::class)->toList();                         // WHERE t0."region_id" = ?
$db->unfiltered(RegionFilter::class)->from(Invoice::class);  // without it
```

`filtered()` gibt eine Kopie der Datenbank zurück: Die übergebene bleibt unverändert, und die Kopie teilt ihre Verbindung und ihre Transaktion. Erstelle sie für jede Anfrage aus dem aktuellen Benutzer: Ein in einem gemeinsam genutzten Service gehaltener Filter würde im Worker-Modus an die nächste Anfrage weitergegeben. Die Anleitungen [Symfony](symfony.md#nach-dem-aktuellen-benutzer-filtern) und [Laravel](laravel.md#nach-dem-aktuellen-benutzer-filtern) zeigen, wo.

Die Bedingungen werden den Abfragen der Entität hinzugefügt, ihren Aggregaten, Seiten und Gruppen, dem mengenbasierten `update()` und `delete()` und den von `include()` geladenen Collections. Sie werden nicht hinzugefügt zu:

- `insert()`, `update()`, `delete()` und `upsert()` von Entitäten, die die übergebenen Objekte schreiben;
- `reference()`, `call()` und rohem SQL.

Die Bedingungen erreichen auch die gefilterten Entitäten, die eine Abfrage über eine Relation oder eine Unterabfrage liest:

- **Eine Collection** in `array_any()`, `array_all()` und `count()` und eine Abfrage auf [einer anderen Entität](#andere-entitäten) in einer Closure: Die verborgenen Zeilen werden weder gefunden noch gezählt.
- **Eine Relation, die null sein kann,** etwa `?Customer $customer`: Ein verborgener Kunde wird als `null` gelesen, wie es ein fehlender würde. Eine Projektion ergibt `null`, `include()` gibt der Eigenschaft `null`, und eine Bedingung vergleicht ein `null`: `$i->customer?->name === 'Smith'` ist falsch, `$i->customer?->name !== 'Smith'` ist wahr.
- **Eine Relation, die nicht null sein kann,** etwa `Customer $customer`: Die Zeile, die sie liest, wird ausgelassen, wie es ein Inner Join täte. `$db->from(Invoice::class)->select(fn(Invoice $i) => $i->customer->name)` gibt für die Rechnungen eines verborgenen Kunden keinen Namen zurück, und `include(fn(Invoice $i) => $i->customer)` lässt diese Rechnungen aus. `count()`, `any()` und die anderen Methoden derselben Abfrage lassen sie ebenfalls aus.

Der Fremdschlüssel selbst ist eine Spalte der Rechnung, die nichts verbirgt: `$i->customer->id`, `$i->customer === $customer` und `$i->customer === null` lesen ihn, auch bei einem verborgenen Kunden.

```php
$db = $db->filtered(new RegionFilter($region));
$db->from(Invoice::class)->where(fn(Invoice $i) => $i->customer->name === 'Smith')->toList();
// WHERE ("t0.customer"."name" = ?) AND (t0."region_id" = ?) AND ("t0.customer"."id" IS NULL OR ("t0.customer"."region_id" = ?))
```

Gib den Filter beiden Entitäten, wie `RegionFilter` es tut, damit keine Zeile auf eine verborgene verweist. Die Bedingung eines Filters wird selbst nicht gefiltert: Wenn sie eine andere Entität liest, etwa `fn(Customer $c) => $c->country->region === $this->region`, werden ihr die Filter von `Country` nicht hinzugefügt.

- **Eine Entität mit einer verborgenen Relation schreiben:** `update()` lässt ihren Fremdschlüssel unverändert. Eine Kopie der Entität braucht `track()`: siehe [unten](#eine-kopie-einer-entität-mit-einer-verborgenen-relation-aktualisieren).
- **Eine Abfrage innerhalb einer Closure** läuft im SQL der umgebenden Abfrage, mit deren Filtern: Beginne beide mit derselben Kopie. Eine innere Abfrage mit einem Filter oder einem Mandanten, den die äußere nicht hat, wirft eine `Eyrie\Exception\LogicException`.

Unter PostgreSQL prüft die [Row-Level Security](soft-delete-and-tenants.md#was-nicht-gefiltert-wird) eine Bedingung in der Datenbank selbst, auch für rohes SQL und die anderen Clients.

Eine Bedingung, die keine Frage der Sicherheit ist, kann auch einmal geschrieben und an `where()` übergeben werden:

```php
final class Invoices
{
    public static function unpaid(): \Closure
    {
        return static fn(Invoice $i) => null === $i->paidAt;
    }
}

$db->from(Invoice::class)->where(Invoices::unpaid())->toList();
```

### Eine Kopie einer Entität mit einer verborgenen Relation aktualisieren

`include()` gibt einer Relation `null`, die null sein kann und deren Entität ein Filter verbirgt oder die zu einem anderen Mandanten gehört. Die Zeile hat weiterhin ihren Fremdschlüssel: Das `null` sagt nur, dass du die Entität nicht sehen darfst. `update()` und `upsert()` wissen das und lassen den Fremdschlüssel unverändert:

```php
$db = $db->filtered(new RegionFilter($region));
$invoice = $db->from(Invoice::class)->include(fn(Invoice $i) => $i->customer)->first();
$invoice->customer;               // null: der Kunde ist in einer anderen Region

$invoice->total = 1200;
$db->update($invoice);            // die Zeile behält ihre customer_id
```

**Eine Kopie verliert dieses Wissen,** das Eyrie an das von der Abfrage zurückgegebene Objekt knüpft. Ein `clone` oder eine aus einer Session, einem Cache oder einer Queue zurückgeholte Entität enthält ein `null` wie jedes andere, und `update()` schreibt es: **Der Fremdschlüssel wird gelöscht, ohne Fehler**.

Rufe `track()` auf der Kopie auf, bevor du sie änderst. Sein `save()` schreibt nur die geänderten Spalten:

```php
$copy = clone $invoice;           // oder unserialize(...)
$tracker = $db->track($copy);
$copy->total = 1200;
$tracker->save();                 // UPDATE "invoices" SET "total" = ? WHERE "id" = ?
```

Die anderen Wege sind, die Entität vor der Änderung neu zu laden oder die Relation nicht mit `include()` zu laden: Eine nicht geladene Relation ist nicht initialisiert, was eine Kopie beibehält, und wird nie geschrieben.

Um die Relation zu ändern, gib ihr eine andere Entität. Um sie zu leeren, lies die Entität mit `unfiltered()` oder `allTenants()` aus einer Datenbank, die die Relation zeigt, und schreibe dann `null`.

## Eine Abfrage ausführen

| Methode | Gibt zurück |
|---|---|
| `toList()` | Jedes Ergebnis in einer `list`, als Entitäten oder als Projektion |
| `first()` | Das erste Ergebnis oder `null`. Führt die Abfrage mit `LIMIT 1` aus: Verwende `orderBy()`, um zu wählen, welches |
| `foreach ($query as $result)` | Die Ergebnisse einzeln, in Blöcken von 1.000 gelesen |
| `page($size, $cursor)` | Eine Seite als `Eyrie\Page`: siehe [Paginieren](#paginieren) |
| `count()`, `any()` | Die Anzahl der Zeilen oder ob eine passt |
| `sum()`, `average()`, `min()`, `max()` | Einen aggregierten Wert: siehe [Zählen und aggregieren](#zählen-und-aggregieren) |
| `delete()` | Löscht die passenden Zeilen in einer Anweisung, ohne sie zu laden. Gibt die Anzahl der Zeilen zurück |
| `update(fn(User $u) => ['age' => $u->age + 1])` | Aktualisiert die passenden Zeilen in einer Anweisung. Gibt die Anzahl der Zeilen zurück |
| `softDelete()` | Markiert die passenden Zeilen als gelöscht: siehe [Soft Delete](soft-delete-and-tenants.md#soft-delete) |
| `toSql()` | Das SQL und seine Parameter, ohne die Abfrage auszuführen |

`delete()` und `update()` werden in [Viele Zeilen auf einmal ändern](writes.md#viele-zeilen-auf-einmal-ändern) beschrieben. Eine Abfrage, die in der Datenbank fehlschlägt, löst eine `\PDOException` aus. [Fehler](errors.md) listet die Exceptions von Eyrie auf.

### Viele Zeilen lesen

`toList()` hält jedes Ergebnis im Speicher. Ein `foreach` über die Abfrage liest sie in Blöcken von 1.000, mit ihren Relationen:

```php
foreach ($db->from(User::class)->include(fn(User $u) => $u->orders) as $user) {
    fputcsv($file, [$user->email, count($user->orders)]);
}
```

Wie die Zeilen PHP erreichen, hängt von der Datenbank ab:

- **PostgreSQL**, in einer Transaktion: Ein Cursor liest die Zeilen in Blöcken, und der Server berechnet sie, während sie abgerufen werden.
- **PostgreSQL**, außerhalb einer Transaktion: Der Cursor wird mit `WITH HOLD` deklariert, sodass der Server zuerst das gesamte Ergebnis berechnet und es bis zum Ende der Schleife behält. Führe die Schleife in einer [Transaktion](writes.md#transaktionen) aus, um das bei einem großen Ergebnis zu vermeiden.
- **MySQL, MariaDB und SQLite:** Die Zeilen werden einzeln vom Treiber gelesen und für die Relationen in Blöcken gruppiert. Der MySQL-Treiber hält das gesamte Ergebnis im Speicher: siehe [MySQL und MariaDB](mysql.md#was-sich-von-postgresql-unterscheidet).

### Zeilen sperren

`forUpdate()` sperrt die Zeilen bis zum Ende der Transaktion, damit keine andere sie in der Zwischenzeit ändert. Mit `skipLocked: true` werden die von einer anderen Transaktion gesperrten Zeilen ausgelassen, wodurch sich mehrere Worker eine Warteschlange teilen können:

```php
$db->transaction(function (Database $db) {
    $jobs = $db->from(Job::class)->where(fn(Job $j) => !$j->done)->take(10)->forUpdate(skipLocked: true)->toList();
    // ...
});
```

`forShare()` sperrt die Zeilen ebenfalls, teilt die Sperre aber mit den anderen Lesern: Sie können die Zeilen weiterhin lesen und gemeinsam sperren, und nur eine Änderung oder `forUpdate()` wartet. Es hält Zeilen unverändert, solange sich die Transaktion auf sie verlässt, etwa den Bestand der Produkte einer Bestellung.

- Eine gesperrte Abfrage, die außerhalb einer Transaktion läuft (`toList()`, `first()`, `foreach` oder `page()`), löst eine `Eyrie\Exception\LogicException` aus: Die Zeilen würden sofort entsperrt.
- `skipLocked: true` und `noWait: true` zusammen lösen eine `Eyrie\Exception\LogicException` aus.
- Nur die Zeilen der abgefragten Entität werden gesperrt, nicht die Zeilen der von `include()` gelesenen Relationen. MariaDB ist die Ausnahme: Es sperrt auch die Zeilen der verknüpften Tabellen.
- Unter SQLite haben die Sperren keine Wirkung, und `skipLocked` oder `noWait` lösen eine Exception aus: siehe [SQLite](sqlite.md#was-sich-von-postgresql-unterscheidet).

Mit `noWait: true` löst eine von einer anderen Transaktion gesperrte Zeile sofort eine `Eyrie\Exception\LockNotAvailableException` aus, statt zu warten. Diese Exception erweitert `\PDOException`. PostgreSQL bricht dann die Transaktion ab, MySQL und MariaDB nicht: Führe die Abfrage in einer verschachtelten Transaktion aus, deren Savepoint zurückgerollt wird, um auf allen auf dieselbe Weise fortzufahren:

```php
use Eyrie\Database;
use Eyrie\Exception\LockNotAvailableException;

$db->transaction(function (Database $db) use ($id) {
    try {
        $account = $db->transaction(fn(Database $db) => $db->from(Account::class)->where(fn(Account $a) => $a->id === $id)->forUpdate(noWait: true)->first());
    } catch (LockNotAvailableException) {
        // another user is editing this account
    }
    // the transaction goes on
});
```
