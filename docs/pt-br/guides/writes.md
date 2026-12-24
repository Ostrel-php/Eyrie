---
title: Escrevendo dados
description: Insira, atualize e exclua entidades, altere muitas linhas de uma vez, rastreie alterações e use transações.
source_blob: 05f675740eff
---

O Eyrie grava apenas o que você pede, quando você pede: não há nenhuma unit of work fazendo o flush de todas as entidades carregadas.

## Inserindo, atualizando e excluindo entidades

```php
$country = new Country('FR', 'France');
$db->insert($country);       // INSERT ... RETURNING "id"
echo $country->id;           // assigned by the database

$user->email = 'ada@example.com';
$db->update($user);          // UPDATE "users" SET ... WHERE "id" = ?

$db->delete($user);          // DELETE FROM "users" WHERE "id" = ?
```

`insert()`, `update()` e `delete()` recebem uma ou várias entidades.

- Apenas as propriedades inicializadas são gravadas. Uma propriedade deixada não inicializada mantém o valor padrão do banco de dados na inserção e não é alterada na atualização.
- Uma relação many-to-one é escrita como sua chave estrangeira, a partir da chave primária da entidade relacionada. Essa entidade deve ser inserida antes, ou na mesma chamada.
- As coleções não são gravadas: insira ou atualize cada entidade de uma coleção separadamente.
- A ordem dos argumentos não importa: `$db->insert($line, $order, $customer)` insere o cliente, o pedido e depois a linha, e `delete()` faz o contrário. Uma entidade que não é informada nunca é escrita, mesmo quando outra faz referência a ela: `$db->insert($order, ...$order->lines)`.
- As entidades de uma classe são inseridas com uma única instrução: `$db->insert(...$countries)` insere 1.000 entidades em poucos milissegundos.

Um id gerado pelo banco de dados pode ser declarado sem argumento no construtor, com a visibilidade assimétrica do PHP 8.4: ele pode ser lido em qualquer lugar, e apenas o Eyrie o atribui.

```php
#[Entity(table: 'countries')]
final class Country
{
    public private(set) int $id;

    public function __construct(public string $code, public string $name)
    {
    }
}
```

## Inserindo ou atualizando por uma chave única

`upsert()` insere as entidades cuja chave não está na tabela, e atualiza as linhas que a têm, com uma única instrução:

```php
$db->upsert(fn(Product $p) => $p->sku, ...$products);
// INSERT INTO "products" (...) VALUES (...), (...) ON CONFLICT ("sku") DO UPDATE SET "name" = EXCLUDED."name", ...

$db->upsert(fn(Price $p) => [$p->product, $p->currency], ...$prices);   // a key of several properties
```

`insertMissing()` recebe os mesmos argumentos e deixa inalteradas as linhas que existem.

