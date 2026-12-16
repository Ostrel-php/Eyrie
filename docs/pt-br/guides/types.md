---
title: Tipos das propriedades
description: "O que uma propriedade pode conter: escalares, enums, datas, JSON e objetos de valor."
source_blob: 2aa7061be07b
---

O tipo de uma propriedade indica como ela é armazenada. Nada precisa ser registrado, e nenhum tipo é nomeado duas vezes.

| Propriedade | Coluna |
|---|---|
| `int`, `float`, `bool`, `string` | `BIGINT`, `DOUBLE PRECISION`, `BOOLEAN`, `TEXT` |
| enum com valores (backed enum) | o tipo dos seus valores |
| `\DateTimeImmutable`, `\DateTime`, e as classes que as estendem, como `CarbonImmutable` | `TIMESTAMPTZ` |
| `array` | `JSONB` |
| uma classe com `fromString()` e `__toString()`, como `Uuid` | `TEXT` |
| uma classe com `#[ValueObject]` | o tipo recebido pela sua fábrica, ou uma coluna por propriedade ([mais abaixo](#várias-colunas)) |

`#[Column(type: '...')]` escolhe outro tipo de coluna, como `uuid` para um `Uuid`. Uma propriedade de qualquer outro tipo é recusada no primeiro uso da sua entidade. Com `#[NotMapped]`, uma propriedade não tem coluna: ela não é lida nem escrita.

## JSON

Uma propriedade `array` é codificada e decodificada pelo Eyrie. Uma alteração dentro do array é vista por `track()`. O PostgreSQL não mantém a ordem das chaves de uma coluna `JSONB`: use `#[Column(type: 'json')]` quando ela importar. Um array vazio é salvo como `[]`.

Para ler uma chave em uma closure, declare uma vez o operador do PostgreSQL como uma [função](database.md):

```php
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

Para muitas linhas, adicione um índice: `#[Index(expression: "(options ->> 'color')")]`.

## Objetos de valor

Uma classe com um método estático `fromString()` e um `__toString()` não precisa de nada: é o caso das classes `Uuid` e `Ulid` do Symfony. Para outra, `#[ValueObject]` nomeia os dois sentidos da conversão:

```php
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

`from` é um método estático, `__construct`, ou um método de outra classe escrito `Class::method`. `to` é um método ou uma propriedade. Para a classe de uma biblioteca, o atributo fica na propriedade:

```php
#[ValueObject(from: 'of')]
#[Column(type: 'NUMERIC(10, 2)')]
public BigDecimal $weight;

#[ValueObject(from: '__construct', to: 'value')]
public Email $contact;

#[ValueObject(to: 'toRfc4122')]
#[Column(type: 'uuid')]
public Ulid $code;
```

Uma classe é armazenada da mesma forma em todos os lugares, de modo que um valor usado em uma closure também é convertido:

```php
$db->from(Product::class)->where(fn(Product $p) => $p->price > $limit)->toList();   // $limit is a Money
$db->from(Product::class)->where(fn(Product $p) => $p->id == $uuid)->first();
```

O banco de dados compara valores, enquanto `===` compara a identidade de dois objetos em PHP: escreva `==` quando a closure também precisar funcionar em memória.

### Várias colunas

Sem argumento, `#[ValueObject]` armazena cada propriedade da classe em sua própria coluna:

```php
#[ValueObject]
final readonly class Price
{
    public function __construct(public int $amount, public Currency $currency)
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

As consultas leem suas propriedades sem join, e comparam, selecionam ou alteram o objeto inteiro:

```php
$db->from(Order::class)->where(fn(Order $o) => $o->total->amount > 100 && $o->shipping?->city === 'Paris');
$db->from(Order::class)->where(fn(Order $o) => $o->total == $price);
$db->from(Order::class)->select(fn(Order $o) => $o->total)->toList();   // a list of Price
$db->from(Order::class)->update(fn(Order $o) => ['total' => new Price($o->total->amount * 2, $o->total->currency)]);
```

- **Nomes:** `#[Column(name: '...')]` dentro do objeto de valor muda o fim do nome da coluna. Na propriedade da entidade, muda o início, e um nome vazio o remove.
- **Null:** `?Address` é null quando as colunas de suas propriedades obrigatórias são. Pelo menos uma propriedade deve ser obrigatória.
- **Conteúdo:** um objeto de valor pode conter outros, mas nenhuma entidade: armazene o código de um país, ou mantenha a relação na entidade.
- **Comparações:** o objeto inteiro é comparado com `==` e `!=`. Para ordenar, agrupar ou agregar, nomeie uma propriedade: `orderBy(fn(Order $o) => $o->total->amount)`. Para uma lista, escreva `array_any($prices, fn(Price $p) => $o->total == $p)`.
- **Índices:** `#[Index]` na propriedade usa todas as suas colunas, e `#[Index('shipping.city')]` na classe usa uma delas.
- **Novos valores:** em `update()`, os parâmetros do construtor devem ter os nomes das propriedades.
