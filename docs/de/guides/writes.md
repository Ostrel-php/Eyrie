---
title: Daten schreiben
description: Entitäten einfügen, aktualisieren und löschen, viele Zeilen auf einmal ändern, Änderungen verfolgen und Transaktionen verwenden.
source_blob: 58f0eedbd9e4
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
- Eine Many-to-One-Relation wird als ihr Fremdschlüssel geschrieben, der aus dem Primärschlüssel der verknüpften Entität stammt. Diese Entität muss zuerst eingefügt werden.
- Collections werden nicht geschrieben: Füge jede Entität einer Collection einzeln ein oder aktualisiere sie einzeln.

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
