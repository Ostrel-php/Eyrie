---
title: Regras de tradução
description: O que uma closure pode conter e como o Eyrie a traduz para SQL.
source_blob: 6f16dc52a334
---

O Eyrie lê o código de uma closure e o traduz para SQL. A closure nunca é chamada. Esta página lista o que pode ser escrito nela.

## Operadores

| PHP | SQL |
|---|---|
| `==`, `===` | `=` |
| `!=`, `!==` | `<>` |
| `<`, `<=`, `>`, `>=` | `<`, `<=`, `>`, `>=` |
| `&&`, `and`, `\|\|`, `or`, `!` | `AND`, `OR`, `NOT` |
| `+`, `-`, `*`, `%` | `+`, `-`, `*`, `%` |
| `/` | `CAST(... AS DOUBLE PRECISION) / ...`: `7 / 2` é `3.5`, como no PHP |
| `.` | `\|\|` |
| `$a ?? $b` | `COALESCE(a, b)` |
| `$c ? $a : $b` | `CASE WHEN c THEN a ELSE b END` |

## Funções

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
| `trim`, `ltrim`, `rtrim` | `BTRIM`, `LTRIM`, `RTRIM`, com os caracteres que o PHP remove |
| `mb_substr($u->email, 0, 3)` | `SUBSTRING(email FROM 1 FOR 3)` |
| `mb_strpos($u->email, '@')` | `POSITION('@' IN email) - 1`, `false` se o texto não for encontrado, como no PHP |
| `abs`, `sqrt` | `ABS`, `SQRT` |

Os caracteres `%` e `_` de um valor `LIKE` são escapados: `str_contains($u->email, '_')` procura um sublinhado, e não qualquer caractere. Uma lista vazia em `in_array()` não corresponde a nenhuma linha.

Um texto que depende da entidade é comparado sem `LIKE`: `str_contains($u->email, $u->firstName)` vira `POSITION(first_name IN email) > 0`.

A lista passada para `in_array()` não deve depender da entidade.

`array_any()`, `array_all()` e `count()` leem relações de coleção, e `->` segue relações many-to-one: veja [Relações](relations.md).

`substr()` e `strpos()` contam bytes, enquanto o banco de dados conta caracteres: elas são recusadas, use a versão `mb_` delas.

## Datas

Os métodos de `DateTimeImmutable` podem ser chamados em uma data:

| PHP | Significado |
|---|---|
| `$o->placedAt->modify('+1 month')` | Desloca uma data: números com `second`, `minute`, `hour`, `day`, `week`, `month` ou `year` |
| `$o->placedAt->diff($date)->days` | Número de dias completos entre duas datas |
| `$o->placedAt->format('Y-m')` | Texto de uma data. O padrão deve ser um literal |
| `$o->placedAt->setTimezone($zone)` | Muda o fuso horário das chamadas seguintes |

Eles dão o resultado do PHP, no fuso horário padrão dele, qualquer que seja o do banco de dados: um mês depois de 31 de janeiro é 3 de março. As datas das entidades também estão nesse fuso horário.

Uma coluna sem fuso horário (`TIMESTAMP`, `DATE`) deve indicar isso, com `#[Column(type: 'TIMESTAMP')]`. Em `where()`, prefira um intervalo como `$o->placedAt >= $start && $o->placedAt < $end` a um `format()`: ele pode usar um índice.

## Valores calculados em PHP

Uma parte da closure que não usa a entidade é calculada em PHP quando a consulta é executada e, depois, enviada como parâmetro. Ela pode conter qualquer coisa que o PHP permita:

```php
fn(User $u) => $u->createdAt > new \DateTimeImmutable('-30 days')
fn(User $u) => $u->status === UserStatus::Active
fn(User $u) => $u->age >= $this->minimumAge && $u->age < self::MAXIMUM_AGE
fn(User $u) => $u->age > $filter->minimumAge()
```

Os enums são enviados como seu valor, e as datas como strings `Y-m-d H:i:s.uP`.

## Valores nulos

O Eyrie mantém o comportamento do PHP para `null`, que o SQL não segue por padrão:

- `$u->nickname === null` vira `IS NULL`.
- `$u->nickname === $nickname` vira `IS NULL` quando `$nickname` é `null` em tempo de execução.
- `$u->nickname !== 'ada'` também corresponde às linhas em que `nickname` é `NULL`, como no PHP.
- Uma negação é o oposto exato da sua condição: `!($u->nickname === 'ada')` e `!in_array($u->nickname, ['ada'])` também incluem as linhas `NULL`. Um `null` na lista de `in_array()` também as inclui.
- Duas colunas anuláveis são iguais quando ambas valem `NULL`.

Uma exceção: `<`, `<=`, `>` e `>=` são falsos quando um dos lados é `NULL`, enquanto para o PHP `null < 5` é verdadeiro. Teste `null` explicitamente quando essas linhas importarem: `$u->age === null || $u->age < 18`.

## O operador pipe

No PHP 8.5 e posteriores, o operador pipe pode ser usado em uma closure:

```php
fn(User $u) => ($u->email |> trim(...) |> strtolower(...)) === $email
fn(User $u) => $u->email |> (fn(string $e) => str_ends_with($e, '.org'))
```

No PHP 8.6, ele também pode ser seguido por uma aplicação parcial: `$u->email |> str_starts_with(?, 'admin')`.

## Erros

Uma closure que não pode ser traduzida lança uma `Eyrie\Exception\UntranslatableExpression` na primeira vez em que a consulta é construída, com a expressão, seu arquivo e sua linha. Como as outras exceções do Eyrie, ela implementa `Eyrie\Exception\EyrieException`:

```
Expression cannot be translated to SQL: `$u->fullName()` (src/Repository/UserQueries.php:42)
```

Nada é avaliado em memória no lugar: uma consulta ou é executada no banco de dados, ou falha.

Limitações atuais:

- A closure tem exatamente um parâmetro, e seu corpo é uma única expressão (uma arrow function, ou uma closure com um único `return`).
- Duas consultas na mesma linha não podem ter closures diferentes com o mesmo operador, os mesmos parâmetros e as mesmas variáveis: o PHP informa apenas a linha de uma closure. Coloque-as em linhas separadas, ou deixe isso para o [PHP-CS-Fixer ou o Rector](code-tools.md).
