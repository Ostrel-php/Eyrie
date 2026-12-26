---
title: Soft delete e tenant
description: Nascondi le righe eliminate e limita ogni tenant alle proprie righe, in ogni query e in ogni scrittura.
source_blob: 61c028e1bae8
---

Due attributi di mapping nascondono righe da ogni query di un'entità e ne verificano le scritture:

- `#[SoftDelete]` marca una riga come eliminata con una data, invece di rimuoverla.
- `#[Tenant]` limita una query o una scrittura alle righe di un tenant, come il cliente di un'applicazione SaaS.

Eyrie li applica da sé, anche nei join e nelle sottoquery che raggiungono l'entità. Non possono essere dimenticati in una query, come potrebbe accadere a una condizione copiata in ogni `where()`. I [filtri](queries.md#filtri-per-ogni-query) coprono le altre condizioni che ogni query deve avere.

Gli esempi di questa pagina usano queste due entità:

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

Un'entità può avere uno dei due attributi, entrambi, o nessuno. Entrambi sono descritti nel [riferimento del mapping](../api/mapping.md#softdelete).

## Soft delete

`#[SoftDelete]` si mette su una proprietà `DateTimeImmutable` nullable. Una riga è eliminata quando la sua colonna non è `NULL`.

### Lettura

Le righe eliminate vengono escluse da:

- ogni query dell'entità: `toList()`, `first()`, `count()`, le aggregazioni, `page()`, `groupBy()`;
- le collezioni caricate da `include()`, come `$c->invoices`;
- le sottoquery di `array_any()`, `array_all()` e `count()` su una collezione, e le query di un'altra entità scritte in una closure (vedi [Altre entità](queries.md#altre-entità)).

```php
$invoices = $db->from(Invoice::class)->toList();
// SELECT ... FROM "invoices" t0 WHERE t0."deleted_at" IS NULL AND ...
```

Un'entità raggiunta da una relazione many-to-one viene comunque letta quando è eliminata, in una condizione, una proiezione o `include()`. Una riga eliminata esiste ancora, e così la riga che vi fa riferimento: nasconderla renderebbe `null` una relazione non nullable. Se `Customer` avesse un `#[SoftDelete]`, una fattura di un cliente eliminato manterrebbe il suo cliente.

Due metodi leggono le righe eliminate su richiesta:

```php
$db->from(Invoice::class)->withDeleted()->toList();   // the deleted rows too
$db->from(Invoice::class)->onlyDeleted()->toList();   // only the deleted rows
```

Si applicano all'entità interrogata. Le collezioni caricate da `include()` e le sottoquery continuano a escludere le loro righe eliminate. Su un'entità senza `#[SoftDelete]`, `withDeleted()` e `onlyDeleted()` lanciano una `Eyrie\Exception\LogicException`.

### Scrittura

| Chiamata | Cosa fa |
|---|---|
| `$db->softDelete(...$invoices)` | Scrive la data corrente nella colonna, per chiave primaria, e la assegna a ogni entità |
| `$db->restore(...$invoices)` | Scrive `NULL` nella colonna, e lo assegna a ogni entità |
| `$query->softDelete()` | Scrive la data corrente per ogni riga corrispondente, con una sola istruzione. Restituisce il numero di righe |
| `$db->delete(...$invoices)`, `$query->delete()` | Eseguono una `DELETE`: le righe vengono rimosse, come per qualsiasi entità |

```php
$db->softDelete($invoice);
$db->restore($invoice);

$db->from(Invoice::class)->where(fn(Invoice $i) => $i->total === 0)->softDelete();
```

Più entità passate a `softDelete()` o `restore()` vengono scritte in un'unica transazione. Questi metodi lanciano una `Eyrie\Exception\LogicException` per un'entità senza `#[SoftDelete]`, e una `Eyrie\Exception\StaleEntityException` quando un'entità con un `#[Version]` è stata modificata da quando è stata caricata.

`delete()`, `update()` e `softDelete()` su insiemi di righe di una query escludono le righe già eliminate, come qualsiasi query. Per eliminarle definitivamente, aggiungi `withDeleted()`:

```php
$db->from(Invoice::class)
    ->withDeleted()
    ->where(fn(Invoice $i) => $i->deletedAt !== null && $i->deletedAt < new \DateTimeImmutable('-1 year'))
    ->delete();
```

`upsert()` **ripristina** la riga eliminata che ha la chiave, poiché l'entità fornita non è eliminata: un'importazione riporta ciò che un utente aveva eliminato. Un'entità la cui data di eliminazione è impostata la scrive. Con una chiave che esclude le righe eliminate, `#[Unique('sku', where: 'deleted_at IS NULL')]` su PostgreSQL e SQLite, viene inserita una nuova riga accanto a quella eliminata, e un'entità eliminata lancia una `Eyrie\Exception\LogicException`: ogni chiamata la inserirebbe di nuovo.

`insertMissing()` non modifica alcuna riga esistente: rifiuta un'entità con un `#[SoftDelete]`, con una `Eyrie\Exception\LogicException`, a meno che la sua chiave escluda le righe eliminate.

## Tenant

`#[Tenant]` si mette su una proprietà: una relazione many-to-one, come `public Customer $tenant`, o una colonna, come `public int $tenantId`. Tutte le entità con un `#[Tenant]` condividono lo stesso tipo di tenant.

### Scegliere il tenant

`forTenant()` restituisce una copia del database che vede solo le righe di un tenant. `allTenants()` restituisce una copia che vede le righe di ogni tenant, per le pagine di amministrazione e i comandi:

```php
$db = $db->forTenant($customer);
$db->from(Invoice::class)->toList();
// SELECT ... FROM "invoices" t0 WHERE ... AND t0."tenant_id" = ?

$admin = $db->allTenants();
```

