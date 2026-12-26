---
title: Soft Delete und Mandanten
description: Gelöschte Zeilen ausblenden und jeden Mandanten auf seine eigenen Zeilen beschränken, in jeder Abfrage und jedem Schreibvorgang.
source_blob: 61c028e1bae8
---

Zwei Mapping-Attribute blenden Zeilen aus jeder Abfrage einer Entität aus und prüfen ihre Schreibvorgänge:

- `#[SoftDelete]` markiert eine Zeile mit einem Datum als gelöscht, statt sie zu entfernen.
- `#[Tenant]` beschränkt eine Abfrage oder einen Schreibvorgang auf die Zeilen eines Mandanten, etwa des Kunden einer SaaS-Anwendung.

Eyrie wendet sie selbst an, auch in den Joins und Unterabfragen, die die Entität erreichen. Sie können in einer Abfrage nicht vergessen werden, wie es bei einer in jedes `where()` kopierten Bedingung passieren könnte. Die [Filter](queries.md#filter-für-jede-abfrage) decken die anderen Bedingungen ab, die jede Abfrage haben muss.

Die Beispiele dieser Seite verwenden diese beiden Entitäten:

```php
use Eyrie\Database;
use Eyrie\Mapping\Entity;
use Eyrie\Mapping\SoftDelete;
use Eyrie\Mapping\Tenant;

#[Entity(table: 'customers')]
final class Customer
{
    public int $id;
    public string $name;
}

#[Entity(table: 'invoices')]
final class Invoice
{
    public int $id;
    public int $total;

    #[Tenant]
    public Customer $tenant;                         // column tenant_id

    #[SoftDelete]
    public ?\DateTimeImmutable $deletedAt = null;    // column deleted_at
}
```

Eine Entität kann eines der beiden Attribute haben, beide oder keines. Beide werden in der [Mapping-Referenz](../api/mapping.md#softdelete) beschrieben.

## Soft Delete

`#[SoftDelete]` wird an eine nullbare `DateTimeImmutable`-Eigenschaft gesetzt. Eine Zeile ist gelöscht, wenn ihre Spalte nicht `NULL` ist.

### Lesen

Die gelöschten Zeilen werden ausgelassen aus:

- jeder Abfrage der Entität: `toList()`, `first()`, `count()`, den Aggregaten, `page()`, `groupBy()`;
- den von `include()` geladenen Collections, etwa `$c->invoices`;
- den Unterabfragen von `array_any()`, `array_all()` und `count()` auf einer Collection sowie den in einer Closure geschriebenen Abfragen einer anderen Entität (siehe [Andere Entitäten](queries.md#andere-entitäten)).

```php
$invoices = $db->from(Invoice::class)->toList();
// SELECT ... FROM "invoices" t0 WHERE t0."deleted_at" IS NULL AND ...
```

Eine über eine Many-to-one-Relation erreichte Entität wird weiterhin gelesen, wenn sie gelöscht ist, in einer Bedingung, einer Projektion oder `include()`. Eine gelöschte Zeile existiert noch, ebenso die Zeile, die auf sie verweist: Sie auszublenden würde eine nicht nullbare Relation `null` machen. Hätte `Customer` ein `#[SoftDelete]`, würde eine Rechnung eines gelöschten Kunden ihren Kunden behalten.

Zwei Methoden lesen die gelöschten Zeilen bei Bedarf:

```php
$db->from(Invoice::class)->withDeleted()->toList();   // the deleted rows too
$db->from(Invoice::class)->onlyDeleted()->toList();   // only the deleted rows
```

Sie gelten für die abgefragte Entität. Die von `include()` geladenen Collections und die Unterabfragen lassen ihre gelöschten Zeilen weiterhin aus. Bei einer Entität ohne `#[SoftDelete]` lösen `withDeleted()` und `onlyDeleted()` eine `Eyrie\Exception\LogicException` aus.

### Schreiben

| Aufruf | Was er tut |
|---|---|
| `$db->softDelete(...$invoices)` | Schreibt das aktuelle Datum in die Spalte, über den Primärschlüssel, und gibt es jeder Entität |
| `$db->restore(...$invoices)` | Schreibt `NULL` in die Spalte und gibt es jeder Entität |
| `$query->softDelete()` | Schreibt das aktuelle Datum für jede passende Zeile, in einer Anweisung. Gibt die Anzahl der Zeilen zurück |
| `$db->delete(...$invoices)`, `$query->delete()` | Führen ein `DELETE` aus: Die Zeilen werden entfernt, wie bei jeder Entität |

```php
$db->softDelete($invoice);
$db->restore($invoice);

$db->from(Invoice::class)->where(fn(Invoice $i) => $i->total === 0)->softDelete();
```

Mehrere an `softDelete()` oder `restore()` übergebene Entitäten werden in einer Transaktion geschrieben. Diese Methoden lösen für eine Entität ohne `#[SoftDelete]` eine `Eyrie\Exception\LogicException` aus und eine `Eyrie\Exception\StaleEntityException`, wenn eine Entität mit einem `#[Version]` seit dem Laden geändert wurde.

Die mengenbasierten `delete()`, `update()` und `softDelete()` einer Abfrage lassen die bereits gelöschten Zeilen aus, wie jede Abfrage. Um sie endgültig zu entfernen, füge `withDeleted()` hinzu:

```php
$db->from(Invoice::class)
    ->withDeleted()
    ->where(fn(Invoice $i) => $i->deletedAt !== null && $i->deletedAt < new \DateTimeImmutable('-1 year'))
    ->delete();
```

`upsert()` **stellt** die gelöschte Zeile mit dem Schlüssel **wieder her**, da die übergebene Entität nicht gelöscht ist: Ein Import bringt zurück, was ein Benutzer gelöscht hatte. Eine Entität, deren Löschdatum gesetzt ist, schreibt es. Mit einem Schlüssel, der die gelöschten Zeilen auslässt, `#[Unique('sku', where: 'deleted_at IS NULL')]` unter PostgreSQL und SQLite, wird eine neue Zeile neben der gelöschten eingefügt, und eine gelöschte Entität wirft eine `Eyrie\Exception\LogicException`: Jeder Aufruf würde sie erneut einfügen.

`insertMissing()` ändert keine bestehende Zeile: Es lehnt eine Entität mit einem `#[SoftDelete]` mit einer `Eyrie\Exception\LogicException` ab, es sei denn, ihr Schlüssel lässt die gelöschten Zeilen aus.

## Mandanten

`#[Tenant]` wird an eine Eigenschaft gesetzt: eine Many-to-one-Relation, etwa `public Customer $tenant`, oder eine Spalte, etwa `public int $tenantId`. Alle Entitäten mit einem `#[Tenant]` teilen denselben Mandantentyp.

### Den Mandanten wählen

`forTenant()` gibt eine Kopie der Datenbank zurück, die nur die Zeilen eines Mandanten sieht. `allTenants()` gibt eine Kopie zurück, die die Zeilen aller Mandanten sieht, für Administrationsseiten und Befehle:

```php
$db = $db->forTenant($customer);
$db->from(Invoice::class)->toList();
// SELECT ... FROM "invoices" t0 WHERE ... AND t0."tenant_id" = ?

$admin = $db->allTenants();
```

Der an `forTenant()` übergebene Mandant kann sein:

- eine Entität, etwa der Kunde der Anfrage;
- der Wert der Mandantenspalte: ein `int`, ein `string`, ein `BackedEnum` oder ein als Ganzzahl oder Text gespeichertes [Wertobjekt](types.md#wertobjekte), etwa eine `Uuid`.

Ein anderes Objekt löst eine `Eyrie\Exception\InvalidArgumentException` aus.

Die Kopie teilt die Verbindung und die Transaktion der Datenbank, von der sie stammt und die unverändert bleibt. Erstelle sie für jede Anfrage aus dem aktuellen Benutzer: Ein in einem gemeinsam genutzten Service gehaltener Mandant würde im Worker-Modus an die nächste Anfrage weitergegeben. Die Anleitungen [Symfony](symfony.md#nach-dem-aktuellen-benutzer-filtern) und [Laravel](laravel.md#nach-dem-aktuellen-benutzer-filtern) zeigen, wo.

### Ausfallsicher

Eine Abfrage oder ein Schreibvorgang auf einer Entität mit einem `#[Tenant]` löst eine `Eyrie\Exception\LogicException` aus, wenn die Datenbank weder `forTenant()` noch `allTenants()` hat:

```
Invoice has a #[Tenant]: choose it with forTenant(), or read every tenant with allTenants()
```

Ein vergessener Mandant ist ein Fehler, nie die Zeilen aller Mandanten.

### Lesen

Die Bedingung auf den Mandanten wird hinzugefügt zu:

- jeder Abfrage der Entität, einschließlich ihrer Aggregate, Seiten und Gruppen;
- den von `include()` geladenen Collections und den Unterabfragen von `array_any()`, `array_all()` und `count()`;
- den in einer Closure geschriebenen Abfragen einer anderen Entität;
- der `ON`-Klausel der Joins einer Relation zu einer Entität, auch wenn der Pfad aus `orderByPath()` oder `wherePath()` stammt.

Wenn die Daten konsistent sind, hat eine verknüpfte Zeile denselben Mandanten, und die Join-Bedingung ändert nichts. Seit 1.1 erhält sie auch ein innerhalb einer Unterabfrage gebildeter Join, etwa `array_any($c->invoices, fn(Invoice $i) => $i->author->name === $name)`: Eine Abfrage, die dort eine Entität mit einem `#[Tenant]` liest, braucht `forTenant()` oder `allTenants()`, wie jede andere.

Wenn die Daten nicht konsistent sind, wird eine Relation zu einer Zeile eines anderen Mandanten als `null` gelesen. `include()` einer Relation, die nicht null sein kann, wirft dann eine `Eyrie\Exception\LogicException`, die sie nennt: Korrigiere den Fremdschlüssel oder lies die Zeile mit `allTenants()`.

### Schreiben

| Aufruf | Regel |
|---|---|
| `insert()` | Gibt den Mandanten einer Entität, deren Mandanteneigenschaft nicht initialisiert ist. Eine Entität eines anderen Mandanten löst eine `Eyrie\Exception\LogicException` aus |
| `update()`, `delete()`, `softDelete()` von Entitäten | Ändern nur eine Zeile des Mandanten. Die Zeile eines anderen Mandanten bleibt unverändert, und der Aufruf löst eine `Eyrie\Exception\StaleEntityException` aus, wie bei einer veralteten Entität |
| `$query->update()`, `$query->delete()`, `$query->softDelete()` | Fügen die Bedingung hinzu: Nur die Zeilen des Mandanten ändern sich |
| `link()`, `unlink()` | Lehnen eine Entität oder ein Ziel eines anderen Mandanten mit einer `Eyrie\Exception\LogicException` ab. Eine Referenz wird durch Lesen ihrer Zeile geprüft |
| `upsert()`, `insertMissing()` | Der Schlüssel muss die Mandanteneigenschaft enthalten, damit die Zeile eines anderen Mandanten nie aktualisiert wird. Andernfalls lösen sie eine `Eyrie\Exception\LogicException` aus |

```php
$db = $db->forTenant($customer);

$invoice = new Invoice();
$invoice->total = 1200;
$db->insert($invoice);          // $invoice->tenant is now $customer
```

Mit `allTenants()` werden die Schreibvorgänge nicht geprüft: Die Entitäten geben ihren eigenen Mandanten an.

Eine Relation, die null sein kann, zu einer Zeile eines anderen Mandanten wird von `include()` als `null` gelesen, und `update()` behält ihren Fremdschlüssel. Verwende `track()`, um einen `clone` der Entität oder eine aus einer Session zurückgeholte zu aktualisieren: siehe [Eine Kopie einer Entität mit einer verborgenen Relation aktualisieren](queries.md#eine-kopie-einer-entität-mit-einer-verborgenen-relation-aktualisieren).

### Schema

Eine generierte Migration (`eyrie:migrations:generate`) erstellt einen Index auf die Mandantenspalte, gefolgt von der Spalte des Löschdatums, den jede Abfrage der Entität liest: `(tenant_id, deleted_at)` oder eine davon, wenn die Entität nur ein Attribut hat. Er dient auch einem Fremdschlüssel zum Mandanten und wird nicht erstellt, wenn bereits ein Index mit diesen Spalten beginnt. Siehe [Migrationen](migrations.md).

Ein `#[Unique]` einer Entität mit einem `#[Tenant]` sollte die Mandantenspalte enthalten: Andernfalls könnten zwei Mandanten nicht denselben Wert haben. `eyrie:schema:check` warnt vor einem, das sie nicht enthält.

## Was nicht gefiltert wird

Rohes SQL (`fetchAll()`, `iterate()`, `execute()`), `call()` und `reference()` werden nicht gefiltert: Eyrie verändert von Hand geschriebenes SQL nicht, und `reference()` liest keine Zeile. Die Zeilen von [`fromSql()`](queries.md#entitäten-aus-rohem-sql) werden gefiltert, nicht die Tabellen, die sein SQL liest.

Unter PostgreSQL prüft die [Row-Level Security][rls] eine Bedingung in der Datenbank selbst, auch für rohes SQL und die anderen Clients. Zum Beispiel mit dem Mandanten in einer Einstellung der Transaktion:

```sql
ALTER TABLE invoices ENABLE ROW LEVEL SECURITY;
CREATE POLICY tenant_isolation ON invoices
    USING (tenant_id = current_setting('app.tenant_id')::int);
```

```php
$db->transaction(function (Database $db) use ($customer) {
    $db->fetchAll("SELECT set_config('app.tenant_id', ?, true)", [(string) $customer->id]);
    // the queries of this transaction only see the rows of this customer
});
```

Der Eigentümer einer Tabelle und die Superuser unterliegen ihren Policies nicht, es sei denn, die Tabelle hat `FORCE ROW LEVEL SECURITY`: Verbinde die Anwendung mit einer anderen Rolle.

[rls]: https://www.postgresql.org/docs/current/ddl-rowsecurity.html
