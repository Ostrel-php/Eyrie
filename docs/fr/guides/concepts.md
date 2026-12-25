---
title: Comment fonctionne Eyrie
description: Comment Eyrie traduit les closures, les met en cache, exécute les requêtes, écrit les entités, charge les relations et gère la connexion.
source_blob: bed2fe853a2f
---

Cette page explique en un seul endroit les idées sur lesquelles repose Eyrie. Les autres guides s'appuient sur elles : lisez-la une fois, puis revenez-y lorsqu'un comportement vous surprend.

## Les closures sont traduites, jamais exécutées

Une requête est construite à partir de closures, comme `fn(User $u) => $u->age >= $min`. Eyrie ne les appelle jamais. Il lit le fichier source de chaque closure, analyse son code, et traduit l'expression en SQL :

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

L'entité `User` et l'enum `UserStatus` sont définies dans [Démarrage](../getting-started.md#mapper-une-entité).

- Les parties de l'expression qui lisent l'entité (`$u->age`) deviennent du SQL.
- Celles qui ne la lisent pas (`$min`, `$this->limit`, `new \DateTimeImmutable('-30 days')`, une constante) sont calculées en PHP à l'exécution de la requête, et envoyées comme paramètres. Une valeur n'est jamais écrite dans le SQL : le SQL traduit ne change donc pas d'un appel à l'autre.
- Une expression qui n'a pas d'équivalent SQL, comme un appel à une méthode de l'entité, lève une `Eyrie\Exception\UntranslatableExpression`, avec l'expression, son fichier et sa ligne. Rien n'est évalué en mémoire à la place : une requête s'exécute dans la base de données, ou échoue.

Les [Règles de traduction](translation.md) listent les opérateurs et les fonctions qu'une closure peut utiliser.

### Quand la traduction a lieu

Construire une requête (`where()`, `orderBy()`, `select()`...) ne fait que stocker les closures. Elles sont traduites :

- à la première exécution de la requête, ou lorsque `toSql()` est appelée sur elle ;
- à l'avance, par `Database::warm()`, que le bundle Symfony exécute lors de `cache:warmup` et le service provider Laravel lors de `php artisan optimize` (voir [Cache et runtimes](runtimes.md#préchauffer-le-cache)) ;
- sans exécuter l'application, par la [règle PHPStan](code-tools.md#phpstan) et par la commande `eyrie:lint` du bundle Symfony.

Exécutez l'une des deux dernières en CI : une closure non traduisible est alors détectée avant la production.

## Le cache

Traduire une closure implique d'analyser son fichier source : quelques millisecondes. Eyrie le fait une fois par closure, puis conserve le résultat :

- en mémoire, pendant toute la vie du processus (le mode worker le réutilise pour chaque requête HTTP) ;
- sous la forme d'un fichier PHP par closure dans le répertoire de cache donné à `Database`, lu via opcache par chaque processus php-fpm.

Une closure est identifiée par sa place dans le code source : son fichier et ses lignes. PHP ne donne que la ligne d'une closure : deux requêtes sur la même ligne ne peuvent donc pas toujours être distinguées. Placez-les sur des lignes séparées, ou laissez [PHP-CS-Fixer ou Rector](code-tools.md) le faire ([limites](translation.md#erreurs)).

Avec `autoReload: true` (par défaut), Eyrie vérifie la date de modification du fichier source, et traduit de nouveau une closure lorsque son fichier a changé. En production, définissez `autoReload: false`, videz le répertoire de cache à chaque déploiement, puis préchauffez-le. Le guide [Cache et runtimes](runtimes.md) donne les détails pour chaque runtime.

## Les requêtes ne s'exécutent que sur une méthode terminale

Chaque opérateur retourne une nouvelle `Query` et laisse l'originale inchangée : une requête peut être stockée, transmise et étendue sans effet de bord.

```php
$active = $db->from(User::class)->where(fn(User $u) => $u->status === UserStatus::Active);
$adults = $active->where(fn(User $u) => $u->age >= 18);   // $active est inchangée
```

Rien n'est envoyé à la base de données tant qu'une méthode terminale n'est pas appelée :

| Méthode terminale | Exécute |
|---|---|
| `toList()`, `first()` | un `SELECT` des lignes, ou de la première (`null` s'il n'y en a aucune) |
| `foreach ($query as $row)` | un `SELECT` lu par lots de 1 000 lignes |
| `count()`, `any()` | un `SELECT COUNT(*)`, ou un `SELECT EXISTS (...)` |
| `sum()`, `average()`, `min()`, `max()` | un agrégat |
| `page()` | une page de lignes, avec les curseurs des pages suivante et précédente |
| `delete()`, `update()`, `softDelete()` | un seul `DELETE` ou `UPDATE` ensembliste, sans charger les lignes |
| `groupBy(...)->toList()`, `->first()`, `->count()` | une requête `GROUP BY` |

`toSql()` traduit la requête et retourne son SQL et ses paramètres, sans l'exécuter. Chaque méthode terminale exécute de nouveau la requête : les résultats ne sont pas mis en cache. La [référence de l'API](../api/query.md) décrit chaque méthode.

