---
title: Relações
description: Mapeie relações entre entidades, navegue por elas nas consultas e carregue-as.
source_blob: 610149b2cd9c
---

O Eyrie mapeia relações many-to-one, one-to-many, one-to-one e many-to-many. As consultas navegam por elas com PHP puro, e `include()` as carrega.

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

Os outros dois tipos de relações:

```php
#[Entity(table: 'users')]
final class User
{
    // ...

    #[OneToOne(mappedBy: 'user')]
    public ?Profile $profile;

    /** @var list<Tag> */
    #[ManyToMany(Tag::class, table: 'user_tags')]
    public array $tags;
}
```

- **One-to-one:** a entidade que contém a chave estrangeira a mapeia como uma relação many-to-one, aqui `public User $user;` em `Profile`. A outra tem uma propriedade nullable com `#[OneToOne]`, que indica essa propriedade.
- **Many-to-many:** uma propriedade `array` com `#[ManyToMany]`, que indica a entidade da coleção e a tabela de ligação. As colunas dessa tabela são os nomes das classes em snake case seguidos de `_id`: `user_id`, `tag_id`. `column:` e `targetColumn:` definem outras. Uma tabela de ligação que contém mais do que as duas chaves é mapeada como uma entidade.

## Navegando nas consultas

Uma closure segue uma relação para uma única entidade com `->` ou `?->`. O Eyrie adiciona um `LEFT JOIN` para cada relação do caminho:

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

Para passar por uma coleção, informe uma segunda closure: ela parte das entidades alcançadas pela primeira, e assim por diante.

```php
// Three queries: the tags, their users, and the orders of these users
$tags = $db->from(Tag::class)->include(fn(Tag $t) => $t->users, fn(User $u) => $u->orders)->toList();
```

Cada coleção exige uma consulta a mais, qualquer que seja o número de entidades. Para carregar várias relações a partir da mesma coleção, retorne um array ou chame `include()` várias vezes: a coleção é carregada uma única vez.

## Limitações atuais

- As chaves compostas e as condições sobre as entidades de uma coleção incluída ainda não são suportadas.
- Uma entidade relacionada compartilhada por várias linhas, ou por várias coleções, é um objeto diferente em cada uma delas.
