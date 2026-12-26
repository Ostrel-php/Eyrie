---
title: Daten schreiben
description: Entitäten einfügen, aktualisieren und löschen, viele Zeilen auf einmal ändern, Änderungen verfolgen und Transaktionen verwenden.
source_blob: 702457837f68
---

Eyrie schreibt nur, worum du bittest, wann du darum bittest: Es gibt keine Unit of Work, die jede geladene Entität schreibt. Jede Methode dieser Seite sendet ihre Anweisungen sofort und kehrt zurück, wenn die Datenbank geantwortet hat.

Die Beispiele verwenden die Entitäten `User`, `Order` und `Tag` aus [Relationen mappen](relations.md#relationen-mappen), und `$db` ist eine `Eyrie\Database` ([Erste Schritte](../getting-started.md#das-datenbankobjekt-erstellen)). `Country`, `Product`, `Stock` und `Profile` werden unten definiert. Andere Entitäten, etwa `Customer`, `OrderLine` oder `Invoice`, sind gewöhnliche, auf dieselbe Weise gemappte Entitäten: Nur das, was auf dieser Seite zählt, wird gezeigt.

## Entitäten einfügen, aktualisieren und löschen

```php
use Eyrie\Database;
use Eyrie\Mapping\Entity;

$country = new Country('FR', 'France');
$db->insert($country);       // INSERT ... RETURNING "id"
echo $country->id;           // assigned by the database

$user->email = 'ada@example.com';
$db->update($user);          // UPDATE "users" SET ... WHERE "id" = ?

$db->delete($user);          // DELETE FROM "users" WHERE "id" = ?
```

`insert()`, `update()` und `delete()` erhalten eine oder mehrere Entitäten.

- Nur initialisierte Eigenschaften werden geschrieben. Eine uninitialisiert gelassene Eigenschaft behält beim Einfügen ihren Standardwert aus der Datenbank und wird beim Aktualisieren nicht geändert.
- Eine Many-to-one-Relation wird als ihr Fremdschlüssel geschrieben, aus dem Primärschlüssel der verknüpften Entität. Diese Entität muss vorher oder im selben Aufruf eingefügt werden.
- Collections werden nicht geschrieben: Füge jede Entität einer Collection einzeln ein oder aktualisiere sie einzeln.
- Die Reihenfolge der Argumente spielt keine Rolle: `$db->insert($line, $order, $customer)` fügt den Kunden, die Bestellung und dann die Zeile ein, und `delete()` tut das Gegenteil. Eine nicht übergebene Entität wird nie geschrieben, selbst wenn eine andere auf sie verweist: `$db->insert($order, ...$order->lines)`.
- Die Entitäten einer Klasse werden mit einer Anweisung eingefügt: `$db->insert(...$countries)` fügt 1.000 Entitäten in wenigen Millisekunden ein.
- `update()` schreibt jede initialisierte Spalte, ob sie sich geändert hat oder nicht. Um nur die geänderten Spalten zu schreiben, siehe [Änderungen verfolgen](#änderungen-verfolgen).
- Eine Relation, die `include()` als `null` gelesen hat, weil ein Filter oder der Mandant ihre Entität verbirgt, behält ihren Fremdschlüssel. Das gilt nicht für einen `clone` und nicht für eine aus einer Session oder einem Cache zurückgeholte Entität: `update()` löscht den Fremdschlüssel, es sei denn, die Kopie wird [verfolgt](queries.md#eine-kopie-einer-entität-mit-einer-verborgenen-relation-aktualisieren).

Eine von der Datenbank generierte id kann ohne Konstruktorargument deklariert werden, mit der asymmetrischen Sichtbarkeit von PHP 8.4: Sie kann überall gelesen werden, und nur Eyrie weist sie zu.

```php
#[Entity(table: 'countries')]
final class Country
{
    public private(set) int $id;

    public function __construct(public string $code, public string $name)
    {
    }
}
```

### Alles oder nichts

Wenn ein Aufruf mehrere Entitäten erhält, laufen seine Anweisungen in einer Transaktion: Entweder wird jede Entität geschrieben oder keine. Das gilt für `insert()`, `update()`, `delete()`, `softDelete()`, `restore()` und `Tracker::save()`. Innerhalb einer eigenen [Transaktion](#transaktionen) verwendet der Aufruf einen Savepoint, sodass ein Fehler nur die Anweisungen dieses Aufrufs zurückrollt.

Ein Aufruf mit einer einzigen Entität führt seine Anweisung ohne Transaktion aus: Eine Anweisung ist bereits atomar.

Nach einem Fehler stellt Eyrie die Eigenschaften wieder her, die die zurückgerollten Schreibvorgänge geändert hatten, etwa eine Version oder ein Löschdatum: Die Entitäten können erneut geschrieben werden. Eine Entität, die vor dem Fehler eingefügt wurde, behält den Primärschlüssel, den die Datenbank ihr gegeben hat, obwohl die Datenbank sie zurückgerollt hat: Erstelle die Entitäten neu oder lade sie erneut, bevor du sie wieder einfügst.

Mehrere Aufrufe werden nicht gruppiert: Wenn ein zweiter Aufruf fehlschlägt, bleibt der erste geschrieben. Um verschiedene Aufrufe zu gruppieren, führe sie in [`$db->transaction()`](#transaktionen) aus.

### Eine Zeile, die nicht mehr existiert

`update()` und `delete()` finden die Zeile über ihren Primärschlüssel. Wenn keine Zeile diesen Schlüssel hat, weil eine andere Anfrage sie gelöscht hat, wird nichts geschrieben und kein Fehler ausgelöst.

Zwei Fälle lösen stattdessen eine `Eyrie\Exception\StaleEntityException` aus:

- Die Entität hat ein [`#[Version]`](#gleichzeitige-änderungen-erkennen): Das ist der Weg, die Änderung zu erkennen;
- die Entität hat ein [`#[Tenant]`](soft-delete-and-tenants.md#mandanten), der Datenbank wurde mit `forTenant()` ein Mandant gegeben, und die Zeile fehlt oder gehört zu einem anderen Mandanten.

### Fehler der Datenbank

Die Datenbank prüft ihre eigenen Constraints. Ein doppelter Wert eines Primärschlüssels oder eines eindeutigen Index, ein Fremdschlüssel, der auf keine Zeile verweist (oder beim Löschen eine Zeile, auf die noch verwiesen wird), oder ein `null` in einer `NOT NULL`-Spalte löst die `\PDOException` von PDO aus, mit dem SQLSTATE der Datenbank in `getCode()` (etwa `23505` für einen doppelten Schlüssel unter PostgreSQL, `23000` unter MySQL und MariaDB). Siehe [Fehler und Fehlerbehebung](errors.md).

## Über einen eindeutigen Schlüssel einfügen oder aktualisieren

`upsert()` fügt die Entitäten ein, deren Schlüssel nicht in der Tabelle ist, und aktualisiert die Zeilen, die ihn haben, mit einer Anweisung:

```php
use Eyrie\Mapping\Entity;
use Eyrie\Mapping\Unique;

#[Entity(table: 'products')]
#[Unique('sku')]
final class Product
{
    public private(set) int $id;

    public function __construct(public string $sku, public string $name, public int $price)
    {
    }
}

#[Entity(table: 'stocks')]
#[Unique('product', 'warehouse')]
final class Stock
{
    public private(set) int $id;

    public function __construct(public Product $product, public string $warehouse, public int $quantity)
    {
    }
}

$db->upsert(fn(Product $p) => $p->sku, ...$products);
// INSERT INTO "products" (...) VALUES (...), (...) ON CONFLICT ("sku") DO UPDATE SET "name" = EXCLUDED."name", ...

$db->upsert(fn(Stock $s) => [$s->product, $s->warehouse], ...$stocks);   // a key of several properties
```

`insertMissing()` erhält dieselben Argumente und lässt die bestehenden Zeilen unverändert.

- Der Schlüssel ist der Primärschlüssel oder ein `#[Unique]` der Entität: Die Datenbank findet die Zeile über ihren eindeutigen Index. Ein partielles `#[Unique(where: ...)]` funktioniert unter PostgreSQL und SQLite. Ein anderer Schlüssel löst eine `Eyrie\Exception\LogicException` aus.
- Jede Spalte, die `insert()` schreiben würde, wird aktualisiert, außer dem Schlüssel und dem Primärschlüssel. Nach dem Aufruf hat jede Entität den Primärschlüssel und die berechneten Werte ihrer Zeile, ob sie eingefügt oder aktualisiert wurde.
- Mit einem [`#[SoftDelete]`](soft-delete-and-tenants.md#soft-delete) stellt `upsert()` die gelöschte Zeile mit dem Schlüssel wieder her: Ein Import bringt zurück, was ein Benutzer gelöscht hatte.
- Eine uninitialisierte Eigenschaft behält den Wert der bestehenden Zeile. Ihre Spalte muss einen Standardwert haben oder `null` akzeptieren: Die Datenbank prüft die Zeile, die sie einfügen würde, auch wenn sie eine andere aktualisiert.
- Die Entitäten eines Aufrufs werden in einer Transaktion geschrieben, auch wenn es nur eine ist: alle oder keine. Ein Aufruf ohne Entitäten tut nichts.

Manche Aufrufe werden abgelehnt, bevor etwas an die Datenbank gesendet wird:

| Aufruf | Exception |
|---|---|
| Entitäten verschiedener Klassen: Ein Aufruf erhält eine Klasse | `Eyrie\Exception\InvalidArgumentException` |
| Zwei Entitäten mit demselben Schlüssel in einem Aufruf | `Eyrie\Exception\InvalidArgumentException` |
| Eine Entität mit einem `#[Version]`: Die Version der bestehenden Zeile kann nicht geprüft werden. Verwende `insert()` und `update()` | `Eyrie\Exception\LogicException` |
| Mit `insertMissing()` eine Entität mit einem `#[SoftDelete]`, es sei denn, das `#[Unique]` lässt die gelöschten Zeilen aus: Eine gelöschte Zeile hätte den Schlüssel, und keine Abfrage würde sie zurückgeben | `Eyrie\Exception\LogicException` |
| Mit einem `#[Unique]`, das die gelöschten Zeilen auslässt, eine Entität, deren Löschdatum gesetzt ist: Jeder Aufruf würde sie erneut einfügen | `Eyrie\Exception\LogicException` |
| Eine Entität mit einem [`#[Tenant]`](soft-delete-and-tenants.md#mandanten), deren Schlüssel die Mandanteneigenschaft nicht enthält | `Eyrie\Exception\LogicException` |
| Unter MySQL und MariaDB eine Entität mit einem anderen eindeutigen Schlüssel oder eine, die ihren Primärschlüssel angibt (siehe unten) | `Eyrie\Exception\LogicException` |

MySQL und MariaDB aktualisieren die Zeile, die für einen beliebigen eindeutigen Schlüssel der Tabelle denselben Wert hat, nicht nur für den angegebenen: Deshalb lehnt `upsert()` dort eine Entität ab, die einen anderen eindeutigen Schlüssel hat. MySQL gibt keine Schlüssel zurück: Eine zweite Abfrage liest sie.

## Soft Delete von Entitäten

Eine Entität mit einer `#[SoftDelete]`-Eigenschaft kann als gelöscht markiert und aus den Abfragen ausgeblendet werden, statt gelöscht zu werden:

```php
$db->softDelete($invoice);   // UPDATE "invoices" SET "deleted_at" = ? WHERE "id" = ?
$db->restore($invoice);      // UPDATE "invoices" SET "deleted_at" = NULL WHERE "id" = ?
```

Beide erhalten eine oder mehrere Entitäten und lösen für eine Entität ohne `#[SoftDelete]` eine `Eyrie\Exception\LogicException` aus. `delete()` löscht die Zeile weiterhin. Das Mapping, die Abfragen und das mengenbasierte `softDelete()` werden in [Soft Delete](soft-delete-and-tenants.md#soft-delete) beschrieben.

## Auf eine Entität verweisen, ohne sie zu laden

`reference()` liefert eine Entität, von der nur der Primärschlüssel bekannt ist, um eine Relation zu schreiben oder eine Zeile zu löschen:

```php
$customer = $db->reference(Customer::class, 5);   // no query
$db->insert(new Order($customer, amount: 120));
$db->delete($db->reference(Order::class, 42));

$line = $db->reference(OrderLine::class, ['order' => 42, 'product' => 7]);   // a composite key, by property
```

- Das Lesen einer anderen Eigenschaft als des Primärschlüssels löst eine `Eyrie\Exception\LogicException` aus: `This Customer is a reference: only its primary key is known, load it to read the rest`. Nichts wird hinter deinem Rücken geladen.
- Ein zusammengesetzter Schlüssel wird als Array angegeben, pro Eigenschaft. Ein einzelner Wert für einen zusammengesetzten Schlüssel oder ein fehlender Wert löst eine `Eyrie\Exception\InvalidArgumentException` aus.
- Ein nicht existierender Schlüssel wird von `reference()` nicht geprüft: Der Fremdschlüssel der Datenbank lehnt ihn ab, wenn die Relation geschrieben wird (eine `\PDOException`).

## Entitäten verknüpfen

Die Zeilen der Verknüpfungstabelle einer Many-to-many-Relation werden mit `link()` hinzugefügt und mit `unlink()` entfernt:

```php
$db->link($user, fn(User $u) => $u->tags, $math, $compiler);   // INSERT INTO "user_tags" ...
$db->unlink($user, fn(User $u) => $u->tags, $math);            // DELETE FROM "user_tags" ...
```

Beide geben die Anzahl der hinzugefügten oder entfernten Zeilen zurück. Eine bereits bestehende Verknüpfung bleibt erhalten, sofern die Tabelle einen Primärschlüssel oder eine Unique-Constraint auf ihren beiden Spalten hat. Die Eigenschaft `$user->tags` wird nicht geändert, und die verknüpften Entitäten selbst werden weder eingefügt noch gelöscht.

- Eine Closure, die keine Many-to-many-Eigenschaft der Entität nennt, löst eine `Eyrie\Exception\LogicException` aus.
- Ein Ziel, das nicht von der Klasse der Relation ist, löst eine `Eyrie\Exception\InvalidArgumentException` aus.
- Mit [`forTenant()`](soft-delete-and-tenants.md#mandanten) löst eine Entität oder ein Ziel eines anderen Mandanten eine `Eyrie\Exception\LogicException` aus.

## Viele Zeilen auf einmal ändern

`delete()` und `update()` auf einer Abfrage ändern jede passende Zeile mit einer Anweisung, ohne die Entitäten zu laden:

```php
$deleted = $db->from(Order::class)->where(fn(Order $o) => $o->amount < 50)->delete();

$updated = $db->from(User::class)
    ->where(fn(User $u) => $u->status === UserStatus::Active)
    ->update(fn(User $u) => ['age' => $u->age + 1, 'status' => UserStatus::Pending]);
```

- Beide geben die Anzahl der Zeilen zurück.
- Die Schlüssel des von der `update()`-Closure zurückgegebenen Arrays sind Eigenschaftsnamen, keine Spaltennamen: `'createdAt'`, nicht `'created_at'`.
- Die neuen Werte können nur aus den Spalten der Entität selbst berechnet werden.
- Der Filter kann Relationen navigieren und `orderBy()`, `take()` und `skip()` verwenden: Die Zeilen werden dann über den Primärschlüssel in einer Unterabfrage ausgewählt.
- Die Zeilen, die eine Abfrage nicht zurückgibt, werden ebenfalls nicht geändert: durch ein `#[SoftDelete]` ausgeblendete Zeilen (verwende `withDeleted()`, um sie einzuschließen), Zeilen eines anderen Mandanten und durch einen [Filter](queries.md#filter-für-jede-abfrage) ausgeschlossene Zeilen. Siehe [Soft Delete](soft-delete-and-tenants.md#soft-delete).
- Bei einer Entität mit einem `#[Version]` erhöht `update()` die Version jeder Zeile, ohne sie zu prüfen.
- Geladene Entitäten werden nicht geändert: Lade sie erneut, um die neuen Werte zu sehen.

## Änderungen verfolgen

`track()` erstellt einen Snapshot der übergebenen Entitäten. `save()` schreibt dann nur die geänderten Spalten:

```php
$changes = $db->track($user);
$user->nickname = 'ada';
$changes->save();            // UPDATE "users" SET "nickname" = ? WHERE "id" = ?
```

- `save()` führt ein `UPDATE` für jede geänderte Entität aus, alle in einer Transaktion: Jede Änderung wird geschrieben oder keine. Es gibt die Anzahl der aktualisierten Entitäten zurück. Eine Entität ohne Änderungen sendet nichts.
- Nach `save()` enthalten die Snapshots die geschriebenen Werte: Ein zweites `save()` ohne neue Änderungen schreibt nichts.
- `save()` löst eine `Eyrie\Exception\StaleEntityException` aus, wenn eine Entität mit einem `#[Version]` seit dem Laden geändert oder gelöscht wurde, und eine `\PDOException`, wenn die Datenbank einen Wert ablehnt.
- Nur die an `track()` übergebenen Entitäten werden verglichen. Um später Entitäten hinzuzufügen, etwa eine nach dem Erstellen des Trackers eingefügte, rufe `track()` auf dem Tracker selbst auf:

```php
$changes = $db->track($order);
$line = new OrderLine($order, $product, quantity: 2);
$db->insert($line);
$changes->track($line);

$line->quantity = 3;
$order->status = OrderStatus::Paid;
$changes->save();            // 2: two UPDATE statements, in one transaction
```

Eine Entität, die nirgendwo sonst mehr verwendet wird, wird vom Tracker vergessen, sodass sich im Worker-Modus nichts ansammelt.

## Gleichzeitige Änderungen erkennen

Zwei Anfragen können dieselbe Entität laden und dann ändern: Der zweite Schreibvorgang würde den ersten überschreiben. Eine `int`-Eigenschaft mit `#[Version]` verhindert das:

```php
use Eyrie\Mapping\Entity;
use Eyrie\Mapping\Version;

#[Entity(table: 'profiles')]
final class Profile
{
    public private(set) int $id;

    #[Version]
    public private(set) int $version;

    // ...
}

$db->update($profile);   // UPDATE "profiles" SET ..., "version" = 4 WHERE "id" = ? AND "version" = 3
```

- Die Eigenschaft muss ein nicht nullbarer `int` sein. Ein anderer Typ löst eine `Eyrie\Exception\MappingException` aus, wenn die Entität zum ersten Mal verwendet wird.
- `insert()` setzt eine uninitialisierte Version auf `1`.
- Jedes `update()`, `softDelete()`, `restore()` und `save()` erhöht die Version.
- Wenn die Zeile seit dem Laden der Entität geändert oder gelöscht wurde, lösen `update()`, `delete()`, `softDelete()`, `restore()` und `save()` eine `Eyrie\Exception\StaleEntityException` aus. Ihre öffentliche Eigenschaft `$entity` ist die abgelehnte Entität: Lade sie erneut und wende die Änderung dann erneut an, oder zeige dem Benutzer den Konflikt.

```php
use Eyrie\Exception\StaleEntityException;

try {
    $db->update($profile);
} catch (StaleEntityException $e) {
    $fresh = $db->from(Profile::class)->where(fn(Profile $p) => $p->id === $e->entity->id)->first();
    // null when the row was deleted; otherwise, apply the change to $fresh and update it
}
```

Ein `update()` auf einer Abfrage erhöht die Version ebenfalls, ohne sie zu prüfen. Nachdem eine Transaktion zurückgerollt wurde, lade ihre Entitäten erneut: Ihre Version stimmt nicht mehr mit der Datenbank überein.

## Transaktionen

`transaction()` führt eine Closure in einer Transaktion aus. Die Closure erhält die Datenbank, und ihr Rückgabewert wird von `transaction()` zurückgegeben:

```php
use Eyrie\Database;

$order = $db->transaction(function (Database $db) use ($user): Order {
    $order = new Order($user, 120, new \DateTimeImmutable());
    $db->insert($order);
    $db->from(User::class)->where(fn(User $u) => $u->id === $user->id)->update(fn(User $u) => ['status' => UserStatus::Active]);

    return $order;
});
```

- Die Transaktion wird committet, wenn die Closure zurückkehrt, und zurückgerollt, wenn sie eine Exception auslöst. Die Exception wird dann von `transaction()` erneut ausgelöst.
- Eine Transaktion innerhalb einer anderen verwendet einen Savepoint: Wenn die innere Closure eine Exception auslöst, werden nur ihre eigenen Änderungen zurückgerollt, und die äußere Transaktion kann fortfahren, wenn die Exception abgefangen wird.
- Verwende `$db->transaction()` statt `$db->pdo->beginTransaction()`: Eyrie zählt eine auf PDO gestartete Transaktion nicht mit: Es würde unter MySQL und MariaDB keinen Deadlock erkennen (siehe unten), und nach einer verlorenen Verbindung könnte es mitten in deiner Transaktion eine neue öffnen, deren erste Anweisungen vom Server zurückgerollt wurden.
- Das rohe SQL von `execute()` und `fetchAll()` läuft in derselben Transaktion.

### Deadlocks unter MySQL und MariaDB

Wenn zwei Transaktionen aufeinander warten, bricht die Datenbank eine davon ab. MySQL und MariaDB rollen dann die gesamte Transaktion zurück, nicht nur die fehlgeschlagene Anweisung: Was davor lief, geht verloren, und zu einem Savepoint kann nicht zurückgerollt werden.

Die fehlgeschlagene Anweisung löst eine `Eyrie\Exception\TransactionCancelledException` aus (`The database cancelled the transaction after a deadlock: run it again from its beginning`). Sie erweitert `\PDOException`, mit dem SQLSTATE `40001` der Datenbank. Wenn dein Code sie innerhalb der Transaktion abfängt und weitermacht, löst die nächste Anweisung oder der Commit sie erneut aus, statt den Rest ohne den Anfang zu schreiben. Führe die gesamte Transaktion erneut aus:

```php
use Eyrie\Database;
use Eyrie\Exception\TransactionCancelledException;

function transfer(Database $db, int $from, int $to, int $amount): void
{
    for ($attempt = 1; ; ++$attempt) {
        try {
            $db->transaction(function (Database $db) use ($from, $to, $amount): void {
                $db->execute('UPDATE accounts SET balance = balance - ? WHERE id = ?', [$amount, $from]);
                $db->execute('UPDATE accounts SET balance = balance + ? WHERE id = ?', [$amount, $to]);
            });

            return;
        } catch (TransactionCancelledException $e) {
            if (3 === $attempt) {
                throw $e;
            }
        }
    }
}
```

Wiederhole nur Code, dessen Auswirkungen alle in der Datenbank liegen: Eine aus der Closure heraus gesendete E-Mail würde erneut gesendet.
