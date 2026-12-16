---
title: Relationen
description: Relationen zwischen Entitäten mappen, in Abfragen navigieren und laden.
source_blob: 7f1312b324c9
---

Eyrie mappt Many-to-One-, One-to-Many-, One-to-One- und Many-to-Many-Relationen. Abfragen navigieren sie mit einfachem PHP, und `include()` lädt sie.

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

- **Many-to-One:** eine Eigenschaft, deren Typ eine Entität ist. Ihre Spalte ist der Eigenschaftsname in Snake Case, gefolgt von `_id`: `user_id`, `country_id`. `#[ForeignKey('owner_id')]` legt eine andere Spalte fest. Ein nullable Typ wie `?Country` wird auf eine nullable Spalte gemappt.
- **One-to-Many:** eine `array`-Eigenschaft mit `#[ReferencedBy]`, das die Entität der Collection und ihre zurückverweisende Many-to-One-Eigenschaft angibt.
- **Primärschlüssel:** die Eigenschaft `id` oder die mit `#[PrimaryKey]` markierte Eigenschaft.

Die beiden anderen Arten von Relationen:

```php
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

- **One-to-One:** Die Entität mit dem Fremdschlüssel mappt ihn als Many-to-One-Relation, hier `public User $user;` in `Profile`. Die andere hat eine Eigenschaft mit nullable Typ und `#[ReferencedBy]`, das diese Eigenschaft benennt.
- **Many-to-Many:** eine `array`-Eigenschaft mit `#[LinkedBy]`, das die Entität der Collection und die Verknüpfungstabelle benennt. Die Spalten dieser Tabelle sind die Klassennamen in Snake Case gefolgt von `_id`: `user_id`, `tag_id`. `column:` und `targetColumn:` legen andere fest. Eine Verknüpfungstabelle, die mehr als die beiden Schlüssel enthält, wird als Entität gemappt.

Ein einziger Fremdschlüssel genügt, um eine Relation in beide Richtungen zu navigieren: die typisierte Eigenschaft auf der einen Seite, `#[ReferencedBy]` auf der anderen. Zwei Entitäten können auch jeweils einen Fremdschlüssel aufeinander haben, mit je einer typisierten Eigenschaft: Das sind dann zwei unabhängige Relationen, deren Konsistenz nichts sicherstellt, und eine davon muss nullable sein, um die erste Zeile einzufügen.

### Zusammengesetzte Primärschlüssel

`#[PrimaryKey]` an mehreren Eigenschaften bildet einen zusammengesetzten Schlüssel. Eine mit einer Entität typisierte Eigenschaft kann dazugehören oder die einzige sein, was für eine Verknüpfungstabelle mit weiteren Spalten passt:

```php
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

Die Relationen des Schlüssels werden als [Referenzen](writes.md) geladen: Ihr eigener Schlüssel ist bekannt, und `include()` lädt den Rest.

Eine Relation zu einer solchen Entität hat eine Spalte für jede Spalte ihres Schlüssels:

```php
#[Entity(table: 'shipments')]
final class Shipment
{
    public private(set) int $id;
    public OrderLine $line;           // line_order_id, line_product_id

    #[ForeignKey(['order' => 'old_order_id', 'product' => 'old_product_id'])]
    public ?OrderLine $replacement;
}
```

`#[ForeignKey]` gibt andere Namen, nach Eigenschaft des Schlüssels. Zwei Relationen können sich eine Spalte teilen, etwa eine `tenant_id`, mit der jeder Schlüssel beginnt: Sie wird einmal geschrieben, und zwei verschiedene Werte werden abgelehnt. Ein in einem besonderen Typ wie `uuid` gespeicherter Schlüssel gibt ihn mit `#[Column(type: 'uuid')]` an.

## In Abfragen navigieren

Eine Closure folgt einer Relation zu einer einzelnen Entität mit `->` oder `?->`. Eyrie fügt für jede Relation des Pfads einen `LEFT JOIN` hinzu:

