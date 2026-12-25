---
title: MySQL et MariaDB
description: "Utiliser Eyrie sur MySQL 8.4 ou MariaDB 10.11, ou plus récent : connexion, textes, dates, migrations, triggers et procédures."
source_blob: 4df15257f1bd
---

Eyrie fonctionne sur MySQL 8.4 ou plus, et sur MariaDB 10.11 ou plus, avec l'extension `pdo_mysql`. Les entités et les closures sont les mêmes que sur PostgreSQL, et ont la même signification :

```php
use Eyrie\Database;

$pdo = \PDO::connect('mysql:host=localhost;dbname=app;charset=utf8mb4', 'app', 'secret', [
    \Pdo\Mysql::ATTR_FOUND_ROWS => true,
    \Pdo\Mysql::ATTR_MULTI_STATEMENTS => false,
]);
$db = new Database($pdo, __DIR__.'/var/eyrie');
```

- **`charset=utf8mb4`** est obligatoire : Eyrie refuse une connexion avec un autre jeu de caractères, avec une `Eyrie\Exception\LogicException`.
- **`ATTR_FOUND_ROWS`** fait retourner à `update()` le nombre de lignes trouvées, comme sur PostgreSQL, et pas seulement celles dont les valeurs changent.
- **`ATTR_MULTI_STATEMENTS => false`** est recommandé : avec plusieurs instructions dans un même texte, PDO ne signalerait que les erreurs de la première.

