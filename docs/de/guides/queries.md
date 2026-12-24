---
title: Abfragen schreiben
description: Mit Eyrie filtern, sortieren, paginieren und projizieren.
source_blob: ce2cac4bc5fe
---

Eine Abfrage beginnt mit `$db->from(Entity::class)` und verkettet Operatoren. Jeder Operator gibt eine neue Abfrage zurück: Eine Abfrage kann aufbewahrt und als Basis wiederverwendet werden.

```php
$active = $db->from(User::class)->where(fn(User $u) => $u->status === UserStatus::Active);

$recent = $active->orderByDescending(fn(User $u) => $u->createdAt)->take(10);
$adults = $active->where(fn(User $u) => $u->age >= 18);
```

## Filtern

`where()` erhält eine Closure mit einem Parameter, der Entität, und gibt eine Bedingung zurück. Mehrere `where()` werden mit `AND` verknüpft:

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

Von der Closure verwendete Variablen werden beim Ausführen der Abfrage gelesen und als SQL-Parameter gesendet: Sie werden nie in das SQL eingefügt.

## Sortieren

`orderBy()` sortiert aufsteigend, `orderByDescending()` absteigend. Jeder Aufruf fügt einen Sortierschlüssel hinzu:

```php
$db->from(User::class)
    ->orderByDescending(fn(User $u) => $u->createdAt)
    ->orderBy(fn(User $u) => strtolower($u->email));
```

`orderBy()` erhält auch eine `SortDirection`, das Enum aus PHP 8.6, das unter PHP 8.4 und 8.5 über `symfony/polyfill-php86` verfügbar ist:

```php
->orderBy(fn(User $u) => $u->age, \SortDirection::Descending)
```

## Paginieren

`skip()` und `take()` werden zu `OFFSET` und `LIMIT` übersetzt:

```php
$page = $db->from(User::class)->orderBy(fn(User $u) => $u->id)->skip(40)->take(20)->toList();
```

`page()` liest eine Seite per Cursor: Sie beginnt nach der letzten Zeile der vorherigen Seite, die die Datenbank in einem Index findet. Eine Seite weit hinten in der Liste ist so schnell wie die erste, während `OFFSET` alle Zeilen davor liest.

```php
$page = $db->from(User::class)
    ->orderByDescending(fn(User $u) => $u->createdAt)
    ->page(20, $cursor);

$page->items;    // die Benutzer der Seite
$page->next;     // Cursor der nächsten Seite, null auf der letzten
$page->previous; // Cursor der vorherigen Seite, null auf der ersten
```

Die erste Seite erhält keinen Cursor. Der Primärschlüssel schließt die Sortierung ab: Zwei gleichzeitig erstellte Benutzer stehen nie auf zwei Seiten. Ein Index auf den sortierten Spalten, dann dem Primärschlüssel, bedient die Abfrage.

Ein fehlerhafter Cursor, oder einer, der für eine Abfrage mit einer anderen Sortierung erstellt wurde, wirft eine `InvalidCursorException`: Beantworten Sie sie mit einem 400-Fehler. `page()` kann nicht auf `take()`, `skip()` oder `distinct()` folgen.

Der Cursor enthält die sortierten Werte einer Zeile in Base64, die jeder lesen kann: Paginieren Sie nicht per Cursor nach einem Wert, der privat bleiben muss.

## Projektionen

`select()` liest nur die benötigten Spalten und baut das Ergebnis direkt auf, ohne Entitäten zu erzeugen.

In eine Klasse, mit positionellen oder benannten Argumenten:

```php
$summaries = $db->from(User::class)
    ->select(fn(User $u) => new UserSummary($u->id, label: $u->firstName . ' ' . $u->lastName))
    ->toList();
```

In ein Array oder einen einzelnen Wert:

```php
$rows = $db->from(User::class)->select(fn(User $u) => ['id' => $u->id, 'email' => $u->email])->toList();
$emails = $db->from(User::class)->select(fn(User $u) => $u->email)->toList();
```

