---
title: Fonctions et triggers
description: Garder les fonctions, procédures et triggers de PostgreSQL avec le code, et les utiliser depuis les entités et les requêtes.
source_blob: 2eed3e1d904f
---

Certaines règles sont mieux gardées par la base de données, comme un total qui doit rester juste quel que soit l'auteur de l'écriture. Eyrie garde leur SQL dans votre projet, suit leurs modifications dans les migrations, et permet aux entités et aux closures de les utiliser.

Cette page montre le SQL de PostgreSQL. [Sur MySQL](mysql.md#fonctions-procédures-et-triggers), les fichiers s'écrivent autrement ; SQLite n'a pas de code stocké.

## Fonctions et procédures

Écrivez chacune dans un fichier `.sql` du répertoire `database/` (`functions` dans la configuration), avec `CREATE OR REPLACE` :

```sql
-- database/set_line_total.sql
CREATE OR REPLACE FUNCTION set_line_total() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    NEW.total := NEW.unit_price * NEW.quantity;
    RETURN NEW;
END $$;
```

`eyrie:migrations:generate` exécute ces fichiers dans une transaction qu'elle annule, et demande à PostgreSQL ce qui a changé : une nouvelle fonction, ou un autre corps, part dans la migration suivante. `eyrie:schema:check` fait de même en CI. Un fichier peut utiliser la fonction d'un autre, quels que soient leurs noms. N'exécutez pas ces commandes sur une base de production en charge : elles verrouillent un instant les tables des triggers.

Quand le fichier d'une fonction disparaît, la migration suivante propose de la supprimer, en commentaire. `ignored_functions` liste celles à garder.

## Triggers

Un trigger est déclaré sur son entité, et sa fonction écrite dans un fichier :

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

| Option | Signification |
|---|---|
| `before`, `after` | Les opérations : `insert`, `update`, `delete`, `truncate` |
| `function` | La fonction à exécuter |
| `name` | Le nom du trigger, par défaut celui de la fonction |
| `when` | Une condition SQL, comme `'NEW.price <> OLD.price'` |
| `each` | `row`, par défaut, ou `statement` |

Les triggers demandent PostgreSQL 14 ou plus. Une nouvelle version d'une fonction ne recalcule pas les lignes existantes : ajoutez un `UPDATE` à la migration si c'est nécessaire.

## Valeurs calculées par la base de données

Une propriété portant `#[Generated]` n'est jamais écrite. Elle est relue après chaque `insert()`, `update()` et `save()`, sans autre requête.

Pour un calcul sur la même ligne, aucun trigger n'est nécessaire : `#[Generated('unit_price * quantity')]` crée une colonne calculée par PostgreSQL. Seul le travail d'un trigger `before` est relu : rechargez l'entité après un trigger `after` qui la modifie.

## Fonctions dans les closures

Une méthode statique ou une fonction portant `#[SqlFunction]` représente une fonction de la base de données. Sa signature donne les types :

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

Une requête n'appelle jamais le corps PHP : il peut lever une exception, ou faire le même calcul, pour les closures que vous utilisez aussi sur des entités chargées. `expression` couvre les opérateurs, avec les arguments par position.

## Procédures

`call()` exécute une procédure, et retourne ses paramètres `OUT` et `INOUT` par nom :

```php
$result = $db->call('close_month', 2026, 3);          // CALL close_month(?, ?)
$result = $db->call('close_month', year: 2026, month: 3);
```

## Fonctions qui retournent des lignes

Une fonction qui retourne les lignes d'une table (`RETURNS SETOF customers`) s'interroge comme la table :

```php
$db->from(Customer::class, function: 'inactive_customers', arguments: [$since])
    ->where(fn(Customer $c) => $c->phone !== null)
    ->toList();                                       // FROM inactive_customers(?) t0
```

## Quand utiliser un trigger

Un trigger ralentit chaque écriture de sa table, et les tests PHP ne voient pas sa logique. Réservez-le à l'intégrité des données, et gardez les règles de l'application en PHP.
