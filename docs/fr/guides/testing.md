---
title: Tests
description: "Créer les tables dans les tests, isoler chaque test dans une transaction, exécuter des tests rapides sur SQLite, et vérifier le SQL et le nombre d'instructions."
source_blob: 55d5d9c7e147
---

Cette page montre comment tester du code qui utilise Eyrie : créer les tables, garder les tests indépendants, choisir la base de données, et vérifier le SQL qu'une requête envoie. Les exemples utilisent [PHPUnit][phpunit].

## Créer les tables

Une base de données de test n'a pas besoin de migrations. `createTables()` crée les tables, les index et les clés étrangères des entités trouvées dans les fichiers ou répertoires donnés, sur PostgreSQL, MySQL, MariaDB et SQLite :

```php
use Eyrie\Database;
use PHPUnit\Framework\TestCase;

final class UserRepositoryTest extends TestCase
{
    private Database $db;

    protected function setUp(): void
    {
        $this->db = new Database(\PDO::connect('sqlite::memory:'), sys_get_temp_dir().'/eyrie-tests');
        $this->db->createTables([__DIR__.'/../src/Entity']);
    }
}
```

- **Elle a besoin d'une base de données vide.** Elle crée chaque table sans vérifier ce qui existe : une table déjà présente fait lever une `\PDOException` à la base de données.
- **Elle lève `Eyrie\Exception\LogicException` lorsqu'aucune entité n'est trouvée** dans les chemins donnés, par exemple après une faute de frappe dans le répertoire.
- **Elle ne crée pas les fonctions de la base de données.** Sur PostgreSQL, MySQL et MariaDB, une entité portant un [`#[Trigger]`](database.md#triggers) lui fait lever `Eyrie\Exception\LogicException` : exécutez plutôt les [migrations](migrations.md), avec `$migrations->run()`. SQLite n'a pas de triggers.
- **Sur MySQL et MariaDB, elle ne peut pas s'exécuter dans une transaction :** la base de données valide la transaction à la création d'une table, `createTables()` lève donc `Eyrie\Exception\LogicException` lorsqu'une transaction est ouverte. Créez les tables avant de démarrer la transaction du test.

Pour tester les migrations elles-mêmes, exécutez-les au lieu de `createTables()` : `$migrations->run()` crée les mêmes tables à partir des fichiers du répertoire des migrations, et `$migrations->check()` retourne `[]` lorsque la base de données correspond aux entités. Voir [Migrations](migrations.md#depuis-php).

## Annuler chaque test

Créer les tables pour chaque test est lent sur un serveur de base de données. Créez-les une seule fois, puis exécutez chaque test dans une transaction annulée dans `tearDown()` : chaque test part des mêmes données, et rien ne reste dans la base de données. Les tests d'Eyrie lui-même utilisent ce modèle :

```php
use Eyrie\Database;
use PHPUnit\Framework\TestCase;

final class OrderServiceTest extends TestCase
{
    private static Database $db;

    public static function setUpBeforeClass(): void
    {
        self::$db = new Database(\PDO::connect('pgsql:host=localhost;dbname=app_test', 'app', 'secret'), sys_get_temp_dir().'/eyrie-tests');
        // les tables sont créées par les migrations une seule fois, avant la suite de tests, ou ici :
        // self::$db->createTables([__DIR__.'/../src/Entity']);
    }

    protected function setUp(): void
    {
        self::$db->pdo->beginTransaction();
        self::$db->insert(new Customer('Ada'), new Customer('Grace'));   // les données du test
    }

    protected function tearDown(): void
    {
        self::$db->pdo->rollBack();
    }
}
```

- **La transaction est ouverte sur l'objet `PDO`,** via `$db->pdo`. Eyrie voit qu'une transaction est ouverte : `$db->transaction()`, et les écritures de plusieurs entités, qui s'exécutent dans une transaction, utilisent un savepoint à l'intérieur. Leur comportement est le même qu'en production, et tout est quand même annulé à la fin.
- **Sur MySQL et MariaDB,** une instruction `CREATE` ou `ALTER` valide la transaction. Créez les tables avant, pas pendant le test.
- **Un test qui utilise sa propre connexion,** comme un second processus ou un second objet `PDO`, ne voit pas les lignes de la transaction ouverte.

## SQLite en mémoire

Une base de données en mémoire n'a pas besoin de serveur, et chaque connexion démarre vide : c'est la manière la plus rapide de tester le code qui construit les requêtes.

```php
use Eyrie\Database;

$db = new Database(\PDO::connect('sqlite::memory:'), sys_get_temp_dir().'/eyrie-tests');
$db->createTables([__DIR__.'/../src/Entity']);
```

SQLite donne les mêmes résultats que les autres bases de données pour les requêtes qu'il prend en charge, mais pas pour tout : pas de fonctions stockées ni de triggers, d'autres règles pour les tailles, les nombres et les verrous. Utilisez-le comme premier niveau, et conservez des tests sur la base de données de production. [SQLite](sqlite.md#ce-qui-diffère-de-postgresql) liste les différences.

### Dans une application Symfony

Définissez l'URL de l'environnement de test :

```yaml
# config/packages/eyrie.yaml
when@test:
    eyrie:
        url: 'sqlite:///:memory:'
```

Une base de données en mémoire disparaît avec sa connexion. Le client de test de Symfony démarre un nouveau kernel pour chaque requête, avec une nouvelle connexion, et les tables sont perdues : appelez `$client->disableReboot()`, ou utilisez un fichier, comme `sqlite:///%kernel.project_dir%/var/test.db`.

## Vérifier le SQL d'une requête

`toSql()` traduit une requête sans l'exécuter, et retourne le SQL et ses paramètres. Aucune connexion n'est nécessaire :

```php
use Eyrie\Database;

$minimum = 18;
[$sql, $params] = $db->from(User::class)->where(fn(User $u) => $u->age >= $minimum)->toSql();

self::assertStringContainsString('"age" >= ?', $sql);
self::assertSame([18], $params);
```

Le tenant, les filtres et la condition de `#[SoftDelete]` font partie du SQL, ce qui rend `toSql()` utile pour vérifier qu'une requête est limitée à son tenant. Le SQL exact qu'Eyrie génère peut changer dans n'importe quelle version : vérifiez les parties qui comptent plutôt que l'instruction entière. Voir la [référence de l'API](../api/query.md#tosql).

## Compter les instructions

Un [`QueryLogger`](../api/extension.md#querylogger) reçoit chaque instruction qui a réussi. Un logger qui les conserve vérifie combien d'instructions un morceau de code envoie, par exemple qu'un `include()` charge une relation sans une instruction par entité (le problème « N+1 ») :

```php
use Eyrie\Database;
use Eyrie\QueryLogger;

final class StatementLog implements QueryLogger
{
    /** @var list<string> */
    public array $statements = [];

    public function log(string $sql, array $params, float $milliseconds): void
    {
        $this->statements[] = $sql;
    }
}

$log = new StatementLog();
$db = new Database(\PDO::connect('sqlite::memory:'), sys_get_temp_dir().'/eyrie-tests', logger: $log);
$db->createTables([__DIR__.'/../src/Entity']);
$log->statements = [];

$orders = $db->from(Order::class)->include(fn(Order $o) => $o->customer)->toList();

self::assertCount(1, $log->statements);   // les commandes et leurs clients, avec une jointure
```

## Erreurs de traduction

Une closure qui ne peut pas être traduite lève `Eyrie\Exception\UntranslatableExpression` à la première exécution de la requête. Pour les trouver toutes sans exécuter chaque requête, exécutez `bin/console eyrie:lint` (Symfony), `php artisan eyrie:warm` (Laravel) ou la règle PHPStan en CI : voir [Outils de qualité du code](code-tools.md) et [Cache et runtimes](runtimes.md#préchauffer-le-cache).

[phpunit]: https://phpunit.de
