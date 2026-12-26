---
title: Soft delete et tenants
description: Masquer les lignes supprimées et limiter chaque tenant à ses propres lignes, dans chaque requête et chaque écriture.
source_blob: 61c028e1bae8
---

Deux attributs de mapping masquent des lignes dans chaque requête d'une entité et vérifient ses écritures :

- `#[SoftDelete]` marque une ligne comme supprimée avec une date, au lieu de la retirer.
- `#[Tenant]` limite une requête ou une écriture aux lignes d'un tenant, comme le client d'une application SaaS.

Eyrie les applique lui-même, y compris dans les jointures et les sous-requêtes qui atteignent l'entité. Ils ne peuvent pas être oubliés dans une requête, comme pourrait l'être une condition copiée dans chaque `where()`. Les [filtres](queries.md#filtres-pour-toutes-les-requêtes) couvrent les autres conditions que chaque requête doit avoir.

Les exemples de cette page utilisent ces deux entités :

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
    public Customer $tenant;                         // colonne tenant_id

    #[SoftDelete]
    public ?\DateTimeImmutable $deletedAt = null;    // colonne deleted_at
}
```

Une entité peut avoir l'un des deux attributs, les deux, ou aucun. Les deux sont décrits dans la [référence du mapping](../api/mapping.md#softdelete).

## Soft delete

`#[SoftDelete]` se place sur une propriété `DateTimeImmutable` nullable. Une ligne est supprimée lorsque sa colonne n'est pas `NULL`.

### Lecture

Les lignes supprimées sont exclues :

- de chaque requête de l'entité : `toList()`, `first()`, `count()`, les agrégats, `page()`, `groupBy()` ;
- des collections chargées par `include()`, comme `$c->invoices` ;
- des sous-requêtes de `array_any()`, `array_all()` et `count()` sur une collection, et des requêtes d'une autre entité écrites dans une closure (voir [Autres entités](queries.md#autres-entités)).

```php
$invoices = $db->from(Invoice::class)->toList();
// SELECT ... FROM "invoices" t0 WHERE t0."deleted_at" IS NULL AND ...
```

Une entité atteinte par une relation many-to-one est tout de même lue lorsqu'elle est supprimée, dans une condition, une projection ou `include()`. Une ligne supprimée existe toujours, de même que la ligne qui y fait référence : la masquer rendrait `null` une relation non nullable. Si `Customer` avait un `#[SoftDelete]`, une facture d'un client supprimé conserverait son client.

Deux méthodes lisent les lignes supprimées à la demande :

```php
$db->from(Invoice::class)->withDeleted()->toList();   // les lignes supprimées aussi
$db->from(Invoice::class)->onlyDeleted()->toList();   // seulement les lignes supprimées
```

Elles s'appliquent à l'entité interrogée. Les collections chargées par `include()` et les sous-requêtes excluent toujours leurs lignes supprimées. Sur une entité sans `#[SoftDelete]`, `withDeleted()` et `onlyDeleted()` lèvent une `Eyrie\Exception\LogicException`.

### Écriture

| Appel | Effet |
|---|---|
| `$db->softDelete(...$invoices)` | Écrit la date courante dans la colonne, par clé primaire, et la donne à chaque entité |
| `$db->restore(...$invoices)` | Écrit `NULL` dans la colonne, et le donne à chaque entité |
| `$query->softDelete()` | Écrit la date courante pour chaque ligne correspondante, en une seule instruction. Retourne le nombre de lignes |
| `$db->delete(...$invoices)`, `$query->delete()` | Exécutent un `DELETE` : les lignes sont retirées, comme pour toute entité |

```php
$db->softDelete($invoice);
$db->restore($invoice);

$db->from(Invoice::class)->where(fn(Invoice $i) => $i->total === 0)->softDelete();
```

Plusieurs entités données à `softDelete()` ou `restore()` sont écrites dans une seule transaction. Ces méthodes lèvent une `Eyrie\Exception\LogicException` pour une entité sans `#[SoftDelete]`, et une `Eyrie\Exception\StaleEntityException` lorsqu'une entité portant un `#[Version]` a été modifiée depuis son chargement.

