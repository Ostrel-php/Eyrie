---
title: Règles de traduction
description: Ce qu'une closure peut contenir, et comment Eyrie la traduit en SQL.
source_blob: d9dfa9cddc0b
---

Eyrie lit le code d'une closure et le traduit en SQL. La closure n'est jamais appelée. Cette page liste ce qui peut y être écrit : ce qui s'applique à l'entité doit figurer dans les tableaux ci-dessous, et tout le reste lève une [`Eyrie\Exception\UntranslatableExpression`](#erreurs).

La traduction a lieu à la première exécution de la requête (voir [Quand la requête s'exécute](queries.md#quand-la-requête-sexécute)), à l'appel de `toSql()`, ou à l'avance par `$db->warm()` et les commandes qui l'appellent. Le résultat est mis en cache : une closure est traduite une seule fois par cache. La [règle PHPStan](code-tools.md#phpstan) et `eyrie:lint` traduisent aussi les closures, pour signaler les erreurs avant l'exécution du code.

Le SQL de cette page est celui de PostgreSQL. MySQL, MariaDB et SQLite écrivent les mêmes opérations dans leur propre syntaxe, avec le même résultat, sauf pour les différences listées dans [MySQL et MariaDB](mysql.md#ce-qui-diffère-de-postgresql) et [SQLite](sqlite.md#ce-qui-diffère-de-postgresql).

Les exemples lisent les entités `User` et `Order` d'[Écrire des requêtes](queries.md#les-entités-de-cette-page), avec deux propriétés nullables de plus sur `User` : `public ?string $nickname` et `public ?int $bonus`.

## Opérateurs

| PHP | SQL (PostgreSQL) |
|---|---|
| `==`, `===` | `=` |
| `!=`, `!==` | `<>` |
| `<`, `<=`, `>`, `>=` | `<`, `<=`, `>`, `>=` |
| `&&`, `and`, `\|\|`, `or`, `!` | `AND`, `OR`, `NOT` |
| `+`, `-`, `*`, `%` | `+`, `-`, `*`, `%` |
| `/` | `CAST(... AS DOUBLE PRECISION) / ...` : `7 / 2` vaut `3.5`, comme en PHP |
| `.` | `\|\|` |
| `$a ?? $b` | `COALESCE(a, b)` |
| `$c ? $a : $b` | `CASE WHEN c THEN a ELSE b END` |

## Fonctions

Ce sont les seules fonctions PHP qui peuvent être appliquées à une valeur de l'entité :

| PHP | SQL (PostgreSQL) |
|---|---|
| `str_starts_with($u->email, $x)` | `email LIKE 'x%'` |
| `str_ends_with($u->email, $x)` | `email LIKE '%x'` |
| `str_contains($u->email, $x)` | `email LIKE '%x%'` |
| `in_array($u->id, $ids)` | `id = ANY(?)`, `id IN (...)` sur les autres bases de données |
| `strtolower`, `mb_strtolower` | `LOWER` |
| `strtoupper`, `mb_strtoupper` | `UPPER` |
| `strlen` | `OCTET_LENGTH` |
| `mb_strlen` | `CHAR_LENGTH` |
| `trim`, `ltrim`, `rtrim` | `BTRIM`, `LTRIM`, `RTRIM`, avec les caractères que PHP retire |
| `mb_substr($u->email, 0, 3)` | `SUBSTRING(email FROM 1 FOR 3)` |
| `mb_strpos($u->email, '@')` | `POSITION('@' IN email) - 1`, `false` lorsque le texte n'est pas trouvé, comme en PHP |
| `abs`, `sqrt` | `ABS`, `SQRT` |

Les caractères `%` et `_` d'une valeur de `LIKE` sont échappés : `str_contains($u->email, '_')` cherche un tiret bas, pas n'importe quel caractère. Une liste `in_array()` vide ne correspond à aucune ligne.

Un texte qui dépend de l'entité est comparé sans `LIKE` : `str_contains($u->email, $u->firstName)` devient `POSITION(first_name IN email) > 0`.

La liste donnée à `in_array()` ne doit pas dépendre de l'entité.

`array_any()`, `array_all()` et `count()` lisent les relations de collection, et `->` suit les relations many-to-one : voir [Relations](relations.md).

Les fonctions de l'application marquées avec `#[SqlFunction]` peuvent aussi être appelées : voir [Fonctions dans les closures](database.md#fonctions-dans-les-closures).

### Ce qui est refusé

Toute autre fonction, méthode ou construction appliquée à l'entité lève une `UntranslatableExpression`. Les plus courantes :

| Refusé | À écrire à la place |
|---|---|
| `isset($u->nickname)`, `empty($u->nickname)` | `$u->nickname !== null`, `$u->nickname === null \|\| $u->nickname === ''` |
| `is_null($u->nickname)` | `$u->nickname === null` |
| `substr()`, `strpos()` | `mb_substr()`, `mb_strpos()` : `substr()` et `strpos()` comptent des octets, là où la base de données compte des caractères |
| `round()`, `floor()`, `ceil()` | Une `#[SqlFunction]`, ou un calcul en PHP après la requête |
| `match (...)` | `$c ? $a : $b` |
| `$u instanceof User` | Rien : l'entité d'une requête est toujours de sa classe |
| `$u->fullName()`, un getter | Les propriétés qu'il lit, comme `$u->firstName . ' ' . $u->lastName` |

La [règle Rector](code-tools.md#rector) `TranslatableClosureRector` en réécrit certaines automatiquement : `substr()`, `strpos()`, `isset()`, `is_null()` et un getter qui retourne une propriété publique.

Ces restrictions ne s'appliquent qu'à ce qui dépend de l'entité : voir [Valeurs calculées en PHP](#valeurs-calculées-en-php).

## Dates

Les méthodes de `DateTimeImmutable` peuvent être appelées sur une date :

| PHP | Signification |
|---|---|
| `$o->placedAt->modify('+1 month')` | Déplace une date : des nombres avec `second`, `minute`, `hour`, `day`, `week`, `month` ou `year` |
| `$o->placedAt->diff($date)->days` | Nombre de jours complets entre deux dates |
| `$o->placedAt->format('Y-m')` | Texte d'une date. Le motif doit être un littéral |
| `$o->placedAt->setTimezone($zone)` | Change le fuseau horaire des appels qui suivent |

Elles donnent le résultat de PHP, dans son fuseau horaire par défaut, quel que soit celui de la base de données : un mois après le 31 janvier, c'est le 3 mars. Les dates des entités sont aussi dans ce fuseau horaire.

Une colonne sans fuseau horaire (`TIMESTAMP`, `DATE`) doit l'indiquer, avec `#[Column(type: 'TIMESTAMP')]`. Dans `where()`, préférez un intervalle comme `$o->placedAt >= $start && $o->placedAt < $end` à un `format()` : il peut utiliser un index.

## Valeurs calculées en PHP

Une partie de la closure qui n'utilise pas l'entité est calculée en PHP à l'exécution de la requête, puis envoyée comme paramètre. Elle peut contenir tout ce que PHP permet :

```php
fn(User $u) => $u->createdAt > new \DateTimeImmutable('-30 days')
fn(User $u) => $u->status === UserStatus::Active
fn(User $u) => $u->age >= $this->minimumAge && $u->age < self::MAXIMUM_AGE
fn(User $u) => $u->age > $filter->minimumAge()
```

Les enums sont envoyées sous forme de leur valeur, et les objets valeur sous forme de la valeur de leur colonne. Les dates sont envoyées dans le format de la base de données : `Y-m-d H:i:s.uP` sur PostgreSQL, un texte en UTC sur [SQLite](sqlite.md#ce-qui-diffère-de-postgresql), et un `DATETIME(6)` en UTC sur [MySQL et MariaDB](mysql.md#ce-qui-diffère-de-postgresql).

## Valeurs nulles

Eyrie conserve le comportement de PHP pour `null`, que SQL ne suit pas par défaut :

- `$u->nickname === null` devient `IS NULL`.
- `$u->nickname === $nickname` devient `IS NULL` lorsque `$nickname` vaut `null` à l'exécution.
- `$u->nickname !== 'ada'` correspond aussi aux lignes où `nickname` vaut `NULL`, comme en PHP.
- Une négation est l'exact opposé de sa condition : `!($u->nickname === 'ada')` et `!in_array($u->nickname, ['ada'])` correspondent aussi aux lignes `NULL`. Un `null` dans la liste de `in_array()` y correspond aussi.
- Deux colonnes nullables qui valent toutes deux `NULL` sont égales.

Deux exceptions :

- `<`, `<=`, `>` et `>=` sont faux lorsqu'un côté vaut `NULL`, alors que PHP considère que `null < 5` est vrai. Testez `null` explicitement lorsque ces lignes comptent : `$u->age === null || $u->age < 18`.
- Un calcul avec `null` donne `null`, comme en SQL, là où PHP lit `null` comme `0` ou une chaîne vide. Avec un bonus `null`, `$u->bonus + 1` vaut `NULL` dans la base de données et `1` en PHP, et `$u->firstName . $u->nickname` vaut `NULL`. Choisissez la valeur avec `??` : `($u->bonus ?? 0) + 1`, `$u->firstName . ($u->nickname ?? '')`. Voir l'[ADR 0006](../../adr/0006-null-semantics.md).

## L'opérateur pipe

À partir de PHP 8.5, l'opérateur pipe peut être utilisé dans une closure :

```php
fn(User $u) => ($u->email |> trim(...) |> strtolower(...)) === $email
fn(User $u) => $u->email |> (fn(string $e) => str_ends_with($e, '.org'))
```

Sur PHP 8.6, une application partielle peut aussi le suivre : `$u->email |> str_starts_with(?, 'admin')`.

## Erreurs

Une closure qui ne peut pas être traduite lève une `Eyrie\Exception\UntranslatableExpression` lorsqu'elle est traduite : à la première exécution de la requête, ou à l'appel de `toSql()` ou de `warm()`. Construire la requête avec `where()` ne lève pas d'exception. Le message donne l'expression, son fichier et sa ligne. Comme les autres exceptions d'Eyrie, elle implémente `Eyrie\Exception\EyrieException` :

```
Expression cannot be translated to SQL: `$u->fullName()` (src/Repository/UserQueries.php:42)
```

Rien n'est évalué en mémoire à la place : une requête s'exécute dans la base de données ou échoue. Pour trouver ces erreurs avant la production, exécutez `eyrie:lint` (Symfony), `eyrie:warm` (Laravel) ou [PHPStan](code-tools.md#phpstan) en CI. Voir aussi [Erreurs](errors.md) et la [référence des exceptions](../api/exceptions.md#untranslatableexpression).

Limites actuelles :

- La closure a exactement un paramètre, et son corps est une seule expression (une fonction fléchée, ou une closure avec un seul `return`).
- Deux requêtes sur la même ligne ne peuvent pas avoir des closures différentes avec le même opérateur, les mêmes paramètres et les mêmes variables : PHP n'indique que la ligne d'une closure. Placez-les sur des lignes séparées, ou laissez [PHP-CS-Fixer ou Rector](code-tools.md) le faire.
