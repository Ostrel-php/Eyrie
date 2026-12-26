---
title: Relações
description: Mapeie relações entre entidades, navegue por elas nas consultas e carregue-as.
source_blob: f653966c217a
---

O Eyrie mapeia relações many-to-one, one-to-many, one-to-one e many-to-many. As consultas navegam por elas com PHP simples, e `include()` as carrega.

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

`Country` é outra entidade, com um `id` e um `code`.

- **Many-to-one:** uma propriedade tipada com uma entidade. Sua coluna é o nome da propriedade em snake case seguido de `_id`: `user_id`, `country_id`. `#[ForeignKey('owner_id')]` define outra coluna. Um tipo nullable, como `?Country`, mapeia uma coluna nullable.
- **One-to-many:** uma propriedade `array` com `#[ReferencedBy]`, que nomeia a entidade da coleção e sua propriedade many-to-one que aponta de volta.
- **Chave primária:** a propriedade `id`, ou a propriedade marcada com `#[PrimaryKey]`. Uma entidade sem nenhuma das duas lança uma `Eyrie\Exception\MappingException` (`User has no primary key: add an $id property or mark one with #[PrimaryKey]`).

O mapeamento de uma classe é lido e verificado na primeira vez que o Eyrie o usa, em uma consulta ou em uma gravação: uma relação incorreta lança uma `Eyrie\Exception\MappingException` nesse momento. A [regra do PHPStan](code-tools.md#phpstan) e o `eyrie:lint` a apontam antes, onde uma consulta usa a entidade. Os atributos são descritos na [referência do mapeamento](../api/mapping.md).

Os dois outros tipos de relações:

```php
use Eyrie\Mapping\Entity;
use Eyrie\Mapping\LinkedBy;
use Eyrie\Mapping\ReferencedBy;

#[Entity(table: 'profiles')]
final class Profile
{
    public int $id;
    public User $user;
}

#[Entity(table: 'tags')]
final class Tag
{
    public int $id;
    public string $name;

    /** @var list<User> */
    #[LinkedBy(User::class, table: 'user_tags')]
    public array $users;
}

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

- **One-to-one:** a entidade que contém a chave estrangeira a mapeia como uma relação many-to-one, aqui `public User $user;` em `Profile`. A outra tem uma propriedade nullable com `#[ReferencedBy]`, que nomeia essa propriedade. A migração gerada torna único o índice da chave estrangeira, para que um usuário tenha um único perfil: veja [Migrações](migrations.md#descrevendo-as-tabelas).
- **Many-to-many:** uma propriedade `array` com `#[LinkedBy]`, que nomeia a entidade da coleção e a tabela de ligação. As colunas dessa tabela são os nomes das classes em snake case seguidos de `_id`: `user_id`, `tag_id`. `column:` e `targetColumn:` definem outras. Uma tabela de ligação que contém mais do que as duas chaves é mapeada como uma entidade. A mesma tabela pode ser mapeada dos dois lados, como `$users` em `Tag` acima.

Uma única chave estrangeira basta para navegar por uma relação nas duas direções: a propriedade tipada de um lado, `#[ReferencedBy]` do outro. Duas entidades também podem conter uma chave estrangeira uma para a outra, com uma propriedade tipada em cada uma: são duas relações independentes, que nada mantém consistentes, e uma delas deve ser nullable para inserir a primeira linha.

### Chaves primárias compostas

`#[PrimaryKey]` em várias propriedades forma uma chave composta. Uma propriedade tipada com uma entidade pode ser uma delas, ou a única, o que convém a uma tabela de ligação com mais colunas:

```php
use Eyrie\Mapping\Entity;
use Eyrie\Mapping\PrimaryKey;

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

As relações da chave são carregadas como [referências](writes.md#referenciando-uma-entidade-sem-carregá-la): a chave delas é conhecida, e `include()` carrega o resto.

Uma relação para uma entidade desse tipo tem uma coluna para cada parte da chave dela:

```php
use Eyrie\Mapping\Entity;
use Eyrie\Mapping\ForeignKey;

#[Entity(table: 'shipments')]
final class Shipment
{
    public private(set) int $id;
    public OrderLine $line;           // line_order_id, line_product_id

    #[ForeignKey(['order' => 'old_order_id', 'product' => 'old_product_id'])]
    public ?OrderLine $replacement;
}
```

`#[ForeignKey]` fornece outros nomes, por propriedade da chave. Duas relações podem compartilhar uma coluna, como um `tenant_id` que começa todas as chaves: ela é escrita uma única vez, e dois valores diferentes são recusados. Uma chave armazenada em um tipo especial, como `uuid`, o declara com `#[Column(type: 'uuid')]`.

## Navegando nas consultas

Uma closure segue uma relação para uma entidade com `->` ou `?->`. O Eyrie adiciona um `LEFT JOIN` para cada relação do caminho:

```php
$db->from(Order::class)->where(fn(Order $o) => $o->user->country?->code === 'GB');
```

Várias closures que navegam pela mesma relação compartilham um único join. `$u->country === null` compara a coluna `country_id`.

`->` e `?->` geram o mesmo `LEFT JOIN`. Quando a linha relacionada não existe, suas propriedades são `NULL` em SQL, como `?->` dá `null` em PHP. Escreva `?->` em uma relação nullable, como `$u->country?->code`, para que a closure mantenha seu significado em PHP e a análise estática a aceite. As regras de `null` estão em [Regras de tradução](translation.md#valores-nulos).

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

Uma relação é comparada com uma entidade, ou uma referência, pela chave primária:

```php
$db->from(Order::class)->where(fn(Order $o) => $o->user === $user);
$db->from(Order::class)->where(fn(Order $o) => in_array($o->user, $users, true));
```

## Carregando relações

O Eyrie nunca carrega uma relação por conta própria. Uma relação que não é carregada permanece não inicializada, mesmo quando tem um valor padrão ou é nullable. Lê-la lança um `Error` do PHP, `Typed property User::$country must not be accessed before initialization`: uma consulta oculta por entidade (o problema "N+1") não pode acontecer.

`include()` carrega as relações junto com as entidades:

```php
// One query: the user and the country are joined
$orders = $db->from(Order::class)->include(fn(Order $o) => $o->user->country)->toList();

// Two queries: the users, then all their orders at once
$users = $db->from(User::class)->include(fn(User $u) => $u->orders)->toList();

// Several relations
$users = $db->from(User::class)->include(fn(User $u) => [$u->orders, $u->country])->toList();
```

Uma coleção é carregada por uma segunda consulta, `WHERE user_id = ANY(?)` no PostgreSQL e `WHERE user_id IN (...)` nos outros bancos de dados, qualquer que seja o número de usuários. Ela é ordenada pela chave primária, a menos que tenha uma [ordem](#coleções-ordenadas-e-indexadas). Uma relação many-to-one ausente é `null`.

`include()` é ignorado por `select()`, que lê apenas as colunas de que precisa.

Para percorrer uma coleção, passe uma segunda closure: ela parte das entidades alcançadas pela primeira, e assim por diante.

```php
// Three queries: the tags, their users, and the orders of these users
$tags = $db->from(Tag::class)->include(fn(Tag $t) => $t->users, fn(User $u) => $u->orders)->toList();
```

Cada coleção exige uma consulta a mais, qualquer que seja o número de entidades. Para carregar várias relações a partir da mesma coleção, retorne um array, ou chame `include()` várias vezes: a coleção é carregada uma única vez.

Para carregar uma parte de uma coleção, filtre-a com `array_filter()`. A condição pode usar as relações das suas entidades, mas não o dono da coleção:

```php
$users = $db->from(User::class)->include(fn(User $u) => array_filter($u->orders, fn(Order $o) => $o->amount > 100))->toList();
```

## Coleções ordenadas e indexadas

`orderBy:` dá a ordem de uma coleção, e `indexBy:` as suas chaves, em `#[ReferencedBy]` e `#[LinkedBy]`:

```php
use Eyrie\Mapping\Entity;
use Eyrie\Mapping\LinkedBy;
use Eyrie\Mapping\ReferencedBy;

#[Entity(table: 'products')]
final class Product
{
    public int $id;

    /** @var list<Picture> */
    #[ReferencedBy(Picture::class, 'product', orderBy: ['position' => \SortDirection::Ascending])]
    public array $pictures;

    /** @var array<string, Translation> por locale */
    #[ReferencedBy(Translation::class, 'product', indexBy: 'locale')]
    public array $translations;

    /** @var array<string, Category> por nome */
    #[LinkedBy(Category::class, table: 'product_categories', orderBy: ['name' => \SortDirection::Ascending], indexBy: 'name')]
    public array $categories;
}

$product = $db->from(Product::class)->include(fn(Product $p) => [$p->pictures, $p->translations])->first();
$product->translations['fr']->title;
```

- **`orderBy`:** propriedades da entidade da coleção, cada uma com um `\SortDirection`, o enum do PHP 8.6 (disponível no PHP 8.4 e 8.5 por meio de `symfony/polyfill-php86`). Uma propriedade de um objeto de valor é indicada pelo seu caminho, como `'price.amount'`. A chave primária vem em seguida, para que dois carregamentos deem a mesma ordem. Os valores `null` vêm por último em ordem crescente, como em [`orderBy()`](queries.md#ordenação).
- **`indexBy`:** uma propriedade da entidade da coleção, ou o caminho de uma em um objeto de valor: um `int`, uma `string` ou um enum com valor, que não pode ser nula. Os seus valores são as chaves do array; para um enum, a chave é o seu valor. Duas entidades de uma coleção com a mesma chave lançam uma `Eyrie\Exception\LogicException`: adicione um `#[Unique]` sobre a propriedade e a chave estrangeira, para que o banco de dados as recuse antes.

Os dois se aplicam às coleções carregadas por `include()`, também com `array_filter()`. Uma propriedade desconhecida, uma relação, ou uma chave que pode ser nula lança uma `Eyrie\Exception\MappingException` quando uma consulta inclui a coleção, e é apontada antes pela [regra do PHPStan, `eyrie:lint`](code-tools.md#phpstan) e `eyrie:schema:check`. Em uma consulta, `array_any()`, `array_all()` e `count()` leem uma coleção indexada como qualquer outra.

## Limitações atuais

- Uma relação many-to-many não pode ligar uma entidade cuja chave primária é composta, ou é ela própria uma relação: mapeie a tabela de ligação dela com uma entidade.
- Uma entidade relacionada compartilhada por várias linhas, ou por várias coleções, é um objeto diferente em cada uma delas.
