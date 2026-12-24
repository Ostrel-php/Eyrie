---
title: Daten schreiben
description: Entitäten einfügen, aktualisieren und löschen, viele Zeilen auf einmal ändern, Änderungen verfolgen und Transaktionen verwenden.
source_blob: 05f675740eff
---

Eyrie schreibt nur, was du anforderst, und erst dann, wenn du es anforderst: Es gibt keine Unit of Work, die per Flush jede geladene Entität schreibt.

## Entitäten einfügen, aktualisieren und löschen

```php
$country = new Country('FR', 'France');
$db->insert($country);       // INSERT ... RETURNING "id"
echo $country->id;           // assigned by the database

$user->email = 'ada@example.com';
$db->update($user);          // UPDATE "users" SET ... WHERE "id" = ?

$db->delete($user);          // DELETE FROM "users" WHERE "id" = ?
```

`insert()`, `update()` und `delete()` erhalten eine oder mehrere Entitäten.

- Nur initialisierte Eigenschaften werden geschrieben. Eine nicht initialisierte Eigenschaft behält beim Einfügen ihren Standardwert aus der Datenbank und wird beim Aktualisieren nicht geändert.
- Eine Many-to-One-Relation wird als ihr Fremdschlüssel geschrieben, ausgehend vom Primärschlüssel der verknüpften Entität. Diese Entität muss vorher oder im selben Aufruf eingefügt werden.
- Collections werden nicht geschrieben: Füge jede Entität einer Collection einzeln ein oder aktualisiere sie einzeln.
- Die Reihenfolge der Argumente spielt keine Rolle: `$db->insert($line, $order, $customer)` fügt den Kunden, die Bestellung und dann die Zeile ein, und `delete()` macht das Gegenteil. Eine Entität, die nicht übergeben wird, wird nie geschrieben, auch wenn eine andere auf sie verweist: `$db->insert($order, ...$order->lines)`.
- Die Entitäten einer Klasse werden mit einer einzigen Anweisung eingefügt: `$db->insert(...$countries)` fügt 1.000 Entitäten in wenigen Millisekunden ein.

Eine von der Datenbank generierte ID kann ohne Konstruktorargument deklariert werden, mit der asymmetrischen Sichtbarkeit von PHP 8.4: Sie kann überall gelesen werden, und nur Eyrie weist sie zu.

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

## Über einen eindeutigen Schlüssel einfügen oder aktualisieren

`upsert()` fügt die Entitäten ein, deren Schlüssel nicht in der Tabelle ist, und aktualisiert die Zeilen, die ihn haben, mit einer einzigen Anweisung:

```php
$db->upsert(fn(Product $p) => $p->sku, ...$products);
// INSERT INTO "products" (...) VALUES (...), (...) ON CONFLICT ("sku") DO UPDATE SET "name" = EXCLUDED."name", ...

$db->upsert(fn(Price $p) => [$p->product, $p->currency], ...$prices);   // a key of several properties
```

`insertMissing()` erhält dieselben Argumente und lässt die vorhandenen Zeilen unverändert.

