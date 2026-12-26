---
title: Relationen
description: Relationen zwischen Entitäten mappen, in Abfragen darin navigieren und sie laden.
source_blob: f653966c217a
---

Eyrie mappt Many-to-one-, One-to-many-, One-to-one- und Many-to-many-Relationen. Abfragen navigieren darin mit einfachem PHP, und `include()` lädt sie.

## Relationen mappen

```php
use Eyrie\Mapping\Entity;
use Eyrie\Mapping\ReferencedBy;

#[Entity(table: 'orders')]
final class Order
{
    public int $id;
    public int $amount;
    public User $user;
}

#[Entity(table: 'users')]
final class User
{
    public int $id;
    public string $email;
    public ?Country $country;

    /** @var list<Order> */
    #[ReferencedBy(Order::class, 'user')]
    public array $orders;
}
```

`Country` ist eine weitere Entität mit einer `id` und einem `code`.

- **Many-to-one:** eine mit einer Entität typisierte Eigenschaft. Ihre Spalte ist der Eigenschaftsname in Snake Case, gefolgt von `_id`: `user_id`, `country_id`. `#[ForeignKey('owner_id')]` legt eine andere Spalte fest. Ein nullbarer Typ wie `?Country` mappt eine nullbare Spalte.
- **One-to-many:** eine `array`-Eigenschaft mit `#[ReferencedBy]`, das die Entität der Collection und ihre zurückverweisende Many-to-one-Eigenschaft nennt.
- **Primärschlüssel:** die Eigenschaft `id` oder die mit `#[PrimaryKey]` markierte Eigenschaft. Eine Entität ohne beides löst eine `Eyrie\Exception\MappingException` aus (`User has no primary key: add an $id property or mark one with #[PrimaryKey]`).