## Les écritures sont explicites

Eyrie n'a pas d'unit of work : charger une entité ne la suit pas, et il n'y a pas de `flush()`. Chaque méthode d'écriture exécute ses instructions au moment où elle est appelée, et seulement pour les entités qu'elle reçoit :

```php
$user->nickname = 'ada';
$db->update($user);            // UPDATE "users" SET ... WHERE "id" = ?
```

- `insert()`, `update()`, `delete()`, `softDelete()` et `restore()` prennent une ou plusieurs entités. Avec plusieurs, leurs instructions s'exécutent dans une seule transaction : toutes les entités sont écrites, ou aucune. `upsert()` s'exécute toujours dans une transaction.
- `transaction()` regroupe vos propres appels : validée quand la closure retourne, annulée quand elle lève une exception. Sur MySQL et MariaDB, un deadlock lève une `Eyrie\Exception\TransactionCancelledException` : exécutez de nouveau toute la closure.
- Le suivi des modifications est optionnel : `$db->track($user)` prend un snapshot, et `save()` sur le `Tracker` retourné n'écrit que les colonnes modifiées depuis, dans une seule transaction.

Le guide [Écrire des données](writes.md) couvre chaque écriture.

## Les relations sont chargées explicitement

Eyrie ne charge jamais une relation de lui-même : il n'y a pas de lazy loading, aucune requête cachée ne s'exécute donc pour chaque entité (le problème « N+1 »). Une requête charge les relations nommées par `include()` :

```php
// Order a une relation many-to-one $user, mappée comme dans le guide Relations
$orders = $db->from(Order::class)->include(fn(Order $o) => $o->user)->toList();
```

Une relation qui n'a pas été chargée reste non initialisée, et la lire lève une `Error` de PHP (« must not be accessed before initialization »). La solution consiste à ajouter la relation à `include()`. Voir [Charger les relations](relations.md#charger-les-relations).

## Les copies de la base de données

Certaines méthodes de `Database` retournent une copie, et laissent l'original inchangé :

- `filtered(...$filters)` ajoute les conditions d'objets `Eyrie\Filter` à chaque requête de la copie ([Filtres pour toutes les requêtes](queries.md#filtres-pour-toutes-les-requêtes)) ;
- `forTenant($tenant)` ne lit et n'écrit que les lignes d'un tenant, et `allTenants()` les lignes de tous les tenants ([Soft delete et tenants](soft-delete-and-tenants.md)).

Une copie partage la connexion, le cache et l'état de la transaction avec l'original : une écriture faite via la copie, à l'intérieur de `$db->transaction()`, fait partie de cette transaction.

## La connexion

`Database` reçoit soit un objet `\PDO`, soit une closure qui en retourne un :

- Un objet `\PDO` est utilisé tel quel, et n'est jamais remplacé.
- Une closure est appelée par la première instruction : créer l'objet `Database` n'a donc pas besoin de la base de données. Dans un worker de longue durée, Eyrie vérifie la connexion avant une instruction qui suit une seconde d'inactivité ou une erreur, et appelle de nouveau la closure lorsque la connexion a été perdue. Une instruction n'est jamais exécutée deux fois, et une transaction ne continue jamais sur une autre connexion : l'instruction qui a perdu sa connexion lève sa `\PDOException`.

Avec une closure, donnez l'argument `driver` lorsque la base de données n'est pas PostgreSQL, car la connexion n'est pas encore ouverte pour le déterminer. Les erreurs de la base de données sont levées sous forme de `\PDOException` ; les erreurs d'Eyrie implémentent `Eyrie\Exception\EyrieException` ([Erreurs et dépannage](errors.md)).