Eine unverändert ausgewählte Eigenschaft behält ihren PHP-Typ: Ein Datum ist ein `DateTimeImmutable`, ein Enum ein Enum-Case. Ein Wert, der nicht von der Entität abhängt, etwa eine Variable, wird an das Ergebnis übergeben, ohne die Datenbank zu durchlaufen.

`distinct()` behält von gleichen Ergebnissen nur eines:

```php
$codes = $db->from(User::class)->select(fn(User $u) => $u->country?->code)->distinct()->toList();
```

## Zählen und aggregieren

Diese Methoden führen die Abfrage aus und geben einen einzelnen Wert zurück. Sie berücksichtigen `where()`, `take()` und `skip()`:

| Methode | Rückgabe |
|---|---|
| `count()` | Die Anzahl der Zeilen |
| `any()`, `any(fn(Order $o) => ...)` | Ob eine Zeile zutrifft |
| `sum(fn(Order $o) => $o->amount)` | Die Summe, `0` ohne Zeilen, wie `array_sum([])` |
| `average(fn(Order $o) => $o->amount)` | Der Durchschnitt als `float`, oder `null` ohne Zeilen |
| `min(...)`, `max(...)` | Der kleinste oder größte Wert, oder `null` ohne Zeilen. Eine Eigenschaft behält ihren PHP-Typ, etwa ein Datum |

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

### Gruppen filtern und sortieren

Nach `groupBy()` gelten die Operatoren für die Gruppen: `where()`, `orderBy()`, `take()`, `skip()` und `count()`, deren Closures das Ergebnis jeder Gruppe erhalten. Ein `where()` vor `groupBy()` filtert die Zeilen.

```php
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

Eine Closure liest die Schlüssel eines Arrays, die Promoted-Parameter eines Konstruktors oder bei einem einzelnen Wert den Parameter selbst. Ohne `orderBy()` und bei gleichen Ergebnissen sind die Gruppen nach Schlüssel sortiert.

Datumswerte werden nach dem Text von `format()` gruppiert, in der Zeitzone von PHP:

```php
$byMonth = $db->from(Order::class)->groupBy(
    fn(Order $o) => $o->placedAt->format('Y-m'),
    fn(string $month, array $orders) => ['month' => $month, 'total' => array_sum(array_column($orders, 'amount'))],
)->toList();
```

## Andere Entitäten

Eine Closure kann eine Entität abfragen, die keine Relation verbindet, mit `where()` und danach `any()`, `count()`, `sum()`, `average()`, `min()` oder `max()`. Auch die Liste einer anderen Abfrage wird in derselben Anweisung gelesen:

```php
$db->from(User::class)->where(fn(User $u) => $db->from(Ban::class)->any(fn(Ban $b) => $b->email === $u->email));
// WHERE EXISTS (SELECT 1 FROM "bans" s1 WHERE (s1."email" = t0."email"))

$db->from(Product::class)->where(fn(Product $p) => $p->price > $db->from(Offer::class)->where(fn(Offer $o) => $o->sku === $p->sku)->max(fn(Offer $o) => $o->price));

$big = $db->from(Order::class)->where(fn(Order $o) => $o->amount > 1000)->select(fn(Order $o) => $o->user->id);
$db->from(User::class)->where(fn(User $u) => in_array($u->id, $big->toList(), true));
// WHERE t0."id" IN (SELECT ...)
```

Im Speicher führen diese Closures für jedes Element eine Abfrage aus, mit demselben Ergebnis.

## Zur Laufzeit filtern und sortieren

Ein von einem Client gewählter Filter oder eine Sortierung, etwa ein Feldname in einem Query-String, ist keine im Code geschriebene Closure. `wherePath()` und `orderByPath()` erhalten stattdessen den Pfad einer Eigenschaft:

```php
$query = $db->from(User::class)
    ->wherePath('age', '>=', 18)
    ->wherePath('email', 'startsWith', $search, ignoreCase: true)
    ->wherePath('country.code', 'in', ['FR', 'GB'])
    ->orderByPath('createdAt', \SortDirection::Descending);