Les `delete()`, `update()` et `softDelete()` ensemblistes d'une requête excluent les lignes déjà supprimées, comme toute requête. Pour les purger, ajoutez `withDeleted()` :

```php
$db->from(Invoice::class)
    ->withDeleted()
    ->where(fn(Invoice $i) => $i->deletedAt !== null && $i->deletedAt < new \DateTimeImmutable('-1 year'))
    ->delete();
```

`upsert()` **restaure** la ligne supprimée qui a la clé, puisque l'entité donnée n'est pas supprimée : un import fait revenir ce qu'un utilisateur avait supprimé. Une entité dont la date de suppression est définie l'écrit. Avec une clé qui écarte les lignes supprimées, `#[Unique('sku', where: 'deleted_at IS NULL')]` sur PostgreSQL et SQLite, une nouvelle ligne est insérée à côté de la ligne supprimée, et une entité supprimée lève une `Eyrie\Exception\LogicException` : chaque appel l'insérerait de nouveau.

`insertMissing()` ne modifie aucune ligne existante : il refuse une entité portant un `#[SoftDelete]`, avec une `Eyrie\Exception\LogicException`, sauf si sa clé écarte les lignes supprimées.

## Tenants

`#[Tenant]` se place sur une propriété : une relation many-to-one, comme `public Customer $tenant`, ou une colonne, comme `public int $tenantId`. Toutes les entités portant un `#[Tenant]` partagent le même type de tenant.

### Choisir le tenant

`forTenant()` retourne une copie de la base de données qui ne voit que les lignes d'un tenant. `allTenants()` retourne une copie qui voit les lignes de tous les tenants, pour les pages d'administration et les commandes :

```php
$db = $db->forTenant($customer);
$db->from(Invoice::class)->toList();
// SELECT ... FROM "invoices" t0 WHERE ... AND t0."tenant_id" = ?

$admin = $db->allTenants();
```

Le tenant donné à `forTenant()` peut être :

