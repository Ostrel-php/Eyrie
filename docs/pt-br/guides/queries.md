---
title: Escrevendo consultas
description: Filtre, ordene, pagine e projete com o Eyrie.
source_blob: ce2cac4bc5fe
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

`page()` lê uma página por cursor: ela começa depois da última linha da página anterior, que o banco encontra em um índice. Uma página no fim da lista é tão rápida quanto a primeira, enquanto `OFFSET` lê todas as linhas anteriores.

```php
$page = $db->from(User::class)
    ->orderByDescending(fn(User $u) => $u->createdAt)
    ->page(20, $cursor);

$page->items;    // os usuários da página
$page->next;     // cursor da próxima página, null na última
$page->previous; // cursor da página anterior, null na primeira
```

A primeira página não recebe cursor. A chave primária termina a ordenação: dois usuários criados no mesmo momento nunca ficam em duas páginas. Um índice nas colunas ordenadas, depois na chave primária, atende a consulta.

Um cursor malformado, ou criado para uma consulta com outra ordenação, lança uma `InvalidCursorException`: responda com um erro 400. `page()` não pode vir depois de `take()`, `skip()` ou `distinct()`.

O cursor contém os valores ordenados de uma linha, em base64, que qualquer pessoa pode ler: não pagine por cursor com uma ordenação cujo valor deve permanecer privado.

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

`distinct()` mantém apenas um dos resultados iguais:

```php
$codes = $db->from(User::class)->select(fn(User $u) => $u->country?->code)->distinct()->toList();
```

## Contando e agregando

Estes métodos executam a consulta e retornam um único valor. Eles levam em conta `where()`, `take()` e `skip()`:

| Método | Retorna |
|---|---|
| `count()` | O número de linhas |
| `any()`, `any(fn(Order $o) => ...)` | Se alguma linha corresponde |
| `sum(fn(Order $o) => $o->amount)` | A soma, `0` sem linhas, como `array_sum([])` |
| `average(fn(Order $o) => $o->amount)` | A média como `float`, ou `null` sem linhas |
| `min(...)`, `max(...)` | O menor ou o maior valor, ou `null` sem linhas. Uma propriedade mantém seu tipo PHP, como uma data |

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

### Filtrando e ordenando os grupos

Depois de `groupBy()`, os operadores se aplicam aos grupos: `where()`, `orderBy()`, `take()`, `skip()` e `count()`, cujas closures recebem o resultado de cada grupo. Um `where()` antes de `groupBy()` filtra as linhas.

```php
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

Em memória, essas closures executam uma consulta para cada elemento, com o mesmo resultado.

## Filtrando e ordenando em tempo de execução

Um filtro ou uma ordenação escolhidos por um cliente, como um nome de campo em uma query string, não são uma closure escrita no código. `wherePath()` e `orderByPath()` recebem, em vez disso, o caminho de uma propriedade:

```php
$query = $db->from(User::class)
    ->wherePath('age', '>=', 18)
    ->wherePath('email', 'startsWith', $search, ignoreCase: true)
    ->wherePath('country.code', 'in', ['FR', 'GB'])
    ->orderByPath('createdAt', \SortDirection::Descending);
```

O caminho é verificado em relação ao mapeamento e pode seguir relações many-to-one. O valor é sempre enviado como parâmetro. Operadores: `=`, `<>`, `<`, `<=`, `>`, `>=`, `in`, `startsWith`, `endsWith` e `contains`.

## Soft delete e tenants

Dois atributos ocultam linhas de todas as consultas de uma entidade, também nos joins e nas subconsultas, e verificam as gravações.

```php
use Eyrie\Mapping\SoftDelete;
use Eyrie\Mapping\Tenant;

#[Entity(table: 'invoices')]
final class Invoice
{
    #[Tenant]
    public Customer $tenant;                         // or a column: public int $tenantId

    #[SoftDelete]
    public ?\DateTimeImmutable $deletedAt = null;
    // ...
}
```

**Soft delete.** As linhas cuja data de exclusão está preenchida ficam de fora das consultas da entidade, das coleções carregadas por `include()`, e de `array_any()`, `array_all()` e `count()` em uma coleção. Uma entidade alcançada por uma relação many-to-one continua sendo lida quando está excluída: a fatura de um cliente excluído mantém seu cliente.

```php
$db->softDelete($invoice);                                   // writes the date, and gives it to the entity
$db->restore($invoice);
$db->from(Invoice::class)->where(fn(Invoice $i) => $i->total === 0)->softDelete();
$db->from(Invoice::class)->withDeleted()->toList();          // the deleted rows too
$db->from(Invoice::class)->onlyDeleted()->toList();
```

`delete()` continua excluindo a linha.

**Tenants.** Uma consulta ou uma gravação em uma entidade com um `#[Tenant]` precisa do tenant da requisição, e lança uma exceção sem ele:

```php
$db = $db->forTenant($customer);     // an entity, or the value of the column: an id, a Uuid, an enum
$db->from(Invoice::class)->toList(); // WHERE t0."tenant_id" = ?
$db->allTenants();                   // every tenant: administration, commands
```

- A condição é adicionada às consultas da entidade, às suas coleções e subconsultas, e aos joins que chegam a ela, também os de `orderByPath()` e `wherePath()`.
- `insert()` atribui o tenant a uma entidade cuja propriedade não está inicializada, e recusa uma entidade de outro tenant.
- `update()`, `delete()` e `softDelete()` de uma entidade só alteram uma linha do tenant: caso contrário, lançam uma `StaleEntityException`.
- `link()` e `unlink()` recusam uma entidade ou um destino de outro tenant.
- A chave de `upsert()` deve conter a propriedade do tenant.
- `forTenant()` retorna uma cópia do banco de dados, como `filtered()`: crie-a para cada requisição.

Um `#[Unique]` da entidade deveria conter o tenant: `eyrie:schema:check` avisa sobre um que não o contém, já que dois tenants não poderiam ter o mesmo valor.

## Filtros para todas as consultas

Para outras condições que todas as consultas de uma entidade devem ter, escreva um filtro:

```php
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

Uma consulta que lê uma entidade filtrada por uma relação para uma entidade, em uma condição, uma projeção, uma ordenação ou `include()`, ou por `array_any()` em uma coleção, lança uma exceção: a condição ainda não pode ser adicionada ali, e a consulta retornaria linhas que o filtro oculta. Consulte a própria entidade filtrada, ou remova o filtro com `unfiltered()`. Os atributos de [soft delete e tenants](#soft-delete-e-tenants) não têm essa limitação.

No PostgreSQL, a [row-level security][rls] verifica uma condição no próprio banco de dados, também para o SQL bruto e os outros clientes.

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

## Executando uma consulta

| Método | Retorna |
|---|---|
| `toList()` | Todas as linhas, como entidades ou como a projeção |
| `first()` | A primeira linha, ou `null` |
| `foreach ($query as $result)` | Os resultados um a um, lidos em lotes |
| `toSql()` | O SQL e seus parâmetros, sem executar a consulta |

### Lendo muitas linhas

`toList()` mantém todos os resultados na memória. Um `foreach` na consulta os lê em lotes de 1.000, com suas relações:

```php
foreach ($db->from(Order::class)->include(fn(Order $o) => $o->lines) as $order) {
    fputcsv($file, $export->row($order));
}
```

### Bloqueando linhas

`forUpdate()` bloqueia as linhas até o fim da transação, para que nenhuma outra as altere enquanto isso. Com `skipLocked: true`, as linhas bloqueadas por outra transação são ignoradas, o que permite que vários workers compartilhem uma fila:

```php
$db->transaction(function (Database $db) {
    $jobs = $db->from(Job::class)->where(fn(Job $j) => !$j->done)->take(10)->forUpdate(skipLocked: true)->toList();
    // ...
});
```

`forShare()` também bloqueia as linhas, mas compartilha o bloqueio com os outros leitores: eles ainda podem ler as linhas e bloqueá-las de forma compartilhada, e só uma alteração ou `forUpdate()` esperam. As linhas ficam inalteradas enquanto a transação depende delas, como o estoque dos produtos de um pedido.

Com `noWait: true`, uma linha bloqueada por outra transação lança na hora uma `LockNotAvailableException`, em vez de esperar. O PostgreSQL então aborta a transação, o MySQL e o MariaDB não: execute a consulta em uma transação aninhada, cujo savepoint é revertido, para continuar da mesma forma em todos os bancos:

```php
$db->transaction(function (Database $db) use ($id) {
    try {
        $account = $db->transaction(fn(Database $db) => $db->from(Account::class)->where(fn(Account $a) => $a->id === $id)->forUpdate(noWait: true)->first());
    } catch (LockNotAvailableException) {
        // outro usuário está editando esta conta
    }
    // a transação continua
});
```

[rls]: https://www.postgresql.org/docs/current/ddl-rowsecurity.html