```

Der Pfad wird anhand des Mappings geprüft und kann Many-to-One-Relationen folgen. Der Wert wird immer als Parameter gesendet. Operatoren: `=`, `<>`, `<`, `<=`, `>`, `>=`, `in`, `startsWith`, `endsWith` und `contains`.

## Soft Delete und Mandanten

Zwei Attribute blenden Zeilen in jeder Abfrage einer Entität aus, auch in den Joins und Unterabfragen, und prüfen die Schreibvorgänge.

```php
use Eyrie\Mapping\SoftDelete;
use Eyrie\Mapping\Tenant;

#[Entity(table: 'invoices')]
final class Invoice
{
    #[Tenant]
    public Customer $tenant;                         // or a column: public int $tenantId

    #[SoftDelete]
    public ?\DateTimeImmutable $deletedAt = null;
    // ...
}
```

**Soft Delete.** Die Zeilen, deren Löschdatum gesetzt ist, werden in den Abfragen der Entität, in den von `include()` geladenen Collections sowie in `array_any()`, `array_all()` und `count()` auf einer Collection ausgelassen. Eine über eine Many-to-One-Relation erreichte Entität wird weiterhin gelesen, wenn sie gelöscht ist: Die Rechnung eines gelöschten Kunden behält ihren Kunden.

```php
$db->softDelete($invoice);                                   // writes the date, and gives it to the entity
$db->restore($invoice);
$db->from(Invoice::class)->where(fn(Invoice $i) => $i->total === 0)->softDelete();
$db->from(Invoice::class)->withDeleted()->toList();          // the deleted rows too
$db->from(Invoice::class)->onlyDeleted()->toList();
```

`delete()` löscht die Zeile weiterhin.

**Mandanten.** Eine Abfrage oder ein Schreibvorgang auf einer Entität mit einem `#[Tenant]` braucht den Mandanten der Anfrage und wirft ohne ihn eine Exception:

```php
$db = $db->forTenant($customer);     // an entity, or the value of the column: an id, a Uuid, an enum
$db->from(Invoice::class)->toList(); // WHERE t0."tenant_id" = ?
$db->allTenants();                   // every tenant: administration, commands
```

- Die Bedingung wird zu den Abfragen der Entität, ihren Collections und Unterabfragen sowie zu den Joins hinzugefügt, die sie erreichen, auch denen von `orderByPath()` und `wherePath()`.
- `insert()` gibt einer Entität, deren Eigenschaft nicht initialisiert ist, den Mandanten und lehnt eine Entität eines anderen Mandanten ab.
- `update()`, `delete()` und `softDelete()` einer Entität ändern nur eine Zeile des Mandanten: Andernfalls werfen sie eine `StaleEntityException`.
- `link()` und `unlink()` lehnen eine Entität oder ein Ziel eines anderen Mandanten ab.
- Der Schlüssel von `upsert()` muss die Mandanten-Eigenschaft enthalten.
- `forTenant()` gibt eine Kopie der Datenbank zurück, wie `filtered()`: Erstelle sie für jede Anfrage.

Ein `#[Unique]` der Entität sollte den Mandanten enthalten: `eyrie:schema:check` warnt vor einem, der ihn nicht enthält, da zwei Mandanten nicht denselben Wert haben könnten.

## Filter für jede Abfrage

Für andere Bedingungen, die jede Abfrage einer Entität haben muss, schreibe einen Filter:

```php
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

`filtered()` gibt eine Kopie der Datenbank zurück: Die übergebene bleibt unverändert, und die Kopie teilt ihre Verbindung und ihre Transaktion. Erstelle sie für jede Anfrage, ausgehend vom aktuellen Benutzer: Ein Filter, der in einem geteilten Service gehalten wird, würde im Worker-Modus an die nächste Anfrage weitergegeben. Die Anleitungen für [Symfony](symfony.md#nach-dem-aktuellen-benutzer-filtern) und [Laravel](laravel.md#nach-dem-aktuellen-benutzer-filtern) zeigen, wo.

Die Bedingungen werden zu den Abfragen der Entität hinzugefügt, zu ihren Aggregaten, Seiten und Gruppen, zu den mengenbasierten `update()` und `delete()` und zu den von `include()` geladenen Collections. Sie werden nicht hinzugefügt zu:

- `insert()`, `update()`, `delete()` und `upsert()` von Entitäten, die die übergebenen Objekte schreiben;
- `reference()`, `call()` und rohem SQL.

Eine Abfrage, die eine gefilterte Entität über eine Relation zu einer Entität liest, in einer Bedingung, einer Projektion, einer Sortierung oder `include()`, oder über `array_any()` auf einer Collection, wirft eine Exception: Die Bedingung kann dort noch nicht hinzugefügt werden, und die Abfrage würde Zeilen liefern, die der Filter verbirgt. Frage die gefilterte Entität selbst ab, oder entferne den Filter mit `unfiltered()`. Die Attribute für [Soft Delete und Mandanten](#soft-delete-und-mandanten) haben diese Einschränkung nicht.

Unter PostgreSQL prüft [Row-Level Security][rls] eine Bedingung in der Datenbank selbst, auch für rohes SQL und die anderen Clients.

Eine Bedingung, die keine Frage der Sicherheit ist, kann ebenfalls einmal geschrieben und an `where()` übergeben werden:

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

## Eine Abfrage ausführen

| Methode | Rückgabe |
|---|---|
| `toList()` | Alle Zeilen, als Entitäten oder als Projektion |
| `first()` | Die erste Zeile oder `null` |
| `foreach ($query as $result)` | Die Ergebnisse einzeln, in Blöcken gelesen |
| `toSql()` | Das SQL und seine Parameter, ohne die Abfrage auszuführen |

### Viele Zeilen lesen

`toList()` hält alle Ergebnisse im Speicher. Ein `foreach` über die Abfrage liest sie in Blöcken von 1000, mit ihren Relationen:

```php
foreach ($db->from(Order::class)->include(fn(Order $o) => $o->lines) as $order) {
    fputcsv($file, $export->row($order));
}
```

### Zeilen sperren

`forUpdate()` sperrt die Zeilen bis zum Ende der Transaktion, damit keine andere sie in der Zwischenzeit ändert. Mit `skipLocked: true` werden die von einer anderen Transaktion gesperrten Zeilen ausgelassen, sodass sich mehrere Worker eine Warteschlange teilen können:

```php
$db->transaction(function (Database $db) {
    $jobs = $db->from(Job::class)->where(fn(Job $j) => !$j->done)->take(10)->forUpdate(skipLocked: true)->toList();
    // ...
});
```

`forShare()` sperrt die Zeilen ebenfalls, teilt die Sperre aber mit den anderen Lesern: Sie können die Zeilen weiterhin lesen und gemeinsam sperren, nur eine Änderung oder `forUpdate()` wartet. So bleiben Zeilen unverändert, solange sich die Transaktion auf sie stützt, etwa der Bestand der Produkte einer Bestellung.

Mit `noWait: true` wirft eine Zeile, die eine andere Transaktion gesperrt hat, sofort eine `LockNotAvailableException`, statt zu warten. PostgreSQL bricht dann die Transaktion ab, MySQL und MariaDB nicht: Führen Sie die Abfrage in einer verschachtelten Transaktion aus, deren Savepoint zurückgesetzt wird, um auf allen Datenbanken gleich weiterzumachen:

```php
$db->transaction(function (Database $db) use ($id) {
    try {
        $account = $db->transaction(fn(Database $db) => $db->from(Account::class)->where(fn(Account $a) => $a->id === $id)->forUpdate(noWait: true)->first());
    } catch (LockNotAvailableException) {
        // ein anderer Benutzer bearbeitet dieses Konto
    }
    // die Transaktion geht weiter
});
```

[rls]: https://www.postgresql.org/docs/current/ddl-rowsecurity.html