Ces réglages ne comptent que sans framework. Le bundle [Symfony](symfony.md) et le service provider [Laravel](laravel.md) ouvrent déjà la connexion avec `charset=utf8mb4`, `ATTR_FOUND_ROWS` et `ATTR_MULTI_STATEMENTS => false` : voir [Options PDO définies par les intégrations](configuration.md#options-pdo-définies-par-les-intégrations).

Lorsqu'une closure ouvre la connexion, nommez le driver. Sans lui, la closure est lue comme une connexion PostgreSQL, et la première instruction lève `Eyrie\Exception\LogicException` :

```php
$db = new Database(fn() => \PDO::connect('mysql:...'), __DIR__.'/var/eyrie', driver: 'mysql');
```

Dans un framework, tout cela vient de la configuration : une URL `mysql://app:secret@localhost:3306/app` pour [Symfony](symfony.md), une connexion `mysql` pour [Laravel](laravel.md). La query string d'une URL est ignorée : `?charset=` n'a aucun effet, car les intégrations utilisent toujours `utf8mb4`.

Eyrie modifie la session de sa connexion : mode strict, UTC, et noms entre guillemets doubles, comme en SQL standard. Ne partagez pas cette connexion avec du code qui écrit des textes entre guillemets doubles.

**Pour MariaDB,** nommez le driver `mariadb` : dans le constructeur, dans une URL `mariadb://`, ou avec une connexion `mariadb` de Laravel. Une URL `mysql://` qui a `serverVersion=11.8.10-MariaDB`, comme pour Doctrine, fonctionne aussi. Eyrie lève une exception lorsque le serveur n'est pas celui que le driver nomme : `Eyrie\Exception\InvalidArgumentException` dans le constructeur pour un objet `PDO`, `Eyrie\Exception\LogicException` à la première instruction pour une closure.

## Les textes

Par défaut, MySQL ignore la casse et les accents : `'ada' = 'ÀDA'`. Les tables créées par Eyrie comparent les textes exactement, comme le fait PHP, avec la collation `utf8mb4_0900_bin`, ou `utf8mb4_nopad_bin` sur MariaDB. Cela s'applique aussi aux groupes et aux contraintes d'unicité.

Une `string` est un `LONGTEXT`. Dans une clé, un index, une contrainte d'unicité ou une clé étrangère, c'est un `VARCHAR(255)`, car MySQL n'indexe qu'un texte de taille limitée. `#[Column]` donne une autre taille :

```php
#[Entity(table: 'customers')]
#[Index('name')]
final class Customer
{
    public private(set) int $id;

    public string $name;                                             // VARCHAR(255) : indexée

    #[Unique, Column(type: 'VARCHAR(100)')]
    public string $email;                                            // VARCHAR(100)

    #[Column(type: 'VARCHAR(50) COLLATE utf8mb4_unicode_ci')]
    public string $city;                                             // ignore la casse et les accents

    public string $notes;                                            // LONGTEXT
}
```

Un texte plus long est refusé, jamais tronqué. Pour `#[Index(expression: 'lower(email)')]`, donnez à la colonne un type `VARCHAR`.

## Ce qui diffère de PostgreSQL

- **Les dates** sont des colonnes `DATETIME(6)` en UTC. Écrivez-les de cette manière si vous insérez des lignes sans Eyrie.
- **Les fuseaux horaires :** `format()`, `modify()` et `setTimezone()` ont besoin des fuseaux horaires du serveur lorsque celui de PHP n'est pas UTC. Chargez-les une fois, avec `mariadb-tzinfo-to-sql` sur MariaDB :

```bash
mysql_tzinfo_to_sql /usr/share/zoneinfo | mysql --user=root --password mysql
```

- **Un nombre comparé à un texte :** MySQL est le seul à trouver que `'1abc'` est égal à `1`, et `'abc'` à `0`. Eyrie compare les textes, et refuse un texte qui n'est pas un nombre pour une colonne de nombres.
- **Les clés :** une clé calculée par une valeur par défaut, comme `(UUID())`, ne peut pas être relue. Donnez-la en PHP.
- **`#[Generated]` :** les valeurs sont relues par une requête supplémentaire pour chaque entité.
- **Les clés étrangères** sont vérifiées immédiatement, et non à la fin de la transaction. Insérez deux entités qui font référence l'une à l'autre l'une sans l'autre, puis mettez à jour.
- **`foreach` sur une requête :** le driver garde tout le résultat en mémoire, environ 5 Mo pour 100 000 lignes de trois colonnes.
- **Une division par zéro** donne `null` dans une requête, là où PostgreSQL lève une erreur.
- **JSON :** `->>` nécessite une autre syntaxe dans [`#[SqlFunction]`](types.md#json) :

```php
#[SqlFunction(expression: "JSON_UNQUOTE(JSON_EXTRACT({0}, CONCAT('$.', {1})))")]
public static function text(array $json, string $key): ?string
```

`from(function: ...)` et les options `where` et `using` d'un index sont refusés.

## Ce qui diffère sur MariaDB

- **Les valeurs calculées :** les clés et les valeurs de `#[Generated]` sont retournées par `insert()` lui-même, y compris pour une clé comme `(UUID())`.
- **Les index :** un index sur une expression n'existe pas. Donnez l'expression à une propriété, `#[Generated('lower(email)')]`, et indexez cette propriété.
- **`forUpdate()` et `forShare()`** verrouillent aussi les lignes lues via `include()` ou une relation. `forShare()` s'écrit `LOCK IN SHARE MODE`.
- **JSON** est conservé sous forme de texte, avec l'ordre de ses clés. Deux valeurs sont tout de même comparées sans tenir compte de cet ordre.

## Modifier les tables

Les [migrations](migrations.md) sont générées et vérifiées comme sur PostgreSQL, avec ces différences :

- **Une migration qui échoue n'est pas annulée :** MySQL valide après chaque `CREATE` et `ALTER`. `eyrie:migrations:status` l'affiche comme `failed`. Corrigez le fichier à partir de l'instruction qui a échoué, puis exécutez `eyrie:migrations:run` : il reprend à partir de là.
- **Sur des tables existantes,** les types qui contiennent les mêmes valeurs sont conservés, comme `INT` ou `DATETIME`. Les textes qui ignorent la casse sont convertis : vérifiez d'abord les valeurs uniques, et nommez la collation des colonnes à conserver telles quelles. Chaque `MODIFY COLUMN` copie la table : regroupez-les dans un seul `ALTER TABLE` pour une table volumineuse.
- **`createTables()`** ne peut pas s'exécuter dans une transaction : elle lève `Eyrie\Exception\LogicException`, car MySQL validerait la transaction à la création d'une table. Voir [Tests](testing.md).
- **Une connexion persistante** conserve les tables temporaires et les variables de la requête précédente.

## Fonctions, procédures et triggers

Ils fonctionnent comme dans [Fonctions et triggers](database.md), avec le SQL de MySQL dans les fichiers. Une fonction ou une procédure est écrite telle quelle, sans `DELIMITER` :

```sql
-- database/initials.sql
CREATE FUNCTION initials(name TEXT) RETURNS TEXT DETERMINISTIC
BEGIN
    RETURN UPPER(LEFT(name, 2));
END
```

Un trigger de MySQL contient son propre code : `function` nomme le fichier de son corps.

```php
#[Trigger(before: ['insert', 'update'], function: 'set_line_total')]
```

```sql
-- database/set_line_total.sql
SET NEW.total = NEW.unit_price * NEW.quantity
```

- Un trigger est créé pour chaque opération, nommé d'après la table : `order_lines_set_line_total_insert`.
- Les options `when` et `each: 'statement'` et l'opération `truncate` sont refusées : écrivez la condition dans le corps, avec `IF`.
- **Droits :** avec son journal binaire, activé par défaut, MySQL ne permet qu'à un administrateur de créer une fonction ou un trigger. Exécutez les migrations avec un tel utilisateur, ou activez `log_bin_trust_function_creators`. Les procédures n'ont pas besoin d'un tel droit.
