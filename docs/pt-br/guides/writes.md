---
title: Escrevendo dados
description: Insira, atualize e exclua entidades, altere muitas linhas de uma vez, rastreie alterações e use transações.
source_blob: 58f0eedbd9e4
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
- Uma relação many-to-one é gravada como sua chave estrangeira, a partir da chave primária da entidade relacionada. Essa entidade deve ser inserida antes.
- As coleções não são gravadas: insira ou atualize cada entidade de uma coleção separadamente.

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
