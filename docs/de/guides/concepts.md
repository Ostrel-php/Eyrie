---
title: Wie Eyrie funktioniert
description: Wie Eyrie Closures übersetzt und zwischenspeichert, Abfragen ausführt, Entitäten schreibt, Relationen lädt und die Verbindung verwaltet.
source_blob: bed2fe853a2f
---

Diese Seite erklärt die Ideen hinter Eyrie an einem Ort. Die anderen Anleitungen bauen darauf auf: Lies sie einmal und komm zurück, wenn dich ein Verhalten überrascht.

## Closures werden übersetzt, nie ausgeführt

Eine Abfrage wird aus Closures aufgebaut, etwa `fn(User $u) => $u->age >= $min`. Eyrie ruft sie nie auf. Es liest die Quelldatei jeder Closure, parst ihren Code und übersetzt den Ausdruck in SQL:

```php
use App\Entity\User;
use App\Entity\UserStatus;
use Eyrie\Database;

/** @var Database $db */
$min = 18;

$adults = $db->from(User::class)
    ->where(fn(User $u) => $u->age >= $min)
    ->toList();
// SELECT t0."id", ... FROM "users" t0 WHERE (t0."age" >= ?)   parameters: [18]
```

Die Entität `User` und das Enum `UserStatus` sind in [Erste Schritte](../getting-started.md#eine-entität-mappen) definiert.

- Die Teile des Ausdrucks, die die Entität lesen (`$u->age`), werden zu SQL.
- Die Teile, die das nicht tun (`$min`, `$this->limit`, `new \DateTimeImmutable('-30 days')`, eine Konstante), werden beim Ausführen der Abfrage in PHP berechnet und als Parameter gesendet. Ein Wert wird nie in das SQL geschrieben, daher ändert sich das übersetzte SQL von einem Aufruf zum nächsten nicht.
- Ein Ausdruck ohne SQL-Entsprechung, etwa der Aufruf einer Methode der Entität, löst eine `Eyrie\Exception\UntranslatableExpression` mit dem Ausdruck, seiner Datei und seiner Zeile aus. Nichts wird stattdessen im Speicher ausgewertet: Eine Abfrage läuft entweder in der Datenbank oder schlägt fehl.

Die [Übersetzungsregeln](translation.md) listen die Operatoren und Funktionen auf, die eine Closure verwenden kann.

### Wann die Übersetzung stattfindet

Das Aufbauen einer Abfrage (`where()`, `orderBy()`, `select()`...) speichert nur die Closures. Sie werden übersetzt:

- wenn die Abfrage zum ersten Mal läuft oder wenn `toSql()` auf ihr aufgerufen wird;
- im Voraus durch `Database::warm()`, das das Symfony-Bundle bei `cache:warmup` und der Laravel-Service-Provider bei `php artisan optimize` ausführt (siehe [Cache und Laufzeitumgebungen](runtimes.md#den-cache-aufwärmen));
- ohne die Anwendung auszuführen, durch die [PHPStan-Regel](code-tools.md#phpstan) und durch den Befehl `eyrie:lint` des Symfony-Bundles.

Führe eine der beiden letzten in der CI aus: Eine nicht übersetzbare Closure wird dann vor der Produktion gefunden.

## Der Cache

Eine Closure zu übersetzen bedeutet, ihre Quelldatei zu parsen: einige Millisekunden. Eyrie tut das einmal pro Closure und behält dann das Ergebnis:

- im Speicher, für die Lebensdauer des Prozesses (der Worker-Modus verwendet es für jede Anfrage wieder);
- als eine PHP-Datei pro Closure im Cache-Verzeichnis, das `Database` übergeben wird, von jedem php-fpm-Prozess über opcache gelesen.

Eine Closure wird über ihre Stelle im Quellcode identifiziert: ihre Datei und ihre Zeilen. PHP gibt nur die Zeile einer Closure an, daher lassen sich zwei Abfragen in derselben Zeile nicht immer unterscheiden. Schreibe sie in getrennte Zeilen oder überlasse das [PHP-CS-Fixer oder Rector](code-tools.md) ([Einschränkungen](translation.md#fehler)).

Mit `autoReload: true` (Standard) prüft Eyrie das Änderungsdatum der Quelldatei und übersetzt eine Closure erneut, wenn sich ihre Datei geändert hat. Setze in der Produktion `autoReload: false`, leere das Cache-Verzeichnis bei jedem Deployment und wärme es dann auf. Die Anleitung [Cache und Laufzeitumgebungen](runtimes.md) nennt die Details für jede Laufzeitumgebung.

## Abfragen laufen nur bei einer terminalen Methode

Jeder Operator gibt eine neue `Query` zurück und lässt das Original unverändert: Eine Abfrage kann ohne Nebenwirkungen gespeichert, weitergegeben und erweitert werden.

```php
$active = $db->from(User::class)->where(fn(User $u) => $u->status === UserStatus::Active);
$adults = $active->where(fn(User $u) => $u->age >= 18);   // $active is unchanged
```

Nichts wird an die Datenbank gesendet, bis eine terminale Methode aufgerufen wird:

| Terminale Methode | Führt aus |
|---|---|
| `toList()`, `first()` | ein `SELECT` der Zeilen oder der ersten (`null`, wenn es keine gibt) |
| `foreach ($query as $row)` | ein `SELECT`, das in Blöcken von 1.000 Zeilen gelesen wird |
| `count()`, `any()` | ein `SELECT COUNT(*)` oder ein `SELECT EXISTS (...)` |
| `sum()`, `average()`, `min()`, `max()` | ein Aggregat |
| `page()` | eine Seite von Zeilen, mit den Cursorn der nächsten und der vorherigen Seite |
| `delete()`, `update()`, `softDelete()` | ein mengenbasiertes `DELETE` oder `UPDATE`, ohne die Zeilen zu laden |
| `groupBy(...)->toList()`, `->first()`, `->count()` | eine `GROUP BY`-Abfrage |

`toSql()` übersetzt die Abfrage und gibt ihr SQL und ihre Parameter zurück, ohne sie auszuführen. Jede terminale Methode führt die Abfrage erneut aus: Die Ergebnisse werden nicht zwischengespeichert. Die [API-Referenz](../api/query.md) beschreibt jede Methode.

## Schreibvorgänge sind explizit

Eyrie hat keine Unit of Work: Das Laden einer Entität verfolgt sie nicht, und es gibt kein `flush()`. Jede Schreibmethode führt ihre Anweisungen aus, wenn sie aufgerufen wird, und nur für die Entitäten, die sie erhält:

```php
$user->nickname = 'ada';
$db->update($user);            // UPDATE "users" SET ... WHERE "id" = ?
```

- `insert()`, `update()`, `delete()`, `softDelete()` und `restore()` erhalten eine oder mehrere Entitäten. Bei mehreren laufen ihre Anweisungen in einer Transaktion: Jede Entität wird geschrieben oder keine. `upsert()` läuft immer in einer Transaktion.
- `transaction()` gruppiert deine eigenen Aufrufe: committet, wenn die Closure zurückkehrt, zurückgerollt, wenn sie eine Exception auslöst. Auf MySQL und MariaDB löst ein Deadlock eine `Eyrie\Exception\TransactionCancelledException` aus: Führe die gesamte Closure erneut aus.
- Die Änderungsverfolgung ist optional: `$db->track($user)` erstellt einen Snapshot, und `save()` auf dem zurückgegebenen `Tracker` schreibt nur die seitdem geänderten Spalten, in einer Transaktion.

Die Anleitung [Daten schreiben](writes.md) behandelt jeden Schreibvorgang.

## Relationen werden explizit geladen

Eyrie lädt eine Relation nie von selbst: Es gibt kein Lazy Loading, daher läuft keine versteckte Abfrage pro Entität (das „N+1“-Problem). Eine Abfrage lädt die Relationen, die `include()` nennt:

```php
// Order has a many-to-one relation $user, mapped as in the Relations guide
$orders = $db->from(Order::class)->include(fn(Order $o) => $o->user)->toList();
```

Eine nicht geladene Relation bleibt uninitialisiert, und das Lesen löst einen `Error` von PHP aus („must not be accessed before initialization“). Die Lösung ist, die Relation zu `include()` hinzuzufügen. Siehe [Relationen laden](relations.md#relationen-laden).

## Kopien der Datenbank

Einige Methoden von `Database` geben eine Kopie zurück und lassen das Original unverändert:

- `filtered(...$filters)` fügt jeder Abfrage der Kopie die Bedingungen von `Eyrie\Filter`-Objekten hinzu ([Filter für jede Abfrage](queries.md#filter-für-jede-abfrage));
- `forTenant($tenant)` liest und schreibt nur die Zeilen eines Mandanten und `allTenants()` die Zeilen aller Mandanten ([Soft Delete und Mandanten](soft-delete-and-tenants.md)).

Eine Kopie teilt die Verbindung, den Cache und den Zustand der Transaktion mit dem Original: Ein Schreibvorgang über die Kopie innerhalb von `$db->transaction()` ist Teil dieser Transaktion.

## Die Verbindung

`Database` erhält entweder ein `\PDO`-Objekt oder eine Closure, die eines zurückgibt:

- Ein `\PDO`-Objekt wird so verwendet, wie es ist, und nie ersetzt.
- Eine Closure wird von der ersten Anweisung aufgerufen, daher benötigt das Erstellen des `Database`-Objekts die Datenbank nicht. In einem langlebigen Worker prüft Eyrie die Verbindung vor einer Anweisung, die auf eine Sekunde Inaktivität oder einen Fehler folgt, und ruft die Closure erneut auf, wenn die Verbindung verloren ging. Eine Anweisung wird nie zweimal ausgeführt, und eine Transaktion wird nie auf einer anderen Verbindung fortgesetzt: Die Anweisung, die ihre Verbindung verloren hat, löst ihre `\PDOException` aus.

Gib mit einer Closure das Argument `driver` an, wenn die Datenbank nicht PostgreSQL ist, da die Verbindung noch nicht geöffnet ist, um es festzustellen. Fehler der Datenbank werden als `\PDOException` ausgelöst; die Fehler von Eyrie implementieren `Eyrie\Exception\EyrieException` ([Fehler und Fehlerbehebung](errors.md)).
