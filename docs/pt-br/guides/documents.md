---
title: Documentos do MongoDB
description: "Armazenar classes como documentos do MongoDB e consultá-las com as mesmas closures das entidades: objetos incorporados, listas, referências, índices."
source_blob: 08a1f56a68ad
---

O Eyrie também armazena classes no MongoDB: os objetos incorporados e as listas ficam em um único documento e são consultados com as closures que você já conhece das entidades.

:::caution[Experimental]
O mapper de documentos surgiu no Eyrie 1.3. A API dele pode mudar em uma versão minor, ao contrário do restante do Eyrie. O changelog lista cada mudança.
:::

Ele precisa do MongoDB 8.0 ou posterior e da [extensão `mongodb`][extension] do PHP. A biblioteca `mongodb/mongodb` não é necessária.

## Conectar

```php
use Eyrie\Document\DocumentStore;
use MongoDB\Driver\Manager;

$store = new DocumentStore(
    new Manager('mongodb://localhost:27017/?replicaSet=rs0'),
    database: 'shop',
    cacheDir: __DIR__.'/var/eyrie',
);
```

- Um `DocumentStore` é para os documentos o que um `Database` é para as entidades. Uma aplicação pode ter os dois, com o mesmo `cacheDir`.
- Em produção, passe `autoReload: false`, como para um [`Database`](configuration.md#o-objeto-database).
- Uma aplicação que usa `mongodb/mongodb` fornece a conexão dela: `$client->getManager()`.
- **As transações precisam de um replica set,** mesmo de um único servidor (`mongod --replSet rs0`): o MongoDB só as oferece ali. Escrever vários documentos em uma chamada usa uma. O MongoDB Atlas sempre tem um replica set.

Em um framework, o store é um serviço: veja [Symfony](symfony.md#documentos-do-mongodb) e [Laravel](laravel.md#documentos-do-mongodb).

## Descrever os documentos

Os exemplos desta página usam estas classes:

```php
use Eyrie\Document\Mapping\Document;
use Eyrie\Document\Mapping\ListOf;
use Eyrie\Document\Mapping\StoredAs;
use Eyrie\Mapping\Index;
use Eyrie\Mapping\ReferencedBy;
use Eyrie\Mapping\Unique;
use Eyrie\Mapping\ValueObject;
use MongoDB\BSON\ObjectId;

#[Document(collection: 'customers')]
final class Customer
{
    public private(set) ObjectId $id;                // _id, dado por insert()

    /** @var list<Order> */
    #[ReferencedBy(Order::class, 'customer')]
    public private(set) array $orders;               // não armazenado: carregado por include()

    public function __construct(
        #[Unique]
        public string $email,
        public string $country,
    ) {
    }
}

#[ValueObject]
final readonly class Address
{
    public function __construct(public string $city, public string $country)
    {
    }
}

#[ValueObject]
final readonly class Line
{
    public function __construct(public string $sku, public int $quantity, public int $price)
    {
    }
}

#[Document(collection: 'orders')]
#[Index('createdAt', 'id')]
final class Order
{
    public private(set) ObjectId $id;

    /**
     * @param list<Line>   $lines
     * @param list<string> $tags
     */
    public function __construct(
        #[Index]
        public Customer $customer,                   // outro documento: a chave dele é armazenada
        public Address $shipping,                    // incorporado
        #[ListOf(Line::class)]
        public array $lines,                         // uma lista de objetos incorporados
        #[ListOf('string')]
        public array $tags = [],
        public int $total = 0,
        public ?string $note = null,
        #[StoredAs('created')]
        public DateTimeImmutable $createdAt = new DateTimeImmutable(),
    ) {
    }
}
```

O tipo de uma propriedade diz o que é armazenado:

| Propriedade | Armazenada como |
|---|---|
| `int`, `float`, `string`, `bool`, `ObjectId`, enum com valor, data | um valor |
| uma classe com `#[ValueObject]` | um objeto incorporado, ou um único valor quando o atributo tem `from:` e `to:` |
| uma classe com `#[Document]` | a chave do documento |
| `array` com `#[ListOf]` | uma lista, cujos elementos seguem as mesmas regras |
| `array` sem `#[ListOf]` | dados livres: armazenados como estão, e as consultas não olham dentro deles |

- **A chave** é a propriedade `$id`, ou a que tem `#[PrimaryKey]`. Um `ObjectId` é dado por `insert()`. Qualquer outro tipo, como `int` ou um `Uuid`, é dado por você.
- **Um campo tem o nome da propriedade dele.** `#[StoredAs]` dá outro.
- **`null` não é escrito,** e um campo ausente é lido como `null`. Um campo ausente para uma propriedade que não pode ser `null` lança uma `MappingException` que nomeia o documento: deixe a propriedade aceitar `null` até que um [`update()`](#escrever) tenha preenchido os documentos antigos.
- **As datas** são armazenadas em UTC, com milissegundos: o MongoDB não guarda microssegundos.
- `#[Version]`, `#[NotMapped]`, [`#[Tenant]` e `#[SoftDelete]`](#tenants-soft-delete-e-filtros) têm o mesmo significado que em uma entidade. Os atributos próprios do SQL, como `#[Column]` ou `#[ForeignKey]`, são recusados.

## Escrever

```php
$ada = new Customer('ada@example.com', 'FR');
$order = new Order($ada, new Address('Paris', 'FR'), [new Line('LAMP', 2, 3000), new Line('CABLE', 1, 500)], ['new'], 6500);
$store->insert($ada, $order);             // os dois, ou nenhum

$order->note = 'Fragile';
$store->update($order);                   // escreve todas as propriedades

$tracker = $store->track($order);
$order->total = 7000;
$tracker->save();                         // escreve somente o total

$store->upsert(fn(Customer $c) => $c->email, new Customer('ada@example.com', 'BE'));
```

`update()` nunca substitui um documento: os campos que a classe não conhece são mantidos. Um objeto incorporado é escrito por inteiro.

Sem carregar os documentos, `update()` e `delete()` de uma consulta alteram todos os correspondentes em um único comando:

```php
$store->from(Order::class)
    ->where(fn(Order $o) => $o->total > 5000)
    ->update(fn(Order $o) => ['total' => $o->total - 500]);
```

### Alterar uma lista

Duas requisições que carregam o mesmo documento, adicionam um elemento à lista dele e o salvam perdem um dos elementos: a segunda escreve a lista como a leu. `update()` deixa o servidor alterar a lista, e os dois elementos estão lá:

```php
$orders = $store->from(Order::class)->where(fn(Order $o) => $o->customer === $ada);

$orders->update(fn(Order $o) => ['tags' => [...$o->tags, 'gift']]);
$orders->update(fn(Order $o) => ['tags' => array_values(array_filter($o->tags, fn(string $t) => $t !== 'new'))]);
```

Use-o para uma lista que várias requisições alteram. Caso contrário, um `#[Version]` no documento faz a segunda requisição lançar uma `StaleEntityException`.

### Transações

```php
$store->transaction(function (DocumentStore $store) use ($order): void {
    $store->delete($order);
    $store->from(Customer::class)->where(fn(Customer $c) => $c->country === 'BE')->update(fn(Customer $c) => ['country' => 'FR']);
});
```

- Quando a closure lança uma exceção, tudo é cancelado. O MongoDB não tem savepoint: um erro em uma transação aninhada também cancela a externa.
- Duas transações que alteram o mesmo documento não esperam uma pela outra: a segunda lança uma `Eyrie\Exception\WriteConflictException`. Execute-a de novo desde o início, com os documentos carregados novamente.

## Consultar

Os operadores são os de uma consulta sobre entidades: `where()`, `orderBy()`, `select()`, `groupBy()`, `take()`, `page()`, `count()`, os agregados. Veja [Escrever consultas](queries.md).

```php
$store->insert(
    $alan = new Customer('alan@example.com', 'UK'),
    new Order($alan, new Address('London', 'UK'), [new Line('LAMP', 4, 3000), new Line('DESK', 1, 20000)], ['gift'], 32000),
    new Order($alan, new Address('Lyon', 'FR'), [new Line('CABLE', 8, 500)], total: 4000),
);

$found = $store->from(Order::class)
    ->where(fn(Order $o) => $o->shipping->country === 'FR')
    ->where(fn(Order $o) => array_any($o->lines, fn(Line $l) => $l->sku === 'CABLE' && $l->quantity > 3))
    ->orderByDescending(fn(Order $o) => $o->createdAt)
    ->toList();

$summaries = $store->from(Order::class)
    ->select(fn(Order $o) => ['city' => $o->shipping->city, 'lines' => count($o->lines), 'gift' => in_array('gift', $o->tags, true)])
    ->toList();
```

Uma lista é lida com `array_any()`, `array_all()`, `in_array()`, `count()`, e calculada com `array_filter()`, `array_map()` e `array_sum()`:

```php
$totals = $store->from(Order::class)
    ->select(fn(Order $o) => array_sum(array_map(fn(Line $l) => $l->price * $l->quantity, $o->lines)))
    ->toList();
```

`toCommand()` fornece o comando sem executá-lo, como faz `toSql()`. Um valor é sempre comparado como um valor: um formulário que envia `['$ne' => '']` não pode mudar a consulta.

### Os elementos de uma lista

`elements()` consulta os próprios elementos, em vez dos documentos que os contêm. As closures seguintes podem receber o documento como segundo parâmetro:

```php
$lamps = $store->from(Order::class)
    ->elements(fn(Order $o) => $o->lines)
    ->where(fn(Line $l, Order $o) => $l->sku === 'LAMP' && $o->total > 10000)
    ->select(fn(Line $l, Order $o) => ['city' => $o->shipping->city, 'quantity' => $l->quantity])
    ->toList();

$best = $store->from(Order::class)
    ->elements(fn(Order $o) => $o->lines)
    ->groupBy(
        fn(Line $l) => $l->sku,
        fn(string $sku, array $lines) => ['sku' => $sku, 'sold' => array_sum(array_column($lines, 'quantity'))],
    )
    ->orderByDescending(fn(array $group) => $group['sold'])
    ->take(10)
    ->toList();
```

### O que difere das entidades

| | Entidades | Documentos |
|---|---|---|
| Ordem de `null` | por último | primeiro, como nos índices do MongoDB |
| `mb_strtolower()` | em qualquer lugar | somente comparado com um texto, ou em `str_contains()`, `str_starts_with()` e `str_ends_with()`: o MongoDB só muda maiúsculas e minúsculas das letras ASCII |
| Uma propriedade de outro objeto | com um join | recusada para outro documento: veja [abaixo](#referências) |
| O que não tem closure | `fromSql()` | `fromPipeline()` |
| `forUpdate()`, `link()`, `call()`, `#[Check]`, `#[Trigger]` | sim | não |

As outras [regras de tradução](translation.md) se aplicam, inclusive as dos [valores nulos](translation.md#valores-nulos). Uma closure que não pode ser traduzida lança uma exceção, e a [regra do PHPStan](code-tools.md#phpstan) a aponta.

## Referências

Um documento faz referência a outro pela chave dele. `include()` o carrega, com mais uma consulta para cada referência, qualquer que seja o número de documentos:

```php
$withCustomers = $store->from(Order::class)
    ->include(fn(Order $o) => $o->customer)
    ->toList();

$customers = $store->from(Customer::class)
    ->include(fn(Customer $c) => array_filter($c->orders, fn(Order $o) => $o->total > 10000))
    ->toList();
```

Uma referência que não é incluída contém apenas a chave: ler outra propriedade lança uma exceção. `$store->reference(Customer::class, $id)` cria uma sem consulta.

Uma condição lê a chave de uma referência (`$o->customer->id`, `$o->customer === $ada`), e nada mais: o MongoDB juntaria todos os documentos antes de filtrá-los. Consulte primeiro a outra coleção, cujas chaves são então enviadas:

```php
$french = $store->from(Customer::class)->where(fn(Customer $c) => $c->country === 'FR');

$theirOrders = $store->from(Order::class)
    ->where(fn(Order $o) => in_array($o->customer, $french->toList(), true))
    ->toList();
```

Quando a maioria das consultas precisa dele, incorpore o valor no documento ou use as entidades. O MongoDB não tem chaves estrangeiras: uma referência a um documento excluído é carregada como `null`, ou lança uma exceção quando a propriedade não pode ser `null`.

## Índices

Não há migrações. `#[Index]` e `#[Unique]` descrevem os índices, em uma propriedade, ou na classe para várias propriedades. Eles podem atravessar os objetos incorporados e as listas: `#[Index('lines.sku')]`. Dois comandos os comparam com o banco de dados:

| Comando | O que faz |
|---|---|
| `eyrie:indexes:check` | Lista os índices ausentes ou diferentes, e falha quando há algum: execute-o na CI. Os que nenhum documento declara, como um índice de texto, são listados sem fazê-lo falhar. |
| `eyrie:indexes:create` | Cria os que faltam: execute-o na implantação. |

O Eyrie nunca remove nem substitui um índice: o comando mostra o que executar. Um índice único em uma propriedade que pode ser `null` deixa de fora os documentos sem valor, de modo que vários podem não ter um.

Sem framework, retorne-os de [`eyrie.php`](migrations.md#sem-framework), sozinhos ou em um array com as migrações, e execute `vendor/bin/eyrie indexes:check`:

```php
use Eyrie\Document\Indexes;

return new Indexes($store, [__DIR__.'/src']);
```

- **`page()`** precisa de um índice nas propriedades da ordenação seguidas da chave, como `#[Index('createdAt', 'id')]` acima: a última página é então tão rápida quanto a primeira.
- **Um índice de uma lista** também serve para `array_any()`, `in_array()` e `elements()`.
- **Uma condição calculada não pode usar um índice,** como `$o->total * 2 > 100`, nem a comparação de dois campos. Em uma condição que tem as duas, a parte simples ainda o usa.

## Tenants, soft delete e filtros

`#[Tenant]`, `#[SoftDelete]` e os filtros funcionam [como nas entidades](soft-delete-and-tenants.md), com os mesmos métodos: `forTenant()`, `allTenants()`, `softDelete()`, `restore()`, `withDeleted()`, `filtered()`. Uma diferença: o índice de um `#[Unique]` não tem `where:`, e também contém os documentos excluídos.

## Estágios de uma agregação

`fromPipeline()` parte dos estágios de uma [agregação][aggregation], para o que não tem closure, como uma busca ou um grafo. Todos os operadores se aplicam aos documentos que eles retornam:

```php
$sample = $store->fromPipeline(Order::class, [['$sample' => ['size' => 100]]])
    ->where(fn(Order $o) => $o->total > 1000)
    ->toList();
```

Nunca escreva um valor recebido de uma requisição como chave de um estágio: o MongoDB o executaria como um operador. Em um valor, envolva-o: `['$literal' => $value]`.

## Pré-aquecer o cache

As closures são traduzidas uma única vez, como as das entidades. `cache:warmup` (Symfony) e `eyrie:warm` (Laravel) traduzem as duas. Sem framework, chame `$store->warm([__DIR__.'/src'])` na implantação: veja [Cache e runtimes](runtimes.md#sem-framework).

## O que não está disponível

Os joins (`$lookup`), `Decimal128`, a validação pelo servidor, os change streams, os campos criptografados e os índices de texto, vetoriais, geográficos e com expiração. Os bancos de dados que imitam o MongoDB, como o Amazon DocumentDB, não são testados.

Veja a [referência da API](../api/documents.md), e o [ADR 0025][adr-0025] para as medições por trás dessas escolhas.

[extension]: https://www.php.net/manual/en/mongodb.installation.php
[aggregation]: https://www.mongodb.com/docs/manual/aggregation/
[adr-0025]: https://github.com/Ostrel-php/Eyrie/blob/main/docs/adr/0025-document-mapper.md
