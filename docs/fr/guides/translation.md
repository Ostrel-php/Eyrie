---
title: Règles de traduction
description: Ce qu'une closure peut contenir, et comment Eyrie la traduit en SQL.
source_blob: 6f16dc52a334
---

Eyrie lit le code d'une closure et le traduit en SQL. La closure n'est jamais appelée. Cette page liste ce qu'on peut y écrire.

## Opérateurs

| PHP | SQL |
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

| PHP | SQL |
|---|---|
| `str_starts_with($u->email, $x)` | `email LIKE 'x%'` |
| `str_ends_with($u->email, $x)` | `email LIKE '%x'` |
| `str_contains($u->email, $x)` | `email LIKE '%x%'` |
| `in_array($u->id, $ids)` | `id = ANY(...)` |
| `strtolower`, `mb_strtolower` | `LOWER` |
| `strtoupper`, `mb_strtoupper` | `UPPER` |
| `strlen` | `OCTET_LENGTH` |
| `mb_strlen` | `CHAR_LENGTH` |
| `trim`, `ltrim`, `rtrim` | `BTRIM`, `LTRIM`, `RTRIM`, avec les caractères que PHP supprime |
| `mb_substr($u->email, 0, 3)` | `SUBSTRING(email FROM 1 FOR 3)` |
| `mb_strpos($u->email, '@')` | `POSITION('@' IN email) - 1`, `false` si le texte n'est pas trouvé, comme en PHP |
| `abs`, `sqrt` | `ABS`, `SQRT` |

Les caractères `%` et `_` d'une valeur `LIKE` sont échappés : `str_contains($u->email, '_')` cherche un underscore, et non n'importe quel caractère. Une liste `in_array()` vide ne correspond à aucune ligne.

Un texte qui dépend de l'entité est comparé sans `LIKE` : `str_contains($u->email, $u->firstName)` devient `POSITION(first_name IN email) > 0`.

La liste donnée à `in_array()` ne doit pas dépendre de l'entité.

`array_any()`, `array_all()` et `count()` lisent les relations de type collection, et `->` suit les relations many-to-one : voir [Relations](relations.md).

`substr()` et `strpos()` comptent des octets, alors que la base de données compte des caractères : elles sont refusées, utilisez leur version `mb_`.

## Dates

Les méthodes de `DateTimeImmutable` peuvent être appelées sur une date :

| PHP | Signification |
|---|---|
| `$o->placedAt->modify('+1 month')` | Déplace une date : des nombres avec `second`, `minute`, `hour`, `day`, `week`, `month` ou `year` |
| `$o->placedAt->diff($date)->days` | Nombre de jours entiers entre deux dates |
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

Les enums sont envoyées sous forme de leur valeur, et les dates sous forme de chaînes `Y-m-d H:i:s.uP`.

## Valeurs nulles

Eyrie conserve le comportement de PHP pour `null`, que SQL ne suit pas par défaut :

- `$u->nickname === null` devient `IS NULL`.
- `$u->nickname === $nickname` devient `IS NULL` lorsque `$nickname` vaut `null` à l'exécution.
- `$u->nickname !== 'ada'` correspond aussi aux lignes où `nickname` est `NULL`, comme en PHP.
- Une négation est l'exact opposé de sa condition : `!($u->nickname === 'ada')` et `!in_array($u->nickname, ['ada'])` correspondent aussi aux lignes `NULL`. Un `null` dans la liste de `in_array()` leur correspond également.
- Deux colonnes nullables qui valent toutes les deux `NULL` sont égales.

Une exception : `<`, `<=`, `>` et `>=` sont faux lorsqu'un des côtés est `NULL`, alors que pour PHP `null < 5` est vrai. Testez `null` explicitement lorsque ces lignes comptent : `$u->age === null || $u->age < 18`.

## L'opérateur pipe

À partir de PHP 8.5, l'opérateur pipe peut être utilisé dans une closure :

```php
fn(User $u) => ($u->email |> trim(...) |> strtolower(...)) === $email
fn(User $u) => $u->email |> (fn(string $e) => str_ends_with($e, '.org'))
```

Sur PHP 8.6, il peut aussi être suivi d'une application partielle : `$u->email |> str_starts_with(?, 'admin')`.

## Erreurs

Une closure impossible à traduire lève une `Eyrie\Exception\UntranslatableExpression` la première fois que la requête est construite, avec l'expression, son fichier et sa ligne. Comme les autres exceptions d'Eyrie, elle implémente `Eyrie\Exception\EyrieException` :

```
Expression cannot be translated to SQL: `$u->fullName()` (src/Repository/UserQueries.php:42)
```

Rien n'est évalué en mémoire à la place : une requête s'exécute en base de données ou échoue.

Limites actuelles :

- La closure a exactement un paramètre, et son corps est une expression unique (une arrow function, ou une closure avec un seul `return`).
- Deux requêtes sur une même ligne ne peuvent pas avoir des closures différentes avec le même opérateur, les mêmes paramètres et les mêmes variables : PHP ne donne que la ligne d'une closure. Placez-les sur des lignes séparées, ou laissez faire [PHP-CS-Fixer ou Rector](code-tools.md).