- A chave é a chave primária, ou um `#[Unique]` da entidade: o banco de dados encontra a linha pelo seu índice único. Um `#[Unique(where: ...)]` parcial funciona no PostgreSQL e no SQLite.
- Toda coluna que `insert()` gravaria é atualizada, exceto a chave e a chave primária. Após a chamada, cada entidade tem a chave primária e os valores calculados da sua linha, tenha ela sido inserida ou atualizada.
- Uma propriedade não inicializada mantém o valor da linha existente. A coluna dela deve ter um valor padrão ou aceitar `null`: o banco de dados verifica a linha que inseriria, mesmo quando atualiza outra.
- Duas entidades com a mesma chave em uma chamada lançam uma exceção, antes que qualquer coisa seja enviada.
- Uma entidade com um `#[Version]` lança uma exceção: a versão da linha existente não pode ser verificada. Use `insert()` e `update()`.
- Uma entidade com um `#[SoftDelete]` lança uma exceção: uma linha excluída teria a chave, e nenhuma consulta a retornaria. Use `insert()` e `update()`, ou `restore()`.
- A chave de uma entidade com um [`#[Tenant]`](queries.md#soft-delete-e-tenants) deve contê-lo.
- O MySQL e o MariaDB atualizam a linha que tem o mesmo valor para qualquer chave única da tabela, não apenas a informada. Quando a entidade tem outra chave única, ou informa sua chave primária, `upsert()` lança uma exceção em vez disso. O MySQL não retorna chaves: uma segunda consulta as lê. Todas as entidades de uma chamada são gravadas em uma única transação.

Uma linha excluída também pode ser mantida e ocultada das consultas: veja [soft delete](queries.md#soft-delete-e-tenants).

## Referenciando uma entidade sem carregá-la

`reference()` fornece uma entidade da qual só se conhece a chave primária, para gravar uma relação ou excluir uma linha:

```php
$customer = $db->reference(Customer::class, 5);   // no query
$db->insert(new Order($customer, amount: 120));
$db->delete($db->reference(Order::class, 42));
```

Ler outra propriedade de uma referência, ou atualizá-la, lança uma exceção: nada é carregado sem você saber. Uma chave que não existe é recusada pela chave estrangeira do banco de dados.

## Ligando entidades

As linhas da tabela de ligação de uma relação many-to-many são adicionadas com `link()` e removidas com `unlink()`:

```php
$db->link($user, fn(User $u) => $u->tags, $math, $compiler);   // INSERT INTO "user_tags" ...
$db->unlink($user, fn(User $u) => $u->tags, $math);            // DELETE FROM "user_tags" ...
```

Ambos retornam o número de linhas. Uma ligação que já existe é mantida, desde que a tabela tenha uma chave primária ou uma restrição de unicidade nas suas duas colunas. A propriedade `$user->tags` não é alterada.

## Alterando muitas linhas de uma vez

`delete()` e `update()` em uma consulta alteram todas as linhas correspondentes com uma única instrução, sem carregar as entidades:

```php
$deleted = $db->from(Order::class)->where(fn(Order $o) => $o->amount < 50)->delete();

$updated = $db->from(User::class)
    ->where(fn(User $u) => $u->status === UserStatus::Active)
    ->update(fn(User $u) => ['age' => $u->age + 1, 'status' => UserStatus::Pending]);
```

Ambos retornam o número de linhas. O filtro pode navegar por relações e usar `orderBy()`, `take()` e `skip()`: as linhas são então selecionadas pela chave primária em uma subconsulta. Os novos valores só podem ser calculados a partir das colunas da própria entidade.

## Rastreando alterações

`track()` tira um snapshot das entidades fornecidas. Em seguida, `save()` grava apenas as colunas que mudaram:

```php
$changes = $db->track($user);
$user->nickname = 'ada';
$changes->save();            // UPDATE "users" SET "nickname" = ? WHERE "id" = ?
```

Apenas as entidades passadas para `track()` são comparadas. Uma entidade que não é mais usada é esquecida, então nada se acumula no modo worker.

## Detectando alterações concorrentes

Duas requisições podem carregar a mesma entidade e depois alterá-la: a segunda gravação apagaria a primeira. Uma propriedade `int` com `#[Version]` impede isso:

```php
#[Entity(table: 'profiles')]
final class Profile
{
    public private(set) int $id;

    #[Version]
    public private(set) int $version;

    // ...
}

$db->update($profile);   // UPDATE "profiles" SET ..., "version" = 4 WHERE "id" = ? AND "version" = 3
```

Cada gravação incrementa a versão. Quando a linha foi alterada ou excluída desde que a entidade foi carregada, `update()`, `delete()` e `save()` lançam uma `Eyrie\Exception\StaleEntityException`, cuja propriedade `$entity` é a entidade recusada: carregue-a novamente e aplique a alteração outra vez. Um `update()` em uma consulta também incrementa a versão, sem verificá-la. Após o rollback de uma transação, carregue novamente suas entidades: a versão delas não corresponde mais.

## Transações

```php
$order = $db->transaction(function (Database $db) use ($user): Order {
    $order = new Order($user, 120, new \DateTimeImmutable());
    $db->insert($order);
    $db->from(User::class)->where(fn(User $u) => $u->id === $user->id)->update(fn(User $u) => ['status' => UserStatus::Active]);

    return $order;
});
```

A transação é confirmada (commit) quando a closure retorna, e revertida (rollback) quando ela lança uma exceção. Uma transação dentro de outra usa um savepoint: apenas as suas próprias alterações são revertidas.
