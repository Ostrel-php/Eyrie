---
title: Funzioni e trigger
description: Tenere le funzioni, le procedure e i trigger di PostgreSQL insieme al codice, e usarli dalle entità e dalle query.
source_blob: 2eed3e1d904f
---

Alcune regole sono garantite meglio dal database, come un totale che deve restare corretto chiunque scriva la riga. Eyrie tiene il loro SQL nel tuo progetto, segue le loro modifiche nelle migrazioni, e permette alle entità e alle closure di usarle.

Questa pagina mostra l'SQL di PostgreSQL. [Su MySQL](mysql.md#funzioni-procedure-e-trigger), i file si scrivono in un altro modo; SQLite non ha codice memorizzato.

## Funzioni e procedure

Scrivi ognuna in un file `.sql` della directory `database/` (`functions` nella configurazione), con `CREATE OR REPLACE`:

```sql
-- database/set_line_total.sql
CREATE OR REPLACE FUNCTION set_line_total() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    NEW.total := NEW.unit_price * NEW.quantity;
    RETURN NEW;
END $$;
```

`eyrie:migrations:generate` esegue questi file in una transazione che annulla, e chiede a PostgreSQL che cosa è cambiato: una nuova funzione, o un altro corpo, finisce nella migrazione successiva. `eyrie:schema:check` fa lo stesso in CI. Un file può usare la funzione di un altro, qualunque sia il loro nome. Non eseguire questi comandi su un database di produzione sotto carico: bloccano per un momento le tabelle dei trigger.

Quando il file di una funzione scompare, la migrazione successiva propone di eliminarla, come commento. `ignored_functions` elenca quelle da conservare.

## Trigger

Un trigger si dichiara sulla sua entità, e la sua funzione si scrive in un file:

```php
#[Entity(table: 'order_lines')]
#[Trigger(before: ['insert', 'update'], function: 'set_line_total')]
final class OrderLine
{
    public private(set) int $id;

    #[Generated]
    public private(set) int $total;

    public function __construct(public int $unitPrice, public int $quantity)
    {
    }
}

$db->insert($line);
echo $line->total;   // computed by the trigger
```

| Opzione | Significato |
|---|---|
| `before`, `after` | Le operazioni: `insert`, `update`, `delete`, `truncate` |
| `function` | La funzione da eseguire |
| `name` | Il nome del trigger, per impostazione predefinita quello della funzione |
| `when` | Una condizione SQL, come `'NEW.price <> OLD.price'` |
| `each` | `row`, per impostazione predefinita, o `statement` |

I trigger richiedono PostgreSQL 14 o successivo. Una nuova versione di una funzione non ricalcola le righe esistenti: aggiungi un `UPDATE` alla migrazione se serve.

## Valori calcolati dal database

Una proprietà con `#[Generated]` non viene mai scritta. Viene riletta dopo ogni `insert()`, `update()` e `save()`, senza un'altra query.

Per un calcolo sulla stessa riga non serve alcun trigger: `#[Generated('unit_price * quantity')]` crea una colonna calcolata da PostgreSQL. Viene riletto solo il lavoro di un trigger `before`: ricarica l'entità dopo un trigger `after` che la modifica.

## Funzioni nelle closure

Un metodo statico o una funzione con `#[SqlFunction]` rappresenta una funzione del database. La sua firma fornisce i tipi:

```php
final class Text
{
    #[SqlFunction('similarity')]
    public static function similarity(string $a, string $b): float
    {
        throw new \LogicException('Only available in a query');
    }

    #[SqlFunction(expression: '{0} ILIKE {1}')]
    public static function like(string $text, string $pattern): bool
    {
        throw new \LogicException('Only available in a query');
    }
}

$db->from(Product::class)->where(fn(Product $p) => Text::similarity($p->name, $search) > 0.4);
```

Una query non chiama mai il corpo PHP: può lanciare un'eccezione, o fare lo stesso calcolo, per le closure che usi anche su entità caricate. `expression` copre gli operatori, con gli argomenti per posizione.

## Procedure

`call()` esegue una procedura, e restituisce i suoi parametri `OUT` e `INOUT` per nome:

```php
$result = $db->call('close_month', 2026, 3);          // CALL close_month(?, ?)
$result = $db->call('close_month', year: 2026, month: 3);
```

## Funzioni che restituiscono righe

Una funzione che restituisce le righe di una tabella (`RETURNS SETOF customers`) si interroga come la tabella:

```php
$db->from(Customer::class, function: 'inactive_customers', arguments: [$since])
    ->where(fn(Customer $c) => $c->phone !== null)
    ->toList();                                       // FROM inactive_customers(?) t0
```

## Quando usare un trigger

Un trigger rallenta ogni scrittura della sua tabella, e i test PHP non vedono la sua logica. Riservalo all'integrità dei dati, e tieni le regole dell'applicazione in PHP.
