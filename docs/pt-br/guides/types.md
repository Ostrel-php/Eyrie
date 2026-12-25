---
title: Tipos de propriedades
description: "O que uma propriedade pode conter: escalares, enums, datas, JSON e objetos de valor."
source_blob: 680e22bfe191
---

O tipo de uma propriedade indica como ela é armazenada. Nada é registrado, e nenhum tipo é nomeado duas vezes.

| Propriedade | Coluna |
|---|---|
| `int`, `float`, `bool`, `string` | `BIGINT`, `DOUBLE PRECISION`, `BOOLEAN`, `TEXT` |
| backed enum | o tipo dos seus valores |
| `\DateTimeImmutable`, `\DateTime`, e as classes que as estendem, como `CarbonImmutable` | `TIMESTAMPTZ` |
| `array` | `JSONB` |
| uma classe com `fromString()` e `__toString()`, como `Uuid` | `TEXT` |
| uma classe com `#[ValueObject]` | o tipo passado para a sua factory, ou uma coluna para cada propriedade ([abaixo](#várias-colunas)) |

Os tipos de coluna desta tabela são os do PostgreSQL. O [MySQL e o MariaDB](mysql.md#alterando-as-tabelas) e o [SQLite](sqlite.md#alterando-as-tabelas) têm os seus próprios.

`#[Column(type: '...')]` escolhe outro tipo de coluna, como `uuid` para um `Uuid`. Uma propriedade com qualquer outro tipo lança uma `Eyrie\Exception\MappingException` quando sua entidade é usada pela primeira vez, com a classe e a propriedade na mensagem. A [regra do PHPStan e o `eyrie:lint`](code-tools.md#phpstan) a apontam antes, onde uma consulta usa a entidade. Com `#[NotMapped]`, uma propriedade não tem coluna: ela não é lida nem gravada.

```php
use Eyrie\Mapping\Column;
use Eyrie\Mapping\Entity;
use Eyrie\Mapping\NotMapped;
use Symfony\Component\Uid\Uuid;

#[Entity(table: 'articles')]
final class Article
{
    public private(set) int $id;

    #[Column(type: 'uuid')]
    public Uuid $reference;

    #[NotMapped]
    public ?string $preview = null;   // computed in PHP, never stored

    public function __construct(public string $title, public array $tags = [])
    {
    }
}
```

## JSON

Os exemplos desta seção usam uma entidade `Product` com uma propriedade `public array $options`.

Uma propriedade `array` é codificada e decodificada pelo Eyrie. Uma alteração dentro do array é vista por `track()`. O PostgreSQL não mantém a ordem das chaves de uma coluna `JSONB`: use `#[Column(type: 'json')]` quando isso importar. Um array vazio é salvo como `[]`.

Para ler uma chave em uma closure, declare uma única vez o operador do PostgreSQL como uma [função](database.md#funções-nas-closures):

```php
use Eyrie\Mapping\SqlFunction;

final class Json
{
    #[SqlFunction(expression: '{0} ->> {1}')]
    public static function text(array $json, string $key): ?string
    {
        return isset($json[$key]) ? (string) $json[$key] : null;
    }
}

$db->from(Product::class)->where(fn(Product $p) => Json::text($p->options, 'color') === 'red');
```

Para muitas linhas, adicione um índice na entidade:

```php
use Eyrie\Mapping\Index;

#[Entity(table: 'products')]
#[Index(expression: "(options ->> 'color')")]
final class Product
{
    // ...
}
```

No MySQL e no MariaDB, a expressão é escrita de outra forma: veja [O que difere do PostgreSQL](mysql.md#o-que-difere-do-postgresql).

## Objetos de valor

Uma classe com um `fromString()` estático e um `__toString()` não precisa de nada: é o caso das classes `Uuid` e `Ulid` do Symfony. Para outra, `#[ValueObject]` nomeia os dois lados da conversão:

```php
use Eyrie\Mapping\ValueObject;

#[ValueObject(from: 'fromCents', to: 'cents')]
final readonly class Money
{
    private function __construct(private int $cents)
    {
    }

    public static function fromCents(int $cents): self
    {
        return new self($cents);
    }

    public function cents(): int
    {
        return $this->cents;
    }
}
```

`from` é um método estático, `__construct`, ou um método de outra classe escrito como `Class::method`. `to` é um método ou uma propriedade. Para a classe de uma biblioteca, o atributo é definido na propriedade:

```php
use Brick\Math\BigDecimal;
use Eyrie\Mapping\Column;
use Eyrie\Mapping\ValueObject;
use Symfony\Component\Uid\Ulid;

#[ValueObject(from: 'of')]
#[Column(type: 'NUMERIC(10, 2)')]
public BigDecimal $weight;

#[ValueObject(from: '__construct', to: 'value')]
public Email $contact;

#[ValueObject(to: 'toRfc4122')]
#[Column(type: 'uuid')]
public Ulid $code;
```

Aqui `BigDecimal` vem de `brick/math`, `Ulid` de `symfony/uid`, e `Email` representa qualquer classe cujo construtor recebe o texto e cuja propriedade `value` o retorna.

Uma classe é armazenada da mesma forma em todos os lugares, para que um valor usado em uma closure também seja convertido. Aqui `Product::$price` é um `Money`, e `Product::$id` um `Uuid`:

```php
$db->from(Product::class)->where(fn(Product $p) => $p->price > $limit)->toList();   // $limit is a Money
$db->from(Product::class)->where(fn(Product $p) => $p->id == $uuid)->first();
```

O banco de dados compara valores, enquanto `===` compara a identidade de dois objetos no PHP: escreva `==` quando a closure também tiver de funcionar em memória.

### Várias colunas

Sem argumento, `#[ValueObject]` armazena cada propriedade da classe na sua própria coluna:

```php
use Eyrie\Mapping\Entity;
use Eyrie\Mapping\ValueObject;

enum Currency: string
{
    case Euro = 'EUR';
    case Dollar = 'USD';
}

#[ValueObject]
final readonly class Price
{
    public function __construct(public int $amount, public Currency $currency)
    {
    }
}

#[ValueObject]
final readonly class Address
{
    public function __construct(public string $street, public string $city)
    {
    }
}

#[Entity(table: 'orders')]
final class Order
{
    public private(set) int $id;

    public function __construct(
        public Price $total,         // total_amount, total_currency
        public Address $billing,     // billing_street, billing_city
        public ?Address $shipping,   // shipping_street, shipping_city
    ) {
    }
}
```

As consultas leem suas propriedades sem join, e comparam, selecionam ou atualizam o objeto inteiro:

```php
$db->from(Order::class)->where(fn(Order $o) => $o->total->amount > 100 && $o->shipping?->city === 'Paris');
$db->from(Order::class)->where(fn(Order $o) => $o->total == $price);
$db->from(Order::class)->select(fn(Order $o) => $o->total)->toList();   // a list of Price
$db->from(Order::class)->update(fn(Order $o) => ['total' => new Price($o->total->amount * 2, $o->total->currency)]);
```

- **Nomes:** `#[Column(name: '...')]` dentro do objeto de valor altera o final do nome da coluna. Na propriedade da entidade, ele altera o início, e um nome vazio o remove.
- **Null:** `?Address` é null quando as colunas das suas propriedades obrigatórias são. Pelo menos uma propriedade deve ser obrigatória.
- **Conteúdo:** um objeto de valor pode conter outros, e nenhuma entidade: armazene o código de um país, ou mantenha a relação na entidade.
- **Comparações:** o objeto inteiro é comparado com `==` e `!=`. Para ordenar, agrupar ou agregar, nomeie uma propriedade: `orderBy(fn(Order $o) => $o->total->amount)`. Para uma lista, escreva `array_any($prices, fn(Price $p) => $o->total == $p)`.
- **Índices:** `#[Index]` na propriedade usa todas as suas colunas, e `#[Index('shipping.city')]` na classe usa uma delas.
- **Novos valores:** em `update()`, os parâmetros do construtor devem ter os nomes das propriedades.
