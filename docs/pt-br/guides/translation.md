---
title: Regras de tradução
description: O que uma closure pode conter e como o Eyrie a traduz para SQL.
source_blob: d9dfa9cddc0b
---

O Eyrie lê o código de uma closure e o traduz para SQL. A closure nunca é chamada. Esta página lista o que pode ser escrito nela: o que se aplica à entidade deve estar nas tabelas abaixo, e qualquer outra coisa lança uma [`Eyrie\Exception\UntranslatableExpression`](#erros).

A tradução acontece quando a consulta é executada pela primeira vez (veja [Quando a consulta é executada](queries.md#quando-a-consulta-é-executada)), quando `toSql()` é chamado, ou antecipadamente por `$db->warm()` e pelos comandos que o chamam. O resultado é armazenado em cache: uma closure é traduzida uma única vez por cache. A [regra do PHPStan](code-tools.md#phpstan) e o `eyrie:lint` também traduzem as closures, para apontar os erros antes que o código seja executado.

O SQL desta página é o do PostgreSQL. O MySQL, o MariaDB e o SQLite escrevem as mesmas operações na sua própria sintaxe, com o mesmo resultado, exceto pelas diferenças listadas em [MySQL e MariaDB](mysql.md#o-que-difere-do-postgresql) e [SQLite](sqlite.md#o-que-difere-do-postgresql).

Os exemplos leem as entidades `User` e `Order` de [Escrevendo consultas](queries.md#as-entidades-desta-página), com mais duas propriedades nullable em `User`: `public ?string $nickname` e `public ?int $bonus`.

## Operadores

| PHP | SQL (PostgreSQL) |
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

Estas são as únicas funções PHP que podem ser aplicadas a um valor da entidade:

| PHP | SQL (PostgreSQL) |
|---|---|
| `str_starts_with($u->email, $x)` | `email LIKE 'x%'` |
| `str_ends_with($u->email, $x)` | `email LIKE '%x'` |
| `str_contains($u->email, $x)` | `email LIKE '%x%'` |
| `in_array($u->id, $ids)` | `id = ANY(?)`, `id IN (...)` nos outros bancos de dados |
| `strtolower`, `mb_strtolower` | `LOWER` |
| `strtoupper`, `mb_strtoupper` | `UPPER` |
| `strlen` | `OCTET_LENGTH` |
| `mb_strlen` | `CHAR_LENGTH` |
| `trim`, `ltrim`, `rtrim` | `BTRIM`, `LTRIM`, `RTRIM`, com os caracteres que o PHP remove |
| `mb_substr($u->email, 0, 3)` | `SUBSTRING(email FROM 1 FOR 3)` |
| `mb_strpos($u->email, '@')` | `POSITION('@' IN email) - 1`, `false` quando o texto não é encontrado, como no PHP |
| `abs`, `sqrt` | `ABS`, `SQRT` |

Os caracteres `%` e `_` de um valor `LIKE` são escapados: `str_contains($u->email, '_')` procura um sublinhado, e não qualquer caractere. Uma lista vazia em `in_array()` não corresponde a nenhuma linha.

Um texto que depende da entidade é comparado sem `LIKE`: `str_contains($u->email, $u->firstName)` se torna `POSITION(first_name IN email) > 0`.

A lista passada para `in_array()` não deve depender da entidade.

`array_any()`, `array_all()` e `count()` leem relações de coleção, e `->` segue relações many-to-one: veja [Relações](relations.md).

As funções da aplicação marcadas com `#[SqlFunction]` também podem ser chamadas: veja [Funções nas closures](database.md#funções-nas-closures).

### O que é recusado

Qualquer outra função, método ou construção aplicada à entidade lança uma `UntranslatableExpression`. Os casos comuns:

| Recusado | Escreva em vez disso |
|---|---|
| `isset($u->nickname)`, `empty($u->nickname)` | `$u->nickname !== null`, `$u->nickname === null \|\| $u->nickname === ''` |
| `is_null($u->nickname)` | `$u->nickname === null` |
| `substr()`, `strpos()` | `mb_substr()`, `mb_strpos()`: `substr()` e `strpos()` contam bytes, enquanto o banco de dados conta caracteres |
| `round()`, `floor()`, `ceil()` | Um `#[SqlFunction]`, ou um cálculo em PHP após a consulta |
| `match (...)` | `$c ? $a : $b` |
| `$u instanceof User` | Nada: a entidade de uma consulta é sempre da sua classe |
| `$u->fullName()`, um getter | As propriedades que ele lê, como `$u->firstName . ' ' . $u->lastName` |

A [regra do Rector](code-tools.md#rector) `TranslatableClosureRector` reescreve alguns deles automaticamente: `substr()`, `strpos()`, `isset()`, `is_null()` e um getter que retorna uma propriedade pública.

Essas restrições só se aplicam ao que depende da entidade: veja [Valores calculados em PHP](#valores-calculados-em-php).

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

Os enums são enviados como seu valor, e os objetos de valor como o valor da sua coluna. As datas são enviadas no formato do banco de dados: `Y-m-d H:i:s.uP` no PostgreSQL, um texto em UTC no [SQLite](sqlite.md#o-que-difere-do-postgresql), e um `DATETIME(6)` em UTC no [MySQL e no MariaDB](mysql.md#o-que-difere-do-postgresql).

## Valores nulos

O Eyrie mantém o comportamento do PHP para `null`, que o SQL não segue por padrão:

- `$u->nickname === null` se torna `IS NULL`.
- `$u->nickname === $nickname` se torna `IS NULL` quando `$nickname` é `null` em tempo de execução.
- `$u->nickname !== 'ada'` também corresponde às linhas em que `nickname` é `NULL`, como no PHP.
- Uma negação é o oposto exato da sua condição: `!($u->nickname === 'ada')` e `!in_array($u->nickname, ['ada'])` também correspondem às linhas `NULL`. Um `null` na lista de `in_array()` também corresponde a elas.
- Duas colunas nullable que são ambas `NULL` são iguais.

Duas exceções:

- `<`, `<=`, `>` e `>=` são falsos quando um dos lados é `NULL`, enquanto para o PHP `null < 5` é verdadeiro. Teste `null` explicitamente quando essas linhas importarem: `$u->age === null || $u->age < 18`.
- Um cálculo com `null` resulta em `null`, como no SQL, enquanto o PHP lê `null` como `0` ou uma string vazia. Com um bonus `null`, `$u->bonus + 1` é `NULL` no banco de dados e `1` no PHP, e `$u->firstName . $u->nickname` é `NULL`. Escolha o valor com `??`: `($u->bonus ?? 0) + 1`, `$u->firstName . ($u->nickname ?? '')`. Veja o [ADR 0006](../../adr/0006-null-semantics.md).

## O operador pipe

No PHP 8.5 e posteriores, o operador pipe pode ser usado em uma closure:

```php
fn(User $u) => ($u->email |> trim(...) |> strtolower(...)) === $email
fn(User $u) => $u->email |> (fn(string $e) => str_ends_with($e, '.org'))
```

No PHP 8.6, ele também pode ser seguido por uma aplicação parcial: `$u->email |> str_starts_with(?, 'admin')`.

## Erros

Uma closure que não pode ser traduzida lança uma `Eyrie\Exception\UntranslatableExpression` quando é traduzida: quando a consulta é executada pela primeira vez, ou quando `toSql()` ou `warm()` é chamado. Construir a consulta com `where()` não lança nada. A mensagem fornece a expressão, seu arquivo e sua linha. Como as outras exceções do Eyrie, ela implementa `Eyrie\Exception\EyrieException`:

```
Expression cannot be translated to SQL: `$u->fullName()` (src/Repository/UserQueries.php:42)
```

Nada é avaliado em memória no lugar: uma consulta ou é executada no banco de dados, ou falha. Para encontrar esses erros antes da produção, execute `eyrie:lint` (Symfony), `eyrie:warm` (Laravel) ou o [PHPStan](code-tools.md#phpstan) na CI. Veja também [Erros](errors.md) e a [referência das exceções](../api/exceptions.md#untranslatableexpression).

Limitações atuais:

- A closure tem exatamente um parâmetro, e seu corpo é uma única expressão (uma arrow function, ou uma closure com um único `return`).
- Duas consultas na mesma linha não podem ter closures diferentes com o mesmo operador, os mesmos parâmetros e as mesmas variáveis: o PHP informa apenas a linha de uma closure. Coloque-as em linhas separadas, ou deixe o [PHP-CS-Fixer ou o Rector](code-tools.md) fazer isso.