```php
$db->from(Order::class)->where(fn(Order $o) => $o->user->country?->code === 'GB');
```

Mehrere Closures, die dieselbe Relation navigieren, teilen sich einen Join. `$u->country === null` vergleicht die Spalte `country_id`.

Eine Collection wird mit den Array-Funktionen von PHP gelesen:

| PHP | Bedeutung | SQL |
|---|---|---|
| `array_any($u->orders, fn(Order $o) => $o->amount > 100)` | Mindestens eine Bestellung trifft zu | `EXISTS (...)` |
| `array_all($u->orders, fn(Order $o) => $o->amount < 100)` | Jede Bestellung trifft zu, oder es gibt keine | `NOT EXISTS (...)` |
| `count($u->orders)` | Anzahl der Bestellungen | `(SELECT COUNT(*) ...)` |

Die an `array_any()` und `array_all()` übergebene Closure kann die umgebenden Entitäten lesen:

```php
$db->from(User::class)->where(fn(User $u) => array_any($u->orders, fn(Order $o) => $o->amount > $u->age));
```

Relationen können auch in `orderBy()` und `select()` verwendet werden:

```php
$db->from(User::class)->select(fn(User $u) => ['email' => $u->email, 'orders' => count($u->orders)]);
```

Eine Relation wird über den Primärschlüssel mit einer Entität oder einer Referenz verglichen:

```php
$db->from(Order::class)->where(fn(Order $o) => $o->user === $user);
$db->from(Order::class)->where(fn(Order $o) => in_array($o->user, $users, true));
```

## Relationen laden

Eyrie lädt eine Relation nie von selbst. Eine nicht geladene Relation bleibt auch mit einem Standardwert nicht initialisiert, und sie zu lesen löst einen `Error` aus: Eine versteckte Abfrage pro Entität (das „N+1“-Problem) kann nicht auftreten.

`include()` lädt Relationen zusammen mit den Entitäten:

```php
// One query: the user and the country are joined
$orders = $db->from(Order::class)->include(fn(Order $o) => $o->user->country)->toList();

// Two queries: the users, then all their orders at once
$users = $db->from(User::class)->include(fn(User $u) => $u->orders)->toList();

// Several relations
$users = $db->from(User::class)->include(fn(User $u) => [$u->orders, $u->country])->toList();
```

Eine Collection wird unabhängig von der Anzahl der Benutzer durch eine zweite Abfrage geladen, `WHERE user_id = ANY(...)`, sortiert nach Primärschlüssel. Eine fehlende Many-to-One-Relation ist `null`.

`include()` wird von `select()` ignoriert, das nur die benötigten Spalten liest.

Um durch eine Collection zu navigieren, übergib eine zweite Closure: Sie beginnt bei den Entitäten, die die erste erreicht, und so weiter.

```php
// Three queries: the tags, their users, and the orders of these users
$tags = $db->from(Tag::class)->include(fn(Tag $t) => $t->users, fn(User $u) => $u->orders)->toList();
```

Jede Collection benötigt eine weitere Abfrage, unabhängig von der Anzahl der Entitäten. Um mehrere Relationen derselben Collection zu laden, gib ein Array zurück oder rufe `include()` mehrmals auf: Die Collection wird nur einmal geladen.

Um einen Teil einer Collection zu laden, filtere sie mit `array_filter()`. Die Bedingung kann die Relationen ihrer Entitäten verwenden, aber nicht den Besitzer der Collection:

```php
$users = $db->from(User::class)->include(fn(User $u) => array_filter($u->orders, fn(Order $o) => $o->amount > 100))->toList();
```

## Aktuelle Einschränkungen

- Eine Many-to-Many-Relation kann keine Entität verknüpfen, deren Primärschlüssel zusammengesetzt oder selbst eine Relation ist: Bilde ihre Verknüpfungstabelle mit einer Entität ab.
- Eine verknüpfte Entität, die mehrere Zeilen oder mehrere Collections gemeinsam haben, ist in jeder von ihnen ein anderes Objekt.