- une entité, comme le client de la requête ;
- la valeur de la colonne du tenant : un `int`, une `string`, une `BackedEnum`, ou un [objet valeur](types.md#objets-valeur) stocké sous forme d'entier ou de texte, comme un `Uuid`.

Un autre objet lève une `Eyrie\Exception\InvalidArgumentException`.

La copie partage la connexion et la transaction de la base de données dont elle provient, qui reste inchangée. Créez-la pour chaque requête HTTP, à partir de l'utilisateur courant : un tenant conservé dans un service partagé passerait à la requête suivante en mode worker. Les guides [Symfony](symfony.md#filtrer-selon-lutilisateur-courant) et [Laravel](laravel.md#filtrer-selon-lutilisateur-courant) montrent où.

### Sécurité par défaut

Une requête ou une écriture sur une entité portant un `#[Tenant]` lève une `Eyrie\Exception\LogicException` lorsque la base de données n'a ni `forTenant()` ni `allTenants()` :

```
Invoice has a #[Tenant]: choose it with forTenant(), or read every tenant with allTenants()
```

Un tenant oublié est une erreur, jamais les lignes de tous les tenants.

### Lecture

La condition sur le tenant est ajoutée :

- à chaque requête de l'entité, y compris ses agrégats, pages et groupes ;
- aux collections chargées par `include()`, et aux sous-requêtes de `array_any()`, `array_all()` et `count()` ;
- aux requêtes d'une autre entité écrites dans une closure ;
- à la clause `ON` des jointures d'une relation vers une entité, y compris lorsque le chemin vient de `orderByPath()` ou `wherePath()`.

Lorsque les données sont cohérentes, une ligne liée a le même tenant, et la condition de jointure ne change rien. Depuis la 1.1, une jointure faite à l'intérieur d'une sous-requête, comme `array_any($c->invoices, fn(Invoice $i) => $i->author->name === $name)`, la reçoit aussi : une requête qui y lit une entité portant un `#[Tenant]` a besoin de `forTenant()` ou `allTenants()`, comme toute autre.

Lorsque les données ne sont pas cohérentes, une relation vers une ligne d'un autre tenant est lue comme `null`. L'`include()` d'une relation qui ne peut pas être nulle lève alors une `Eyrie\Exception\LogicException` qui la nomme : corrigez la clé étrangère, ou lisez la ligne avec `allTenants()`.

### Écriture

| Appel | Règle |
|---|---|
| `insert()` | Donne le tenant à une entité dont la propriété du tenant n'est pas initialisée. Une entité d'un autre tenant lève une `Eyrie\Exception\LogicException` |
| `update()`, `delete()`, `softDelete()` d'entités | Ne modifient qu'une ligne du tenant. La ligne d'un autre tenant reste inchangée, et l'appel lève une `Eyrie\Exception\StaleEntityException`, comme pour une entité périmée |
| `$query->update()`, `$query->delete()`, `$query->softDelete()` | Ajoutent la condition : seules les lignes du tenant changent |
| `link()`, `unlink()` | Refusent une entité ou une cible d'un autre tenant avec une `Eyrie\Exception\LogicException`. Une référence est vérifiée en lisant sa ligne |
| `upsert()`, `insertMissing()` | La clé doit contenir la propriété du tenant, afin que la ligne d'un autre tenant ne soit jamais mise à jour. Sinon, ils lèvent une `Eyrie\Exception\LogicException` |

```php
$db = $db->forTenant($customer);

$invoice = new Invoice();
$invoice->total = 1200;
$db->insert($invoice);          // $invoice->tenant vaut maintenant $customer
```

Avec `allTenants()`, les écritures ne sont pas vérifiées : les entités donnent leur propre tenant.

Une relation qui peut être nulle vers une ligne d'un autre tenant est lue comme `null` par `include()`, et `update()` garde sa clé étrangère. Utilisez `track()` pour modifier un `clone` de l'entité, ou une entité reprise d'une session : voir [Modifier la copie d'une entité dont une relation est masquée](queries.md#modifier-la-copie-dune-entité-dont-une-relation-est-masquée).

### Schéma

Une migration générée (`eyrie:migrations:generate`) crée un index sur la colonne du tenant, puis la colonne de la date de suppression, que chaque requête de l'entité lit : `(tenant_id, deleted_at)`, ou l'une des deux lorsque l'entité n'a qu'un seul attribut. Il sert aussi une clé étrangère vers le tenant, et il n'est pas créé lorsqu'un index commence déjà par ces colonnes. Voir [Migrations](migrations.md).

Un `#[Unique]` d'une entité portant un `#[Tenant]` devrait contenir la colonne du tenant : sinon, deux tenants ne pourraient pas avoir la même valeur. `eyrie:schema:check` avertit lorsqu'il ne la contient pas.

## Ce qui n'est pas filtré

Le SQL brut (`fetchAll()`, `iterate()`, `execute()`), `call()` et `reference()` ne sont pas filtrés : Eyrie ne modifie pas le SQL écrit à la main, et `reference()` ne lit aucune ligne. Les lignes de [`fromSql()`](queries.md#des-entités-depuis-du-sql-brut) sont filtrées, pas les tables que lit son SQL.

Sur PostgreSQL, la [row-level security][rls] vérifie une condition dans la base de données elle-même, y compris pour le SQL brut et les autres clients. Par exemple, avec le tenant stocké dans un réglage de la transaction :

```sql
ALTER TABLE invoices ENABLE ROW LEVEL SECURITY;
CREATE POLICY tenant_isolation ON invoices
    USING (tenant_id = current_setting('app.tenant_id')::int);
```

```php
$db->transaction(function (Database $db) use ($customer) {
    $db->fetchAll("SELECT set_config('app.tenant_id', ?, true)", [(string) $customer->id]);
    // les requêtes de cette transaction ne voient que les lignes de ce client
});
```

Le propriétaire d'une table et les superutilisateurs ne sont pas soumis à ses politiques, sauf si la table a `FORCE ROW LEVEL SECURITY` : connectez l'application avec un autre rôle.

[rls]: https://www.postgresql.org/docs/current/ddl-rowsecurity.html
