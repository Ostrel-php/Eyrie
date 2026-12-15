---
title: Relações
description: Mapeie relações entre entidades, navegue por elas nas consultas e carregue-as.
source_blob: 34fbd74b643c
---

O Eyrie mapeia relações many-to-one e one-to-many. As consultas navegam por elas com PHP simples, e `include()` as carrega.

## Mapeando relações

```php
use Eyrie\Mapping\Entity;
use Eyrie\Mapping\OneToMany;

#[Entity(table: 'orders')]
final class Order
{
    public int $id;
    public int $amount;
    public User $user;
}

#[Entity(table: 'users')]
final class User
{
    public int $id;
    public string $email;
    public ?Country $country;

    /** @var list<Order> */
    #[OneToMany(Order::class, mappedBy: 'user')]
    public array $orders;
}
```

- **Many-to-one:** uma propriedade tipada com uma entidade. Sua coluna é o nome da propriedade em snake case seguido de `_id`: `user_id`, `country_id`. `#[ManyToOne(column: 'owner_id')]` define outra coluna. Um tipo nullable, como `?Country`, mapeia uma coluna nullable.
- **One-to-many:** uma propriedade `array` com `#[OneToMany]`, que indica a entidade da coleção e a propriedade many-to-one dela que aponta de volta.
- **Chave primária:** a propriedade `id`, ou a propriedade marcada com `#[Id]`.

## Navegando nas consultas

Uma closure segue uma relação many-to-one com `->` ou `?->`. O Eyrie adiciona um `LEFT JOIN` para cada relação do caminho:

```php
$db->from(Order::class)->where(fn(Order $o) => $o->user->country?->code === 'GB');
```

Várias closures que navegam pela mesma relação compartilham um único join. `$u->country === null` compara a coluna `country_id`.

Uma coleção é lida com as funções de array do PHP:

| PHP | Significado | SQL |
|---|---|---|
| `array_any($u->orders, fn(Order $o) => $o->amount > 100)` | Pelo menos um pedido corresponde | `EXISTS (...)` |
| `array_all($u->orders, fn(Order $o) => $o->amount < 100)` | Todos os pedidos correspondem, ou não há nenhum | `NOT EXISTS (...)` |
| `count($u->orders)` | Número de pedidos | `(SELECT COUNT(*) ...)` |

A closure passada para `array_any()` e `array_all()` pode ler as entidades ao seu redor:

```php
$db->from(User::class)->where(fn(User $u) => array_any($u->orders, fn(Order $o) => $o->amount > $u->age));
```

As relações também podem ser usadas em `orderBy()` e `select()`:

```php
$db->from(User::class)->select(fn(User $u) => ['email' => $u->email, 'orders' => count($u->orders)]);
```

## Carregando relações

O Eyrie nunca carrega uma relação por conta própria. Uma relação que não foi carregada permanece não inicializada, e lê-la lança um `Error`: uma consulta oculta por entidade (o problema "N+1") não pode acontecer.

`include()` carrega as relações junto com as entidades:

```php
// One query: the user and the country are joined
$orders = $db->from(Order::class)->include(fn(Order $o) => $o->user->country)->toList();

// Two queries: the users, then all their orders at once
$users = $db->from(User::class)->include(fn(User $u) => $u->orders)->toList();

// Several relations
$users = $db->from(User::class)->include(fn(User $u) => [$u->orders, $u->country])->toList();
```

Uma coleção é carregada por uma segunda consulta, `WHERE user_id = ANY(...)`, ordenada pela chave primária, qualquer que seja o número de usuários. Uma relação many-to-one ausente é `null`.

`include()` é ignorado por `select()`, que lê apenas as colunas de que precisa.

## Limitações atuais

- As relações many-to-many e one-to-one, assim como as chaves compostas, ainda não são suportadas.
- `include()` ainda não consegue passar por uma coleção, como o produto de cada pedido de um usuário.
- Uma entidade relacionada compartilhada por várias linhas é um objeto diferente em cada linha.
