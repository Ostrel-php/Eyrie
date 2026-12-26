---
title: Escrevendo consultas
description: Filtre, ordene, pagine, projete, agrupe e bloqueie linhas com o Eyrie.
source_blob: f2ef157e84c5
---

Uma consulta começa com `$db->from(Entity::class)` e encadeia operadores. Cada operador retorna uma nova consulta e deixa inalterada aquela em que foi chamado: uma consulta pode ser guardada e reutilizada como base.

```php
use App\Entity\User;
use App\Entity\UserStatus;
use Eyrie\Database;

$active = $db->from(User::class)->where(fn(User $u) => $u->status === UserStatus::Active);

$recent = $active->orderByDescending(fn(User $u) => $u->createdAt)->take(10);
$adults = $active->where(fn(User $u) => $u->age >= 18);
```

`$db` é o `Eyrie\Database` criado em [Primeiros passos](../getting-started.md#criando-o-objeto-de-banco-de-dados). `$query->entity()` retorna a classe que uma consulta lê, como `User::class`. Todos os métodos estão listados na [referência da API](../api/query.md).

## As entidades desta página

Os exemplos usam estas entidades. As outras, como `Product` ou `Job`, são entidades simples com as propriedades que o exemplo lê.

```php
namespace App\Entity;

use Eyrie\Mapping\Entity;
use Eyrie\Mapping\ReferencedBy;

enum UserStatus: string
{
    case Active = 'active';
    case Disabled = 'disabled';
}

#[Entity(table: 'countries')]
final class Country
{
    public int $id;
    public string $code;
}

#[Entity(table: 'users')]
final class User
{
    public int $id;
    public string $email;
    public string $firstName;
    public string $lastName;
    public int $age;
    public UserStatus $status;
    public ?Country $country;
    public \DateTimeImmutable $createdAt;

    /** @var list<Order> */
    #[ReferencedBy(Order::class, 'user')]
    public array $orders;
}

#[Entity(table: 'orders')]
final class Order
{
    public int $id;
    public int $amount;
    public User $user;
    public \DateTimeImmutable $placedAt;
}
```

[Relações](relations.md) explica como `$country`, `$user` e `$orders` são mapeados.

## Quando a consulta é executada

Construir uma consulta não executa nenhum SQL. Os operadores (`where()`, `orderBy()`, `select()`, `include()`...) apenas registram o que a consulta deve fazer. O SQL é executado quando um método terminal é chamado:

| Método terminal | Executa |
|---|---|
| `toList()`, `first()` | Um `SELECT` dos resultados |
| `foreach ($query as $result)` | Um `SELECT` lido em lotes |
| `page()` | Um `SELECT` de uma página |
| `count()`, `any()`, `sum()`, `average()`, `min()`, `max()` | Um `SELECT` de um único valor |
| `delete()`, `update()`, `softDelete()` | Um `DELETE` ou um `UPDATE` das linhas correspondentes |

As closures também são traduzidas para SQL nesse momento: uma closure que não pode ser traduzida lança uma `Eyrie\Exception\UntranslatableExpression` quando a consulta é executada pela primeira vez, e não quando `where()` é chamado. `toSql()` traduz sem executar, e o PHPStan ou o `eyrie:lint` apontam o erro antes que o código seja executado (veja [Regras de tradução](translation.md#erros)). [Conceitos](concepts.md) explica esse ciclo de vida.

## Filtragem

`where()` recebe uma closure com um parâmetro, a entidade, que retorna uma condição. Vários `where()` são combinados com `AND`:

```php
$db->from(User::class)
    ->where(fn(User $u) => $u->age >= $min)
    ->where(fn(User $u) => str_ends_with($u->email, '@example.com'));
```

Para um `OR`, escreva `||` em uma mesma closure. O que não depende da entidade é decidido pelo PHP, o que permite um filtro opcional: sem busca, a segunda linha não filtra nada.

```php
->where(fn(User $u) => $u->age < 18 || $u->status === UserStatus::Disabled)
->where(fn(User $u) => $search === null || str_contains($u->email, $search))
```

Quando o número de condições só é conhecido em tempo de execução, `array_any()` repete uma para cada elemento de uma lista com `OR`, e `array_all()` com `AND`:

```php
->where(fn(Product $p) => array_any($words, fn(string $w) => str_contains($p->name, $w)))
// WHERE (name LIKE ? OR name LIKE ?)
```

As variáveis usadas pela closure são lidas quando a consulta é executada e enviadas como parâmetros SQL: elas nunca são concatenadas ao SQL.

O que uma closure pode conter, e o SQL em que ela se transforma, está listado em [Regras de tradução](translation.md).

## Ordenação

`orderBy()` ordena em ordem crescente, `orderByDescending()` em ordem decrescente. Cada chamada adiciona uma chave de ordenação:

```php
$db->from(User::class)
    ->orderByDescending(fn(User $u) => $u->createdAt)
    ->orderBy(fn(User $u) => strtolower($u->email));
```

Os valores `null` vêm por último em ordem crescente e primeiro em ordem decrescente, em todos os bancos de dados, como no PostgreSQL.

`orderBy()` também aceita um `SortDirection`, o enum do PHP 8.6, disponível no PHP 8.4 e 8.5 por meio do `symfony/polyfill-php86`:

```php
->orderBy(fn(User $u) => $u->age, \SortDirection::Descending)
```

Sem `orderBy()`, o banco de dados retorna as linhas em qualquer ordem, que pode mudar de uma execução para outra.

## Paginação

`skip()` e `take()` são traduzidos para `OFFSET` e `LIMIT`:

```php
$page = $db->from(User::class)->orderBy(fn(User $u) => $u->id)->skip(40)->take(20)->toList();
```

`page()` lê uma página por cursor: ela começa depois da última linha da página anterior, que o banco de dados encontra em um índice. Uma página longe na lista é tão rápida quanto a primeira, enquanto `OFFSET` lê todas as linhas anteriores.

```php
$page = $db->from(User::class)
    ->orderByDescending(fn(User $u) => $u->createdAt)
    ->page(20, $cursor);

$page->items;    // os usuários da página
$page->next;     // cursor da próxima página, null na última
$page->previous; // cursor da página anterior, null na primeira
```

`page()` retorna uma [`Eyrie\Page`](../api/page.md). A primeira página não recebe cursor, ou recebe `null`. A chave primária termina a ordenação: dois usuários criados no mesmo momento nunca ficam em duas páginas. Um índice nas colunas ordenadas e, depois, na chave primária atende a consulta.

`page()` lança:

- uma `Eyrie\Exception\InvalidCursorException` quando o cursor está malformado, ou foi criado para uma consulta com outra ordenação: responda com um erro 400;
- uma `Eyrie\Exception\InvalidArgumentException` quando o tamanho é menor que 1;
- uma `Eyrie\Exception\LogicException` quando a consulta tem `take()`, `skip()` ou `distinct()`.

O cursor contém os valores ordenados de uma linha, em base64, que qualquer pessoa pode ler: não pagine por cursor com uma ordenação sobre um valor que deve permanecer privado.

## Projeções

`select()` lê apenas as colunas de que você precisa e monta o resultado diretamente, sem criar entidades.

Em uma classe, com argumentos posicionais ou nomeados:

```php
final readonly class UserSummary
{
    public function __construct(public int $id, public string $label)
    {
    }
}

$summaries = $db->from(User::class)
    ->select(fn(User $u) => new UserSummary($u->id, label: $u->firstName . ' ' . $u->lastName))
    ->toList();
```

Em um array, ou em um único valor:

```php
$rows = $db->from(User::class)->select(fn(User $u) => ['id' => $u->id, 'email' => $u->email])->toList();
$emails = $db->from(User::class)->select(fn(User $u) => $u->email)->toList();
```

Uma propriedade selecionada como está mantém seu tipo PHP: uma data é um `DateTimeImmutable`, um enum é um case do enum. Um valor que não depende da entidade, como uma variável, é passado ao resultado sem passar pelo banco de dados. `include()` é ignorado com `select()`.

`distinct()` mantém apenas um dos resultados iguais:

```php
$codes = $db->from(User::class)->select(fn(User $u) => $u->country?->code)->distinct()->toList();
```

## Contando e agregando

Estes métodos executam a consulta e retornam um único valor. Eles levam em conta `where()`, `take()` e `skip()`:

| Método | Retorna |
|---|---|
| `count()` | O número de linhas. Após `distinct()`, o número de resultados distintos |
| `any()`, `any(fn(Order $o) => ...)` | Se alguma linha corresponde. A closure é uma condição adicional, como em `where()` |
| `sum(fn(Order $o) => $o->amount)` | A soma, `0` sem linhas, como `array_sum([])` |
| `average(fn(Order $o) => $o->amount)` | A média como `float`, ou `null` sem linhas |
| `min(...)`, `max(...)` | O menor ou o maior valor, ou `null` sem linhas. Uma propriedade mantém seu tipo PHP, como uma data |

A closure de `sum()`, `average()`, `min()` e `max()` deve retornar um único valor. Um array ou um objeto lança uma `Eyrie\Exception\LogicException`.

## Agrupando

`groupBy()` recebe a chave dos grupos e, em seguida, uma closure que transforma cada grupo em um resultado. Essa closure recebe a chave e as linhas do grupo, e as agrega com as funções do PHP:

```php
$totals = $db->from(Order::class)->groupBy(
    fn(Order $o) => $o->user->country?->code,
    fn(?string $country, array $orders) => [
        'country' => $country,
        'orders' => count($orders),
        'total' => array_sum(array_column($orders, 'amount')),
        'largest' => max(array_map(fn(Order $o) => $o->amount, $orders)),
    ],
)->toList();
// SELECT "t0.user.country"."code", COUNT(*), SUM(t0."amount"), MAX(t0."amount") FROM "orders" t0 ... GROUP BY 1 ORDER BY 1
```

| PHP | SQL |
|---|---|
| `count($rows)` | `COUNT(*)` |
| `array_sum(array_column($rows, 'amount'))` | `SUM(amount)` |
| `array_sum(array_map(fn($o) => ..., $rows))` | `SUM(...)` |
| `min(...)`, `max(...)` de `array_column()` ou `array_map()` | `MIN(...)`, `MAX(...)` |

A closure de resultado mantém seu significado em PHP: com os mesmos grupos em memória, ela retorna os mesmos resultados.

`groupBy()` lança uma `Eyrie\Exception\LogicException` quando `orderBy()`, `take()` ou `skip()` vêm antes dele (eles se aplicam aos grupos: chame-os depois), ou quando a consulta tem `distinct()`, `forUpdate()` ou `forShare()`.

### Vários valores em uma chave

A closure da chave pode retornar um array. A closure do resultado lê os valores da chave:

```php
$byStatusAndCountry = $db->from(Order::class)->groupBy(
    fn(Order $o) => ['status' => $o->status, 'country' => $o->user->country?->code],
    fn(array $key, array $orders) => [
        'status' => $key['status'],
        'country' => $key['country'],
        'total' => array_sum(array_column($orders, 'amount')),
    ],
)->toList();
// ... GROUP BY 1, 2 ORDER BY 1, 2
```

Os nomes são opcionais: com `[$o->status, $o->amount]`, o status é `$key[0]`. O resultado retorna os valores um a um, e não a `$key` inteira.

### Filtrando e ordenando os grupos

`groupBy()` retorna um [`Eyrie\Groups`](../api/groups.md). Seus métodos se aplicam aos grupos, e suas closures recebem o resultado de cada grupo:

| Método | Faz |
|---|---|
| `where()` | Mantém os grupos cujo resultado corresponde (`HAVING` em SQL) |
| `orderBy()`, `orderByDescending()` | Ordena os grupos pelo resultado deles |
| `take()`, `skip()` | Mantém os primeiros grupos, ou os deixa de fora |
| `count()` | Executa a consulta e retorna o número de grupos |
| `toList()`, `first()` | Executa a consulta e retorna os resultados, ou o primeiro ou `null` |
| `toSql()` | Retorna o SQL e seus parâmetros, sem executar a consulta |

Um `where()` antes de `groupBy()` filtra as linhas, um `where()` depois dele filtra os grupos:

```php
final readonly class Sales
{
    public function __construct(public string $product, public int $quantity)
    {
    }
}

$bestSellers = $db->from(OrderLine::class)
    ->where(fn(OrderLine $l) => $l->order->placedAt >= $start)
    ->groupBy(
        fn(OrderLine $l) => $l->product->name,
        fn(string $product, array $lines) => new Sales($product, array_sum(array_column($lines, 'quantity'))),
    )
    ->where(fn(Sales $s) => $s->quantity > 100)
    ->orderByDescending(fn(Sales $s) => $s->quantity)
    ->take(10)
    ->toList();
```

Uma closure lê as chaves de um array, os parâmetros promovidos de um construtor, ou o próprio parâmetro no caso de um único valor. Sem `orderBy()`, e com resultados iguais, os grupos são ordenados pela chave.

As datas são agrupadas pelo texto de `format()`, no fuso horário do PHP:

```php
$byMonth = $db->from(Order::class)->groupBy(
    fn(Order $o) => $o->placedAt->format('Y-m'),
    fn(string $month, array $orders) => ['month' => $month, 'total' => array_sum(array_column($orders, 'amount'))],
)->toList();
```

## Outras entidades

Uma closure pode consultar uma entidade que nenhuma relação liga, com `where()` e depois `any()`, `count()`, `sum()`, `average()`, `min()` ou `max()`. A lista de outra consulta também é lida na mesma instrução:

```php
$db->from(User::class)->where(fn(User $u) => $db->from(Ban::class)->any(fn(Ban $b) => $b->email === $u->email));
// WHERE EXISTS (SELECT 1 FROM "bans" s1 WHERE (s1."email" = t0."email"))

$db->from(Product::class)->where(fn(Product $p) => $p->price > $db->from(Offer::class)->where(fn(Offer $o) => $o->sku === $p->sku)->max(fn(Offer $o) => $o->price));

$big = $db->from(Order::class)->where(fn(Order $o) => $o->amount > 1000)->select(fn(Order $o) => $o->user->id);
$db->from(User::class)->where(fn(User $u) => in_array($u->id, $big->toList(), true));
// WHERE t0."id" IN (SELECT ...)
```

Essas consultas internas são executadas dentro do SQL da consulta externa: `$big->toList()` não é chamado sozinho. Em memória, essas closures executariam uma consulta para cada elemento, com o mesmo resultado.

## Entidades a partir de SQL puro

Algumas consultas não têm closure: uma consulta recursiva em uma árvore, um `UNION`, uma função de janela. `fromSql()` recebe o `SELECT`, e inicia uma consulta sobre as suas linhas:

```php
$tree = $db->fromSql(Category::class, <<<'SQL'
    WITH RECURSIVE tree AS (
        SELECT * FROM categories WHERE id = ?
        UNION ALL
        SELECT c.* FROM categories c JOIN tree t ON c.parent_id = t.id
    )
    SELECT * FROM tree
    SQL, [$root->id]);

$tree->where(fn(Category $c) => $c->isPublished)->orderBy(fn(Category $c) => $c->name)->toList();
$tree->count();
```

Todos os operadores se aplicam, incluindo `include()`, `page()` e os `update()` e `delete()` em conjunto. O mesmo vale para o [tenant, a exclusão lógica](soft-delete-and-tenants.md) e os [filtros](#filtros-para-todas-as-consultas), que `fetchAll()` não conhece.

- **As colunas:** o `SELECT` retorna as da tabela da entidade, pelos seus nomes, como faz `SELECT *`. As outras são ignoradas.
- **Os parâmetros** são escritos `?`, e convertidos como em [`fetchAll()`](database.md#sql-bruto).
- **A ordem** do SQL não é mantida: use `orderBy()`.
- **O tenant e os filtros se aplicam às linhas que o SQL retorna,** não às tabelas que ele lê: uma soma calculada no SQL soma as linhas de todos os tenants, a menos que o SQL tenha a condição.
- **`forUpdate()` e `forShare()`** lançam uma `Eyrie\Exception\LogicException`: bloqueie as linhas no SQL.
- O aquecimento e o PHPStan não verificam o SQL.

## Filtrando e ordenando em tempo de execução

Um filtro ou uma ordenação escolhidos por um cliente, como um nome de campo em uma query string, não são uma closure escrita no código. `wherePath()` e `orderByPath()` recebem, em vez disso, o caminho de uma propriedade:

```php
$query = $db->from(User::class)
    ->wherePath('age', '>=', 18)
    ->wherePath('email', 'startsWith', $search, ignoreCase: true)
    ->wherePath('country.code', 'in', ['FR', 'GB'])
    ->orderByPath('createdAt', \SortDirection::Descending);
```

O caminho é um nome de propriedade, ou vários separados por pontos para seguir relações many-to-one. Ele é verificado em relação ao mapeamento. O valor é sempre enviado como parâmetro.

| Operador | Corresponde às linhas em que a propriedade |
|---|---|
| `=`, `<>` | É igual, ou diferente, do valor |
| `<`, `<=`, `>`, `>=` | Se compara com o valor |
| `in` | É um dos valores de uma lista |
| `startsWith`, `endsWith`, `contains` | Começa com, termina com ou contém o texto |

`ignoreCase: true` compara em minúsculas e só se aplica a `startsWith`, `endsWith` e `contains`: ele é ignorado com os outros operadores. As regras de `null` são as de uma closure: `wherePath('country.code', '=', null)` se torna `IS NULL`.

- Um operador desconhecido lança uma `Eyrie\Exception\InvalidArgumentException` quando `wherePath()` é chamado. Responda com um erro 400 quando o operador vem de um cliente.
- Um caminho que não é uma propriedade da entidade, em `wherePath()` ou `orderByPath()`, lança uma `Eyrie\Exception\MappingException` quando a consulta é executada ou `toSql()` é chamado.

Verifique os caminhos que um cliente pode usar em relação a uma lista sua antes de passá-los: caso contrário, qualquer propriedade mapeada pode ser lida.

## Soft delete e tenants

`#[SoftDelete]` oculta as linhas excluídas, e `#[Tenant]` restringe todas as consultas às linhas de um tenant. Ambos se aplicam às consultas desta página sem nenhuma chamada: as linhas que eles ocultam ficam de fora das consultas, dos joins, das subconsultas e das coleções. [Soft delete e tenants](soft-delete-and-tenants.md) descreve as regras deles para leituras e gravações, com `withDeleted()`, `onlyDeleted()`, `forTenant()` e `allTenants()`.

## Filtros para todas as consultas

Para outras condições que todas as consultas de uma entidade devem ter, escreva um filtro: uma classe que implementa `Eyrie\Filter`, cujo `condition()` retorna a closure de uma entidade, ou `null` para as entidades que ele não filtra.

```php
use App\Entity\Customer;
use App\Entity\Invoice;
use App\Entity\Region;
use Eyrie\Filter;

final readonly class RegionFilter implements Filter
{
    public function __construct(private Region $region)
    {
    }

    public function condition(string $class): ?\Closure
    {
        return match ($class) {
            Invoice::class => fn(Invoice $i) => $i->region === $this->region,
            Customer::class => fn(Customer $c) => $c->region === $this->region,
            default => null,
        };
    }
}

$db = $db->filtered(new RegionFilter($region));
$db->from(Invoice::class)->toList();                         // WHERE t0."region_id" = ?
$db->unfiltered(RegionFilter::class)->from(Invoice::class);  // without it
```

`filtered()` retorna uma cópia do banco de dados: o original não muda, e a cópia compartilha a conexão e a transação dele. Crie-a para cada requisição, a partir do usuário atual: um filtro guardado em um serviço compartilhado passaria para a próxima requisição no modo worker. Os guias do [Symfony](symfony.md#filtrando-pelo-usuário-atual) e do [Laravel](laravel.md#filtrando-pelo-usuário-atual) mostram onde.

As condições são adicionadas às consultas da entidade, aos seus agregados, páginas e grupos, aos `update()` e `delete()` em conjunto, e às coleções carregadas por `include()`. Elas não são adicionadas a:

- `insert()`, `update()`, `delete()` e `upsert()` de entidades, que gravam os objetos informados;
- `reference()`, `call()` e SQL bruto.

As condições também alcançam as entidades filtradas que uma consulta lê através de uma relação ou de uma subconsulta:

- **Uma coleção,** em `array_any()`, `array_all()` e `count()`, e uma consulta sobre [outra entidade](#outras-entidades) em uma closure: as linhas ocultas não são encontradas nem contadas.
- **Uma relação que pode ser nula,** como `?Customer $customer`: um cliente oculto é lido como `null`, como seria um ausente. Uma projeção dá `null`, `include()` dá `null` à propriedade, e uma condição compara um `null`: `$i->customer?->name === 'Smith'` é falso, `$i->customer?->name !== 'Smith'` é verdadeiro.
- **Uma relação que não pode ser nula,** como `Customer $customer`: a linha que a lê é deixada de fora, como faria um inner join. `$db->from(Invoice::class)->select(fn(Invoice $i) => $i->customer->name)` não retorna nenhum nome para as faturas de um cliente oculto, e `include(fn(Invoice $i) => $i->customer)` deixa essas faturas de fora. `count()`, `any()` e os outros métodos da mesma consulta também as deixam de fora.

A chave estrangeira em si é uma coluna da fatura, que não oculta nada: `$i->customer->id`, `$i->customer === $customer` e `$i->customer === null` a leem, também para um cliente oculto.

```php
$db = $db->filtered(new RegionFilter($region));
$db->from(Invoice::class)->where(fn(Invoice $i) => $i->customer->name === 'Smith')->toList();
// WHERE ("t0.customer"."name" = ?) AND (t0."region_id" = ?) AND ("t0.customer"."id" IS NULL OR ("t0.customer"."region_id" = ?))
```

Dê o filtro às duas entidades, como faz `RegionFilter`, para que nenhuma linha se refira a uma oculta. A condição de um filtro não é filtrada: quando ela lê outra entidade, como `fn(Customer $c) => $c->country->region === $this->region`, os filtros de `Country` não são adicionados a ela.

- **Gravar uma entidade com uma relação oculta:** `update()` deixa a sua chave estrangeira inalterada. Uma cópia da entidade precisa de `track()`: veja [abaixo](#atualizando-a-cópia-de-uma-entidade-com-uma-relação-oculta).
- **Uma consulta dentro de uma closure** é executada no SQL da que a envolve, com os filtros dela: parta da mesma cópia nas duas. Uma consulta interna com um filtro, ou um tenant, que a externa não tem lança uma `Eyrie\Exception\LogicException`.

No PostgreSQL, a [row-level security](soft-delete-and-tenants.md#o-que-não-é-filtrado) verifica uma condição no próprio banco de dados, também para o SQL bruto e os outros clientes.

Uma condição que não é uma questão de segurança também pode ser escrita uma única vez e passada para `where()`:

```php
final class Invoices
{
    public static function unpaid(): \Closure
    {
        return static fn(Invoice $i) => null === $i->paidAt;
    }
}

$db->from(Invoice::class)->where(Invoices::unpaid())->toList();
```

### Atualizando a cópia de uma entidade com uma relação oculta

`include()` dá `null` a uma relação que pode ser nula cuja entidade é oculta por um filtro, ou pertence a outro tenant. A linha ainda tem a sua chave estrangeira: o `null` só diz que você não pode ver a entidade. `update()` e `upsert()` sabem disso, e deixam a chave estrangeira inalterada:

```php
$db = $db->filtered(new RegionFilter($region));
$invoice = $db->from(Invoice::class)->include(fn(Invoice $i) => $i->customer)->first();
$invoice->customer;               // null: o cliente está em outra região

$invoice->total = 1200;
$db->update($invoice);            // a linha mantém o seu customer_id
```

**Uma cópia perde essa informação,** que o Eyrie associa ao objeto retornado pela consulta. Um `clone`, ou uma entidade recuperada de uma sessão, de um cache ou de uma fila, contém um `null` como qualquer outro, e `update()` o grava: **a chave estrangeira é apagada, sem erro**.

Chame `track()` na cópia, antes de alterá-la. O seu `save()` grava apenas as colunas alteradas:

```php
$copy = clone $invoice;           // ou unserialize(...)
$tracker = $db->track($copy);
$copy->total = 1200;
$tracker->save();                 // UPDATE "invoices" SET "total" = ? WHERE "id" = ?
```

As outras soluções são carregar a entidade de novo antes da alteração, ou não fazer `include()` da relação: uma relação não carregada não está inicializada, o que uma cópia mantém, e nunca é gravada.

Para mudar a relação, dê a ela outra entidade. Para esvaziá-la, leia a entidade de um banco de dados que mostra a relação, com `unfiltered()` ou `allTenants()`, e grave `null`.

## Executando uma consulta

| Método | Retorna |
|---|---|
| `toList()` | Todos os resultados em uma `list`, como entidades ou como a projeção |
| `first()` | O primeiro resultado, ou `null`. Executa a consulta com `LIMIT 1`: use `orderBy()` para escolher qual |
| `foreach ($query as $result)` | Os resultados um a um, lidos em lotes de 1.000 |
| `page($size, $cursor)` | Uma página, como uma `Eyrie\Page`: veja [Paginação](#paginação) |
| `count()`, `any()` | O número de linhas, ou se alguma corresponde |
| `sum()`, `average()`, `min()`, `max()` | Um valor agregado: veja [Contando e agregando](#contando-e-agregando) |
| `delete()` | Exclui as linhas correspondentes em uma única instrução, sem carregá-las. Retorna o número de linhas |
| `update(fn(User $u) => ['age' => $u->age + 1])` | Atualiza as linhas correspondentes em uma única instrução. Retorna o número de linhas |
| `softDelete()` | Marca as linhas correspondentes como excluídas: veja [Soft delete](soft-delete-and-tenants.md#soft-delete) |
| `toSql()` | O SQL e seus parâmetros, sem executar a consulta |

`delete()` e `update()` são descritos em [Alterando muitas linhas de uma vez](writes.md#alterando-muitas-linhas-de-uma-vez). Uma consulta que falha no banco de dados lança uma `\PDOException`. [Erros](errors.md) lista as exceções do Eyrie.

### Lendo muitas linhas

`toList()` mantém todos os resultados em memória. Um `foreach` na consulta os lê em lotes de 1.000, com suas relações:

```php
foreach ($db->from(User::class)->include(fn(User $u) => $u->orders) as $user) {
    fputcsv($file, [$user->email, count($user->orders)]);
}
```

A forma como as linhas chegam ao PHP depende do banco de dados:

- **PostgreSQL**, em uma transação: um cursor lê as linhas em lotes, e o servidor as calcula à medida que são buscadas.
- **PostgreSQL**, fora de uma transação: o cursor é declarado `WITH HOLD`, então o servidor primeiro calcula o resultado inteiro e o mantém até o fim do laço. Execute o laço em uma [transação](writes.md#transações) para evitar isso em um resultado grande.
- **MySQL, MariaDB e SQLite:** as linhas são lidas do driver uma a uma, e agrupadas em lotes para as relações. O driver do MySQL mantém o resultado inteiro em memória: veja [MySQL e MariaDB](mysql.md#o-que-difere-do-postgresql).

### Bloqueando linhas

`forUpdate()` bloqueia as linhas até o fim da transação, para que nenhuma outra as altere enquanto isso. Com `skipLocked: true`, as linhas bloqueadas por outra transação ficam de fora, o que permite que vários workers compartilhem uma fila:

```php
$db->transaction(function (Database $db) {
    $jobs = $db->from(Job::class)->where(fn(Job $j) => !$j->done)->take(10)->forUpdate(skipLocked: true)->toList();
    // ...
});
```

`forShare()` também bloqueia as linhas, mas compartilha o bloqueio com os outros leitores: eles ainda podem ler as linhas e bloqueá-las de forma compartilhada, e só uma alteração ou `forUpdate()` esperam. Ele mantém as linhas inalteradas enquanto a transação depende delas, como o estoque dos produtos de um pedido.

- Uma consulta com bloqueio executada fora de uma transação (`toList()`, `first()`, `foreach` ou `page()`) lança uma `Eyrie\Exception\LogicException`: as linhas seriam desbloqueadas imediatamente.
- `skipLocked: true` e `noWait: true` juntos lançam uma `Eyrie\Exception\LogicException`.
- Apenas as linhas da entidade consultada são bloqueadas, e não as linhas das relações lidas por `include()`. O MariaDB é a exceção: ele também bloqueia as linhas das tabelas do join.
- No SQLite, os bloqueios não têm efeito, e `skipLocked` ou `noWait` lançam uma exceção: veja [SQLite](sqlite.md#o-que-difere-do-postgresql).

Com `noWait: true`, uma linha bloqueada por outra transação lança imediatamente uma `Eyrie\Exception\LockNotAvailableException`, em vez de esperar. Essa exceção estende `\PDOException`. O PostgreSQL então aborta a transação, o MySQL e o MariaDB não: execute a consulta em uma transação aninhada, cujo savepoint é revertido, para continuar da mesma forma em todos eles:

```php
use Eyrie\Database;
use Eyrie\Exception\LockNotAvailableException;

$db->transaction(function (Database $db) use ($id) {
    try {
        $account = $db->transaction(fn(Database $db) => $db->from(Account::class)->where(fn(Account $a) => $a->id === $id)->forUpdate(noWait: true)->first());
    } catch (LockNotAvailableException) {
        // outro usuário está editando esta conta
    }
    // a transação continua
});
```
