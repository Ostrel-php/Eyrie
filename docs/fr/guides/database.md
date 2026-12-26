---
title: Fonctions et triggers
description: Conserver les fonctions, procédures et triggers de PostgreSQL avec le code, les utiliser depuis les entités et les requêtes, et exécuter du SQL brut.
source_blob: 203b966a84e4
---

Certaines règles sont mieux gardées par la base de données, comme un total qui doit rester juste quel que soit ce qui écrit la ligne. Eyrie conserve leur SQL dans votre projet, suit leurs modifications dans les migrations, et permet aux entités et aux closures de les utiliser.

Cette page montre le SQL de PostgreSQL. [Sur MySQL](mysql.md#fonctions-procédures-et-triggers), les fichiers s'écrivent d'une autre manière ; SQLite n'a pas de code stocké.

## Fonctions et procédures

Écrivez chacune dans un fichier `.sql` du répertoire des fonctions, avec `CREATE OR REPLACE`. Ce répertoire est défini par l'option `functions` :

| Installation | Option | Défaut |
|---|---|---|
| Symfony | `eyrie.functions` dans `config/packages/eyrie.yaml` | `%kernel.project_dir%/database` |
| Laravel | `functions` dans `config/eyrie.php` | `database_path('functions')` |
| [Sans framework](migrations.md#sans-framework) | l'argument `functions:` de `new Migrations()` | aucun : aucune fonction n'est suivie |

Voir [Configuration](configuration.md) pour chaque option.

```sql
-- database/set_line_total.sql
CREATE OR REPLACE FUNCTION set_line_total() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    NEW.total := NEW.unit_price * NEW.quantity;
    RETURN NEW;
END $$;
```

`eyrie:migrations:generate` exécute ces fichiers dans une transaction qu'il annule, et demande à PostgreSQL ce qui a changé : une nouvelle fonction, ou un autre corps, va dans la migration suivante. `eyrie:schema:check` fait de même en CI. Un fichier peut utiliser une fonction d'un autre, quels que soient leurs noms. N'exécutez pas ces commandes sur une base de données de production sous charge : elles verrouillent un instant les tables des triggers.

Lorsque le fichier d'une fonction disparaît, la migration suivante propose de la supprimer, en commentaire. L'option `ignored_functions` (`ignoredFunctions:` de `new Migrations()`) liste les fonctions et triggers à conserver, par nom ou par motif, comme `pgcrypto_*` : leur suppression n'est jamais proposée.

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
echo $line->total;   // calculé par le trigger
```

| Option | Signification |
|---|---|
| `before`, `after` | Les opérations : `insert`, `update`, `delete`, `truncate` |
| `function` | La fonction à exécuter |
| `name` | Le nom du trigger, par défaut celui de la fonction |
| `when` | Une condition SQL, comme `'NEW.price <> OLD.price'` |
| `each` | `row`, par défaut, ou `statement` |

Les triggers nécessitent PostgreSQL 14 ou plus. Une nouvelle version d'une fonction ne recalcule pas les lignes existantes : ajoutez un `UPDATE` à la migration lorsque c'est important.

## Valeurs calculées par la base de données

Une propriété portant `#[Generated]` n'est jamais écrite. Elle est relue après chaque `insert()`, `update()` et `save()`, sans autre requête.

Pour un calcul sur la même ligne, aucun trigger n'est nécessaire : `#[Generated('unit_price * quantity')]` crée une colonne calculée par PostgreSQL. Seul le travail d'un trigger `before` est relu : rechargez l'entité après un trigger `after` qui la modifie.

## Fonctions dans les closures

Une méthode statique ou une fonction portant `#[SqlFunction]` représente une fonction de la base de données. Sa signature donne les types :

```php
use Eyrie\Mapping\SqlFunction;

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

Une requête n'appelle jamais le corps PHP (sauf sur [SQLite](sqlite.md#ce-qui-diffère-de-postgresql), qui l'exécute) : il peut lever une exception, ou faire le même calcul, pour les closures que vous utilisez aussi sur des entités chargées.

L'attribut prend soit `name`, la fonction de la base de données appelée avec les arguments dans l'ordre, soit `expression`, n'importe quel SQL avec `{0}`, `{1}`... pour les arguments par position, ce qui couvre les opérateurs. Donner les deux, ou aucun, lève une `Eyrie\Exception\InvalidArgumentException` à la lecture de l'attribut.

## Procédures

`call()` exécute une procédure, et retourne ses paramètres `OUT` et `INOUT` par nom :

```php
$result = $db->call('close_month', 2026, 3);          // CALL close_month(?, ?)
$result = $db->call('close_month', year: 2026, month: 3);
```

- Les arguments sont les paramètres `IN` et `INOUT`, par position ou par nom. Ils sont envoyés comme paramètres, convertis comme dans les requêtes (dates, enums, objets valeur).
- Le résultat est un tableau des paramètres `OUT` et `INOUT`, par nom, tels que la base de données les retourne. Une procédure sans de tels paramètres retourne `[]`.
- Le nom, éventuellement avec son schéma (`accounting.close_month`), ne peut pas être un paramètre : il est vérifié, et un nom qui n'est pas un identifiant valide lève une `Eyrie\Exception\InvalidArgumentException`.
- Sur SQLite, qui n'a pas de code stocké, `call()` lève une `Eyrie\Exception\LogicException`.
- Sur MySQL et MariaDB, un argument `IN` ou `INOUT` manquant, ou un argument que la procédure n'a pas, lève une `Eyrie\Exception\InvalidArgumentException`.
- Une erreur levée par la procédure lève la `\PDOException` de PDO.

Voir [`call()`](../api/database.md#call) dans la référence de l'API.

## Fonctions qui retournent des lignes

Une fonction qui retourne les lignes d'une table (`RETURNS SETOF customers`) est interrogée comme la table :

```php
$db->from(Customer::class, function: 'inactive_customers', arguments: [$since])
    ->where(fn(Customer $c) => $c->phone !== null)
    ->toList();                                       // FROM inactive_customers(?) t0
```

Les arguments sont envoyés comme paramètres. La fonction doit retourner les colonnes de la table de l'entité. Seul PostgreSQL a de telles fonctions : sur MySQL, MariaDB et SQLite, `from()` avec une `function` lève une `Eyrie\Exception\LogicException`.

## SQL brut

Pour une instruction qu'une requête ne peut pas exprimer, trois méthodes exécutent du SQL tel qu'il est écrit :

```php
use Eyrie\Database;

$rows = $db->fetchAll('SELECT id, email FROM users WHERE age >= ?', [18]);
// [[1, 'ada@example.com'], [2, 'alan@example.com']]

foreach ($db->iterate('SELECT id, email FROM users WHERE status = ?', [UserStatus::Active->value]) as [$id, $email]) {
    // une ligne à la fois
}

$count = $db->execute('UPDATE users SET status = ? WHERE id = ?', ['disabled', 7]);
```

| Méthode | Retourne |
|---|---|
| [`fetchAll($sql, $params)`](../api/database.md#fetchall) | toutes les lignes, sous forme de liste de listes : les valeurs de chaque ligne dans l'ordre du `SELECT`, telles que PDO les retourne (aucune entité, aucune conversion des résultats) |
| [`iterate($sql, $params)`](../api/database.md#iterate) | un `Generator` des mêmes lignes, une à la fois |
| [`execute($sql, $params)`](../api/database.md#execute) | le nombre de lignes affectées, pour une instruction qui n'en retourne aucune |

- Chaque paramètre s'écrit `?` dans le SQL, et est donné dans la liste `$params`, dans le même ordre. Les valeurs sont liées par PDO, jamais concaténées dans le SQL.
- Un paramètre est un `int`, un `float`, un `bool`, une `string`, `null`, ou un objet converti comme dans les requêtes : une date est écrite dans le format qu'Eyrie stocke (avec son fuseau horaire sur PostgreSQL, en UTC sur MySQL, MariaDB et SQLite), une enum donne sa valeur, un objet valeur sa valeur stockée, et un objet avec `__toString()` son texte. Pour une colonne de type `DATE`, donnez `$date->format('Y-m-d')`. Un tableau lève une `Eyrie\Exception\InvalidArgumentException` (`A value of type array cannot be sent to the database`) : donnez ses valeurs une par une, ou encodez-le avec `json_encode()`.
- `iterate()` ne copie pas les lignes dans un tableau PHP, mais PostgreSQL envoie tout le résultat à PDO avant la première ligne, et MySQL aussi. Pour un résultat volumineux, un [`foreach` sur une requête](queries.md#lire-beaucoup-de-lignes) le lit plutôt par lots.
- MySQL et MariaDB comptent les lignes dont les valeurs ont changé, pas les lignes trouvées, sauf si la connexion a été ouverte avec `\Pdo\Mysql::ATTR_FOUND_ROWS`, comme le font les bridges Symfony et Laravel (voir [MySQL](mysql.md)).
- Pour obtenir des entités, utilisez [`fromSql()`](queries.md#des-entités-depuis-du-sql-brut) : le tenant, la suppression logique et les filtres s'appliquent à ses lignes.
- Le SQL de ces méthodes n'est pas modifié par Eyrie : les [filtres](queries.md#filtres-pour-toutes-les-requêtes), les [tenants et la suppression logique](soft-delete-and-tenants.md) ne sont **pas** appliqués. Ajoutez leurs conditions vous-même.
- Les instructions sont transmises au [logger de requêtes](#journaliser-les-instructions), et s'exécutent dans la transaction courante : englobez-en plusieurs dans [`$db->transaction()`](writes.md#transactions) pour les rendre atomiques.
- Une instruction refusée par la base de données lève la `\PDOException` de PDO.

Pour tout le reste, `$db->pdo` est la connexion PDO elle-même, ouverte à la première utilisation lorsque la base de données a reçu une closure. Préférez les méthodes ci-dessus, qui passent par le logger, la reconnexion des workers et la détection des deadlocks ; et ne démarrez jamais de transaction dessus, utilisez `$db->transaction()`.

## Journaliser les instructions

Chaque instruction qu'Eyrie exécute, qu'elle vienne des requêtes, des écritures ou du SQL brut, est transmise à un logger après avoir réussi. Un logger implémente [`Eyrie\QueryLogger`](../api/extension.md#querylogger), et est passé au constructeur :

```php
use Eyrie\Database;
use Eyrie\QueryLogger;

final class EchoLogger implements QueryLogger
{
    public function log(string $sql, array $params, float $milliseconds): void
    {
        printf("%.1f ms  %s\n", $milliseconds, $sql);
    }
}

$db = new Database($pdo, __DIR__.'/var/eyrie', logger: new EchoLogger());
```

`$sql` est l'instruction telle qu'elle est envoyée à la base de données, `$params` les valeurs de ses paramètres après conversion, et `$milliseconds` sa durée. Une instruction qui échoue n'est pas journalisée : elle lève une exception à la place.

Dans Symfony, le bundle passe son propre logger en mode debug, qui alimente le [profiler](symfony.md#profiler). Il n'en passe aucun en production.

À titre d'exemple, un adaptateur vers un logger PSR-3, qui nécessite le paquet `psr/log` (qui n'est pas une dépendance d'Eyrie) :

```php
use Eyrie\QueryLogger;
use Psr\Log\LoggerInterface;

final class PsrQueryLogger implements QueryLogger
{
    public function __construct(private LoggerInterface $logger)
    {
    }

    public function log(string $sql, array $params, float $milliseconds): void
    {
        $this->logger->debug($sql, ['params' => $params, 'ms' => $milliseconds]);
    }
}
```

## Quand utiliser un trigger

Un trigger ralentit chaque écriture de sa table, et les tests PHP ne voient pas sa logique. Réservez-le à l'intégrité des données, et gardez les règles de l'application en PHP.