- Der Schlüssel ist der Primärschlüssel oder ein `#[Unique]` der Entität: Die Datenbank findet die Zeile über ihren eindeutigen Index. Ein partielles `#[Unique(where: ...)]` funktioniert mit PostgreSQL und SQLite.
- Jede Spalte, die `insert()` schreiben würde, wird aktualisiert, außer dem Schlüssel und dem Primärschlüssel. Nach dem Aufruf hat jede Entität den Primärschlüssel und die berechneten Werte ihrer Zeile, ob sie eingefügt oder aktualisiert wurde.
- Eine nicht initialisierte Eigenschaft behält den Wert der vorhandenen Zeile. Ihre Spalte muss einen Standardwert haben oder `null` akzeptieren: Die Datenbank prüft die Zeile, die sie einfügen würde, auch wenn sie eine andere aktualisiert.
- Zwei Entitäten mit demselben Schlüssel in einem Aufruf lösen eine Exception aus, bevor etwas gesendet wird.
- Eine Entität mit einem `#[Version]` löst eine Exception aus: Die Version der vorhandenen Zeile kann nicht geprüft werden. Verwende `insert()` und `update()`.
- Eine Entität mit einem `#[SoftDelete]` löst eine Exception aus: Eine gelöschte Zeile hätte den Schlüssel, und keine Abfrage würde sie zurückgeben. Verwende `insert()` und `update()` oder `restore()`.
- Der Schlüssel einer Entität mit einem [`#[Tenant]`](queries.md#soft-delete-und-mandanten) muss ihn enthalten.
- MySQL und MariaDB aktualisieren die Zeile, die für irgendeinen eindeutigen Schlüssel der Tabelle denselben Wert hat, nicht nur für den angegebenen. Wenn die Entität einen weiteren eindeutigen Schlüssel hat oder ihren Primärschlüssel angibt, löst `upsert()` stattdessen eine Exception aus. MySQL gibt keine Schlüssel zurück: Eine zweite Abfrage liest sie. Alle Entitäten eines Aufrufs werden in einer einzigen Transaktion geschrieben.

Eine gelöschte Zeile kann auch behalten und vor den Abfragen verborgen werden: siehe [Soft Delete](queries.md#soft-delete-und-mandanten).

## Auf eine Entität verweisen, ohne sie zu laden

`reference()` liefert eine Entität, von der nur der Primärschlüssel bekannt ist, um eine Relation zu schreiben oder eine Zeile zu löschen:

```php
$customer = $db->reference(Customer::class, 5);   // no query
$db->insert(new Order($customer, amount: 120));
$db->delete($db->reference(Order::class, 42));
```

Eine andere Eigenschaft einer Referenz zu lesen oder sie zu aktualisieren, löst eine Exception aus: Nichts wird unbemerkt geladen. Ein nicht vorhandener Schlüssel wird vom Fremdschlüssel der Datenbank abgelehnt.

## Entitäten verknüpfen

Die Zeilen der Verknüpfungstabelle einer Many-to-Many-Relation werden mit `link()` hinzugefügt und mit `unlink()` entfernt:

```php
$db->link($user, fn(User $u) => $u->tags, $math, $compiler);   // INSERT INTO "user_tags" ...
$db->unlink($user, fn(User $u) => $u->tags, $math);            // DELETE FROM "user_tags" ...
```

Beide geben die Anzahl der Zeilen zurück. Eine bereits vorhandene Verknüpfung bleibt erhalten, sofern die Tabelle einen Primärschlüssel oder eine Unique-Bedingung auf ihren beiden Spalten hat. Die Eigenschaft `$user->tags` wird nicht geändert.

## Viele Zeilen auf einmal ändern

`delete()` und `update()` auf einer Abfrage ändern jede passende Zeile mit einer einzigen Anweisung, ohne die Entitäten zu laden:

```php
$deleted = $db->from(Order::class)->where(fn(Order $o) => $o->amount < 50)->delete();

$updated = $db->from(User::class)
    ->where(fn(User $u) => $u->status === UserStatus::Active)
    ->update(fn(User $u) => ['age' => $u->age + 1, 'status' => UserStatus::Pending]);
```

Beide geben die Anzahl der Zeilen zurück. Der Filter kann Relationen navigieren und `orderBy()`, `take()` und `skip()` verwenden: Die Zeilen werden dann in einer Unterabfrage über ihren Primärschlüssel ausgewählt. Die neuen Werte können nur aus den Spalten der Entität selbst berechnet werden.

## Änderungen verfolgen

`track()` erstellt einen Snapshot der übergebenen Entitäten. `save()` schreibt dann nur die geänderten Spalten:

```php
$changes = $db->track($user);
$user->nickname = 'ada';
$changes->save();            // UPDATE "users" SET "nickname" = ? WHERE "id" = ?
```

Nur die an `track()` übergebenen Entitäten werden verglichen. Eine Entität, die nicht mehr verwendet wird, wird vergessen, sodass sich im Worker-Modus nichts ansammelt.

## Gleichzeitige Änderungen erkennen

Zwei Requests können dieselbe Entität laden und dann ändern: Der zweite Schreibvorgang würde den ersten überschreiben. Eine `int`-Eigenschaft mit `#[Version]` verhindert das:

```php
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

Jeder Schreibvorgang erhöht die Version. Wenn die Zeile seit dem Laden der Entität geändert oder gelöscht wurde, werfen `update()`, `delete()` und `save()` eine `Eyrie\Exception\StaleEntityException`, deren Eigenschaft `$entity` die abgelehnte Entität ist: Lade sie neu und wende die Änderung erneut an. Ein `update()` auf einer Abfrage erhöht die Version ebenfalls, ohne sie zu prüfen. Lade nach dem Rollback einer Transaktion deren Entitäten neu: Ihre Version stimmt nicht mehr überein.

## Transaktionen

```php
$order = $db->transaction(function (Database $db) use ($user): Order {
    $order = new Order($user, 120, new \DateTimeImmutable());
    $db->insert($order);
    $db->from(User::class)->where(fn(User $u) => $u->id === $user->id)->update(fn(User $u) => ['status' => UserStatus::Active]);

    return $order;
});
```

Die Transaktion wird committet (Commit), wenn die Closure zurückkehrt, und zurückgerollt (Rollback), wenn sie eine Exception wirft. Eine Transaktion innerhalb einer anderen verwendet einen Savepoint: Nur ihre eigenen Änderungen werden zurückgerollt.