Das Mapping einer Klasse wird gelesen und geprüft, wenn Eyrie sie zum ersten Mal verwendet, in einer Abfrage oder einem Schreibvorgang: Eine fehlerhafte Relation löst in diesem Moment eine `Eyrie\Exception\MappingException` aus. Die [PHPStan-Regel](code-tools.md#phpstan) und `eyrie:lint` melden sie früher, dort, wo eine Abfrage die Entität verwendet. Die Attribute werden in der [Mapping-Referenz](../api/mapping.md) beschrieben.

Die beiden anderen Arten von Relationen:

```php
use Eyrie\Mapping\Entity;
use Eyrie\Mapping\LinkedBy;
use Eyrie\Mapping\ReferencedBy;

#[Entity(table: 'profiles')]
final class Profile
{
    public int $id;
    public User $user;
}

#[Entity(table: 'tags')]
final class Tag
{
    public int $id;
    public string $name;

    /** @var list<User> */
    #[LinkedBy(User::class, table: 'user_tags')]
    public array $users;
}

#[Entity(table: 'users')]
final class User
{
    // ...

    #[ReferencedBy(Profile::class, 'user')]
    public ?Profile $profile;

    /** @var list<Tag> */
    #[LinkedBy(Tag::class, table: 'user_tags')]
    public array $tags;
}
```

- **One-to-one:** Die Entität mit dem Fremdschlüssel mappt ihn als Many-to-one-Relation, hier `public User $user;` in `Profile`. Die andere hat eine nullbare Eigenschaft mit `#[ReferencedBy]`, das diese Eigenschaft nennt. Die generierte Migration macht den Index des Fremdschlüssels eindeutig, sodass ein Benutzer ein einziges Profil hat: siehe [Migrationen](migrations.md#die-tabellen-beschreiben).
- **Many-to-many:** eine `array`-Eigenschaft mit `#[LinkedBy]`, das die Entität der Collection und die Verknüpfungstabelle nennt. Die Spalten dieser Tabelle sind die Klassennamen in Snake Case, gefolgt von `_id`: `user_id`, `tag_id`. `column:` und `targetColumn:` legen andere fest. Eine Verknüpfungstabelle mit mehr als den beiden Schlüsseln wird als Entität gemappt. Dieselbe Tabelle kann von beiden Seiten gemappt werden, wie `$users` in `Tag` oben.

Ein Fremdschlüssel genügt, um eine Relation in beide Richtungen zu navigieren: die typisierte Eigenschaft auf der einen Seite, `#[ReferencedBy]` auf der anderen. Zwei Entitäten können auch gegenseitig einen Fremdschlüssel halten, mit einer typisierten Eigenschaft in jeder: Das sind zwei unabhängige Relationen, die nichts konsistent hält, und eine davon muss nullbar sein, um die erste Zeile einzufügen.

### Zusammengesetzte Primärschlüssel

`#[PrimaryKey]` an mehreren Eigenschaften ergibt einen zusammengesetzten Schlüssel. Eine mit einer Entität typisierte Eigenschaft kann eine davon sein oder die einzige, was zu einer Verknüpfungstabelle mit weiteren Spalten passt:

```php
use Eyrie\Mapping\Entity;
use Eyrie\Mapping\PrimaryKey;

#[Entity(table: 'order_lines')]
final class OrderLine
{
    public function __construct(
        #[PrimaryKey]
        public private(set) Order $order,
        #[PrimaryKey]
        public private(set) Product $product,
        public int $quantity,
    ) {
    }
}

$line = $db->from(OrderLine::class)->first();
echo $line->product->id;   // known without include()
$db->delete($db->reference(OrderLine::class, ['order' => 42, 'product' => 7]));
```

Die Relationen des Schlüssels werden als [Referenzen](writes.md#auf-eine-entität-verweisen-ohne-sie-zu-laden) geladen: Ihr eigener Schlüssel ist bekannt, und `include()` lädt den Rest.

Eine Relation zu einer solchen Entität hat eine Spalte für jeden Teil ihres Schlüssels:

```php
use Eyrie\Mapping\Entity;
use Eyrie\Mapping\ForeignKey;

#[Entity(table: 'shipments')]
final class Shipment
{
    public private(set) int $id;
    public OrderLine $line;           // line_order_id, line_product_id

    #[ForeignKey(['order' => 'old_order_id', 'product' => 'old_product_id'])]
    public ?OrderLine $replacement;
}
```

`#[ForeignKey]` gibt andere Namen an, pro Eigenschaft des Schlüssels. Zwei Relationen können eine Spalte teilen, etwa eine `tenant_id`, mit der jeder Schlüssel beginnt: Sie wird einmal geschrieben, und zwei verschiedene Werte werden abgelehnt. Ein in einem speziellen Typ gespeicherter Schlüssel, etwa `uuid`, deklariert ihn mit `#[Column(type: 'uuid')]`.

## In Abfragen navigieren

Eine Closure folgt einer Relation zu einer Entität mit `->` oder `?->`. Eyrie fügt für jede Relation des Pfads einen `LEFT JOIN` hinzu:

```php
$db->from(Order::class)->where(fn(Order $o) => $o->user->country?->code === 'GB');
```

Mehrere Closures, die dieselbe Relation navigieren, teilen sich einen Join. `$u->country === null` vergleicht die Spalte `country_id`.

`->` und `?->` ergeben denselben `LEFT JOIN`. Wenn die verknüpfte Zeile fehlt, sind ihre Eigenschaften in SQL `NULL`, so wie `?->` in PHP `null` ergibt. Schreibe `?->` bei einer nullbaren Relation, etwa `$u->country?->code`, damit die Closure ihre Bedeutung in PHP behält und die statische Analyse sie akzeptiert. Die Regeln für `null` stehen in den [Übersetzungsregeln](translation.md#null-werte).

Eine Collection wird mit den Array-Funktionen von PHP gelesen:

| PHP | Bedeutung | SQL |
|---|---|---|
| `array_any($u->orders, fn(Order $o) => $o->amount > 100)` | Mindestens eine Bestellung passt | `EXISTS (...)` |
| `array_all($u->orders, fn(Order $o) => $o->amount < 100)` | Jede Bestellung passt, oder es gibt keine | `NOT EXISTS (...)` |
| `count($u->orders)` | Anzahl der Bestellungen | `(SELECT COUNT(*) ...)` |

Die an `array_any()` und `array_all()` übergebene Closure kann die umgebenden Entitäten lesen:

```php
$db->from(User::class)->where(fn(User $u) => array_any($u->orders, fn(Order $o) => $o->amount > $u->age));
```

Relationen können auch in `orderBy()` und `select()` verwendet werden:

```php
$db->from(User::class)->select(fn(User $u) => ['email' => $u->email, 'orders' => count($u->orders)]);
```

Eine Relation wird mit einer Entität oder einer Referenz über den Primärschlüssel verglichen:

```php
$db->from(Order::class)->where(fn(Order $o) => $o->user === $user);
$db->from(Order::class)->where(fn(Order $o) => in_array($o->user, $users, true));
```

## Relationen laden

Eyrie lädt eine Relation nie von selbst. Eine nicht geladene Relation bleibt uninitialisiert, selbst wenn sie einen Standardwert hat oder nullbar ist. Das Lesen löst einen `Error` von PHP aus, `Typed property User::$country must not be accessed before initialization`: Eine versteckte Abfrage pro Entität (das „N+1“-Problem) kann nicht auftreten.

`include()` lädt Relationen mit den Entitäten:

```php
// One query: the user and the country are joined
$orders = $db->from(Order::class)->include(fn(Order $o) => $o->user->country)->toList();

// Two queries: the users, then all their orders at once
$users = $db->from(User::class)->include(fn(User $u) => $u->orders)->toList();

// Several relations
$users = $db->from(User::class)->include(fn(User $u) => [$u->orders, $u->country])->toList();
```

Eine Collection wird durch eine zweite Abfrage geladen, `WHERE user_id = ANY(?)` unter PostgreSQL und `WHERE user_id IN (...)` unter den anderen Datenbanken, unabhängig von der Anzahl der Benutzer. Sie ist nach Primärschlüssel sortiert, sofern sie keine eigene [Reihenfolge](#sortierte-und-indizierte-collections) hat. Eine fehlende Many-to-one-Relation ist `null`.

`include()` wird von `select()` ignoriert, das nur die benötigten Spalten liest.

Um eine Collection zu durchlaufen, gib eine zweite Closure an: Sie beginnt bei den Entitäten, die die erste erreicht, und so weiter.

```php
// Three queries: the tags, their users, and the orders of these users
$tags = $db->from(Tag::class)->include(fn(Tag $t) => $t->users, fn(User $u) => $u->orders)->toList();
```

Jede Collection kostet eine weitere Abfrage, unabhängig von der Anzahl der Entitäten. Um mehrere Relationen aus derselben Collection zu laden, gib ein Array zurück oder rufe `include()` mehrmals auf: Die Collection wird einmal geladen.

Um einen Teil einer Collection zu laden, filtere sie mit `array_filter()`. Die Bedingung kann die Relationen ihrer Entitäten verwenden, nicht aber den Besitzer der Collection:

```php
$users = $db->from(User::class)->include(fn(User $u) => array_filter($u->orders, fn(Order $o) => $o->amount > 100))->toList();
```

## Sortierte und indizierte Collections

`orderBy:` gibt die Reihenfolge einer Collection an und `indexBy:` ihre Schlüssel, auf `#[ReferencedBy]` und `#[LinkedBy]`:

```php
use Eyrie\Mapping\Entity;
use Eyrie\Mapping\LinkedBy;
use Eyrie\Mapping\ReferencedBy;

#[Entity(table: 'products')]
final class Product
{
    public int $id;

    /** @var list<Picture> */
    #[ReferencedBy(Picture::class, 'product', orderBy: ['position' => \SortDirection::Ascending])]
    public array $pictures;

    /** @var array<string, Translation> nach Locale */
    #[ReferencedBy(Translation::class, 'product', indexBy: 'locale')]
    public array $translations;

    /** @var array<string, Category> nach Name */
    #[LinkedBy(Category::class, table: 'product_categories', orderBy: ['name' => \SortDirection::Ascending], indexBy: 'name')]
    public array $categories;
}

$product = $db->from(Product::class)->include(fn(Product $p) => [$p->pictures, $p->translations])->first();
$product->translations['fr']->title;
```

- **`orderBy`:** Eigenschaften der Entität der Collection, jede mit einer `\SortDirection`, dem Enum von PHP 8.6 (unter PHP 8.4 und 8.5 über `symfony/polyfill-php86` verfügbar). Eine Eigenschaft eines Wertobjekts wird durch ihren Pfad benannt, etwa `'price.amount'`. Danach folgt der Primärschlüssel, sodass zwei Ladevorgänge dieselbe Reihenfolge ergeben. `null`-Werte kommen bei aufsteigender Sortierung zuletzt, wie bei [`orderBy()`](queries.md#sortieren).
- **`indexBy`:** eine Eigenschaft der Entität der Collection oder der Pfad einer Eigenschaft in einem Wertobjekt: ein `int`, ein `string` oder ein Backed Enum, das nicht null sein kann. Ihre Werte sind die Schlüssel des Arrays; bei einem Enum ist sein Wert der Schlüssel. Zwei Entitäten einer Collection mit demselben Schlüssel werfen eine `Eyrie\Exception\LogicException`: Füge ein `#[Unique]` auf der Eigenschaft und dem Fremdschlüssel hinzu, damit die Datenbank sie zuerst ablehnt.

Beide gelten für die von `include()` geladenen Collections, auch mit `array_filter()`. Eine unbekannte Eigenschaft, eine Relation oder ein Schlüssel, der null sein kann, wirft eine `Eyrie\Exception\MappingException`, wenn eine Abfrage die Collection einschließt, und wird vorher von der [PHPStan-Regel, `eyrie:lint`](code-tools.md#phpstan) und `eyrie:schema:check` gemeldet. In einer Abfrage lesen `array_any()`, `array_all()` und `count()` eine indizierte Collection wie jede andere.

## Aktuelle Einschränkungen

- Eine Many-to-many-Relation kann keine Entität verknüpfen, deren Primärschlüssel zusammengesetzt oder selbst eine Relation ist: Mappe ihre Verknüpfungstabelle mit einer Entität.
- Eine verknüpfte Entität, die von mehreren Zeilen oder mehreren Collections geteilt wird, ist in jeder davon ein anderes Objekt.
