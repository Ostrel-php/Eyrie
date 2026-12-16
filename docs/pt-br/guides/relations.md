---
title: Relações
description: Mapeie relações entre entidades, navegue por elas nas consultas e carregue-as.
source_blob: 7f1312b324c9
---

O Eyrie mapeia relações many-to-one, one-to-many, one-to-one e many-to-many. As consultas navegam por elas com PHP puro, e `include()` as carrega.

## Mapeando relações

```php
use Eyrie\Mapping\Entity;
use Eyrie\Mapping\ReferencedBy;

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
    #[ReferencedBy(Order::class, 'user')]
    public array $orders;
}
```

- **Many-to-one:** uma propriedade tipada com uma entidade. Sua coluna é o nome da propriedade em snake case seguido de `_id`: `user_id`, `country_id`. `#[ForeignKey('owner_id')]` define outra coluna. Um tipo nullable, como `?Country`, mapeia uma coluna nullable.
- **One-to-many:** uma propriedade `array` com `#[ReferencedBy]`, que indica a entidade da coleção e a propriedade many-to-one dela que aponta de volta.
- **Chave primária:** a propriedade `id`, ou a propriedade marcada com `#[PrimaryKey]`.

Os outros dois tipos de relações:

```php
#[Entity(table: 'users')]
final class User
{
    // ...

    #[ReferencedBy(Profile::class, 'user')]
    public ?Profile $profile;

    /** @var list<Tag> */
    #[LinkedBy(Tag::class, table: 'user_tags')]
    public array $tags;
}
```

- **One-to-one:** a entidade que contém a chave estrangeira a mapeia como uma relação many-to-one, aqui `public User $user;` em `Profile`. A outra tem uma propriedade nullable com `#[ReferencedBy]`, que indica essa propriedade.
- **Many-to-many:** uma propriedade `array` com `#[LinkedBy]`, que indica a entidade da coleção e a tabela de ligação. As colunas dessa tabela são os nomes das classes em snake case seguidos de `_id`: `user_id`, `tag_id`. `column:` e `targetColumn:` definem outras. Uma tabela de ligação que contém mais do que as duas chaves é mapeada como uma entidade.

Uma única chave estrangeira basta para navegar por uma relação nos dois sentidos: a propriedade tipada de um lado, `#[ReferencedBy]` do outro. Duas entidades também podem ter, cada uma, uma chave estrangeira para a outra, com uma propriedade tipada em cada: são então duas relações independentes, cuja coerência nada garante, e uma delas deve ser nullable para inserir a primeira linha.

### Chaves primárias compostas

`#[PrimaryKey]` em várias propriedades forma uma chave composta. Uma propriedade tipada com uma entidade pode ser uma delas, ou a única, o que serve para uma tabela de ligação com mais colunas:

```php
#[Entity(table: 'order_lines')]
final class OrderLine
{
    public function __construct(
        #[PrimaryKey]
        public private(set) Order $order,
        #[PrimaryKey]
        public private(set) Product $product,
        public int $quantity,
    ) {
    }
}

$line = $db->from(OrderLine::class)->first();
echo $line->product->id;   // known without include()
$db->delete($db->reference(OrderLine::class, ['order' => 42, 'product' => 7]));
```

As relações da chave são carregadas como [referências](writes.md): a própria chave delas é conhecida, e `include()` carrega o restante.

Uma relação para uma entidade assim tem uma coluna para cada uma das de sua chave:

```php
#[Entity(table: 'shipments')]
final class Shipment
{
    public private(set) int $id;
    public OrderLine $line;           // line_order_id, line_product_id

    #[ForeignKey(['order' => 'old_order_id', 'product' => 'old_product_id'])]
    public ?OrderLine $replacement;
}
```

`#[ForeignKey]` dá outros nomes, por propriedade da chave. Duas relações podem compartilhar uma coluna, como um `tenant_id` que começa cada chave: ela é escrita uma vez, e dois valores diferentes são recusados. Uma chave armazenada em um tipo especial, como `uuid`, o declara com `#[Column(type: 'uuid')]`.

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

Uma relação é comparada com uma entidade, ou com uma referência, pela chave primária:

```php
$db->from(Order::class)->where(fn(Order $o) => $o->user === $user);
$db->from(Order::class)->where(fn(Order $o) => in_array($o->user, $users, true));
```

## Carregando relações

O Eyrie nunca carrega uma relação por conta própria. Uma relação que não foi carregada permanece não inicializada, mesmo com um valor padrão, e lê-la lança um `Error`: uma consulta oculta por entidade (o problema "N+1") não pode acontecer.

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

Para carregar uma parte de uma coleção, filtre-a com `array_filter()`. A condição pode usar as relações das suas entidades, mas não o dono da coleção:

```php
$users = $db->from(User::class)->include(fn(User $u) => array_filter($u->orders, fn(Order $o) => $o->amount > 100))->toList();
```

## Limitações atuais

- Uma relação many-to-many não pode ligar uma entidade cuja chave primária é composta, ou é ela mesma uma relação: declare sua tabela de ligação como uma entidade.
- Uma entidade relacionada compartilhada por várias linhas, ou por várias coleções, é um objeto diferente em cada uma delas.
