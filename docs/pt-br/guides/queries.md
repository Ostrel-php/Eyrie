---
title: Escrevendo consultas
description: Filtre, ordene, pagine e projete com o Eyrie.
source_blob: 22044282ae60
---

Uma consulta começa com `$db->from(Entity::class)` e encadeia operadores. Cada operador retorna uma nova consulta: uma consulta pode ser guardada e reutilizada como base.

```php
$active = $db->from(User::class)->where(fn(User $u) => $u->status === UserStatus::Active);

$recent = $active->orderByDescending(fn(User $u) => $u->createdAt)->take(10);
$adults = $active->where(fn(User $u) => $u->age >= 18);
```

## Filtragem

`where()` recebe uma closure com um parâmetro, a entidade, que retorna uma condição. Vários `where()` são combinados com `AND`:

```php
$db->from(User::class)
    ->where(fn(User $u) => $u->age >= $min)
    ->where(fn(User $u) => str_ends_with($u->email, '@example.com'));
```

As variáveis usadas pela closure são lidas quando a consulta é executada e enviadas como parâmetros SQL: elas nunca são concatenadas ao SQL.

## Ordenação

`orderBy()` ordena em ordem crescente, `orderByDescending()` em ordem decrescente. Cada chamada adiciona uma chave de ordenação:

```php
$db->from(User::class)
    ->orderByDescending(fn(User $u) => $u->createdAt)
    ->orderBy(fn(User $u) => strtolower($u->email));
```

`orderBy()` também aceita um `SortDirection`, o enum do PHP 8.6, disponível no PHP 8.4 e 8.5 por meio do `symfony/polyfill-php86`:

```php
->orderBy(fn(User $u) => $u->age, \SortDirection::Descending)
```

## Paginação

`skip()` e `take()` são traduzidos para `OFFSET` e `LIMIT`:

```php
$page = $db->from(User::class)->orderBy(fn(User $u) => $u->id)->skip(40)->take(20)->toList();
```

## Projeções

`select()` lê apenas as colunas de que você precisa e monta o resultado diretamente, sem criar entidades.

Em uma classe, com argumentos posicionais ou nomeados:

```php
$summaries = $db->from(User::class)
    ->select(fn(User $u) => new UserSummary($u->id, label: $u->firstName . ' ' . $u->lastName))
    ->toList();
```

Em um array, ou em um único valor:

```php
$rows = $db->from(User::class)->select(fn(User $u) => ['id' => $u->id, 'email' => $u->email])->toList();
$emails = $db->from(User::class)->select(fn(User $u) => $u->email)->toList();
```

Uma propriedade selecionada como está mantém seu tipo PHP: uma data é um `DateTimeImmutable`, um enum é um case do enum. Um valor que não depende da entidade, como uma variável, é passado ao resultado sem passar pelo banco de dados.

## Executando uma consulta

| Método | Retorna |
|---|---|
| `toList()` | Todas as linhas, como entidades ou como a projeção |
| `first()` | A primeira linha, ou `null` |
| `toSql()` | O SQL e seus parâmetros, sem executar a consulta |