Il tenant passato a `forTenant()` può essere:

- un'entità, come il cliente della richiesta;
- il valore della colonna del tenant: un `int`, una `string`, un `BackedEnum`, o un [oggetto valore](types.md#oggetti-valore) salvato come intero o testo, come un `Uuid`.

Un altro oggetto lancia una `Eyrie\Exception\InvalidArgumentException`.

La copia condivide la connessione e la transazione del database da cui proviene, che resta invariato. Creala per ogni richiesta, a partire dall'utente corrente: un tenant conservato in un servizio condiviso passerebbe alla richiesta successiva in modalità worker. Le guide [Symfony](symfony.md#filtrare-in-base-allutente-corrente) e [Laravel](laravel.md#filtrare-in-base-allutente-corrente) mostrano dove.

### Sicurezza in caso di dimenticanza

Una query o una scrittura su un'entità con un `#[Tenant]` lancia una `Eyrie\Exception\LogicException` quando il database non ha né `forTenant()` né `allTenants()`:

```
Invoice has a #[Tenant]: choose it with forTenant(), or read every tenant with allTenants()
```

Un tenant dimenticato è un errore, mai le righe di ogni tenant.

### Lettura

La condizione sul tenant viene aggiunta a:

- ogni query dell'entità, comprese le sue aggregazioni, pagine e gruppi;
- le collezioni caricate da `include()`, e le sottoquery di `array_any()`, `array_all()` e `count()`;
- le query di un'altra entità scritte in una closure;
- la clausola `ON` dei join di una relazione verso un'entità, anche quando il percorso proviene da `orderByPath()` o `wherePath()`.

Quando i dati sono coerenti, una riga correlata ha lo stesso tenant, e la condizione del join non cambia nulla. Dalla 1.1, un join fatto all'interno di una sottoquery, come `array_any($c->invoices, fn(Invoice $i) => $i->author->name === $name)`, la riceve anch'esso: una query che vi legge un'entità con un `#[Tenant]` richiede `forTenant()` o `allTenants()`, come ogni altra.

Quando i dati non sono coerenti, una relazione verso una riga di un altro tenant viene letta come `null`. L'`include()` di una relazione che non può essere nulla lancia allora una `Eyrie\Exception\LogicException` che la nomina: correggi la chiave esterna, o leggi la riga con `allTenants()`.

### Scrittura

| Chiamata | Regola |
|---|---|
| `insert()` | Assegna il tenant a un'entità la cui proprietà del tenant non è inizializzata. Un'entità di un altro tenant lancia una `Eyrie\Exception\LogicException` |
| `update()`, `delete()`, `softDelete()` di entità | Modificano solo una riga del tenant. La riga di un altro tenant resta invariata, e la chiamata lancia una `Eyrie\Exception\StaleEntityException`, come per un'entità non aggiornata |
| `$query->update()`, `$query->delete()`, `$query->softDelete()` | Aggiungono la condizione: cambiano solo le righe del tenant |
| `link()`, `unlink()` | Rifiutano un'entità o una destinazione di un altro tenant con una `Eyrie\Exception\LogicException`. Un riferimento viene verificato leggendo la sua riga |
| `upsert()`, `insertMissing()` | La chiave deve contenere la proprietà del tenant, in modo che la riga di un altro tenant non venga mai aggiornata. Altrimenti lanciano una `Eyrie\Exception\LogicException` |

```php
$db = $db->forTenant($customer);

$invoice = new Invoice();
$invoice->total = 1200;
$db->insert($invoice);          // $invoice->tenant is now $customer
```

Con `allTenants()`, le scritture non vengono verificate: le entità forniscono il proprio tenant.

Una relazione che può essere nulla verso una riga di un altro tenant viene letta come `null` da `include()`, e `update()` mantiene la sua chiave esterna. Usa `track()` per aggiornare un `clone` dell'entità, o una ripresa da una sessione: vedi [Aggiornare la copia di un'entità con una relazione nascosta](queries.md#aggiornare-la-copia-di-unentità-con-una-relazione-nascosta).

### Schema

Una migrazione generata (`eyrie:migrations:generate`) crea un indice sulla colonna del tenant, poi sulla colonna della data di eliminazione, letti da ogni query dell'entità: `(tenant_id, deleted_at)`, o una sola delle due quando l'entità ha un solo attributo. Serve anche una chiave esterna verso il tenant, e non viene creato quando un indice inizia già con queste colonne. Vedi [Migrazioni](migrations.md).

Un `#[Unique]` di un'entità con un `#[Tenant]` dovrebbe contenere la colonna del tenant: altrimenti due tenant non potrebbero avere lo stesso valore. `eyrie:schema:check` avverte quando non è così.

## Cosa non viene filtrato

L'SQL grezzo (`fetchAll()`, `iterate()`, `execute()`), `call()` e `reference()` non vengono filtrati: Eyrie non modifica l'SQL scritto a mano, e `reference()` non legge alcuna riga. Le righe di [`fromSql()`](queries.md#entità-da-sql-grezzo) vengono filtrate, non le tabelle che legge il suo SQL.

Su PostgreSQL, la [row-level security][rls] verifica una condizione nel database stesso, anche per l'SQL grezzo e gli altri client. Per esempio, con il tenant memorizzato in un'impostazione della transazione:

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

Il proprietario di una tabella e i superuser non sono soggetti alle sue policy, a meno che la tabella non abbia `FORCE ROW LEVEL SECURITY`: connetti l'applicazione con un altro ruolo.

[rls]: https://www.postgresql.org/docs/current/ddl-rowsecurity.html
