---
title: Escrevendo dados
description: Insira, atualize e exclua entidades, altere muitas linhas de uma vez, rastreie alterações e use transações.
source_blob: 702457837f68
---

O Eyrie grava apenas o que você pede, quando você pede: não há nenhuma unit of work fazendo o flush de todas as entidades carregadas. Cada método desta página envia suas instruções imediatamente, e retorna quando o banco de dados respondeu.

Os exemplos usam as entidades `User`, `Order` e `Tag` de [Mapeando relações](relations.md#mapeando-relações), e `$db` é um `Eyrie\Database` ([Primeiros passos](../getting-started.md#criando-o-objeto-de-banco-de-dados)). `Country`, `Product`, `Stock` e `Profile` são definidas abaixo. As outras entidades, como `Customer`, `OrderLine` ou `Invoice`, são entidades comuns mapeadas da mesma forma: apenas o que importa nesta página é mostrado.

## Inserindo, atualizando e excluindo entidades

```php
use Eyrie\Database;
use Eyrie\Mapping\Entity;

$country = new Country('FR', 'France');
$db->insert($country);       // INSERT ... RETURNING "id"
echo $country->id;           // assigned by the database

$user->email = 'ada@example.com';
$db->update($user);          // UPDATE "users" SET ... WHERE "id" = ?

$db->delete($user);          // DELETE FROM "users" WHERE "id" = ?
```

`insert()`, `update()` e `delete()` recebem uma ou várias entidades.

- Apenas as propriedades inicializadas são gravadas. Uma propriedade deixada não inicializada mantém o valor padrão do banco de dados na inserção e não é alterada na atualização.
- Uma relação many-to-one é gravada como sua chave estrangeira, a partir da chave primária da entidade relacionada. Essa entidade deve ser inserida antes, ou na mesma chamada.
- As coleções não são gravadas: insira ou atualize cada entidade de uma coleção separadamente.
- A ordem dos argumentos não importa: `$db->insert($line, $order, $customer)` insere o cliente, o pedido e depois a linha, e `delete()` faz o contrário. Uma entidade que não é informada nunca é gravada, mesmo quando outra faz referência a ela: `$db->insert($order, ...$order->lines)`.
- As entidades de uma classe são inseridas com uma única instrução: `$db->insert(...$countries)` insere 1.000 entidades em poucos milissegundos.
- `update()` grava todas as colunas inicializadas, tenham elas mudado ou não. Para gravar apenas as colunas que mudaram, veja [Rastreando alterações](#rastreando-alterações).
- Uma relação que `include()` leu como `null` porque um filtro ou o tenant oculta a sua entidade mantém a sua chave estrangeira. Isso não vale para um `clone`, nem para uma entidade recuperada de uma sessão ou de um cache: `update()` apaga a chave estrangeira, a menos que a cópia seja [rastreada](queries.md#atualizando-a-cópia-de-uma-entidade-com-uma-relação-oculta).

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

### Tudo ou nada

Quando uma chamada recebe várias entidades, suas instruções são executadas em uma única transação: ou todas as entidades são gravadas, ou nenhuma. Isso se aplica a `insert()`, `update()`, `delete()`, `softDelete()`, `restore()` e `Tracker::save()`. Dentro de uma [transação](#transações) sua, a chamada usa um savepoint, para que uma falha reverta apenas as instruções dessa chamada.

Uma chamada com uma única entidade executa sua instrução sem transação: uma única instrução já é atômica.

Após uma falha, o Eyrie restaura as propriedades que as gravações revertidas tinham alterado, como uma versão ou uma data de exclusão: as entidades podem ser gravadas novamente. Uma entidade inserida antes da falha mantém a chave primária que o banco de dados lhe deu, embora o banco de dados a tenha revertido: crie as entidades novamente, ou carregue-as de novo, antes de inseri-las outra vez.

Várias chamadas não são agrupadas: se uma segunda chamada falhar, a primeira continua gravada. Para agrupar chamadas diferentes, execute-as em [`$db->transaction()`](#transações).

### Uma linha que não existe mais

`update()` e `delete()` encontram a linha pela sua chave primária. Quando nenhuma linha tem essa chave, porque outra requisição a excluiu, nada é gravado e nenhum erro é lançado.

Dois casos lançam uma `Eyrie\Exception\StaleEntityException` em vez disso:

- a entidade tem um [`#[Version]`](#detectando-alterações-concorrentes): essa é a forma de detectar a alteração;
- a entidade tem um [`#[Tenant]`](soft-delete-and-tenants.md#tenants), o banco de dados recebeu um tenant com `forTenant()`, e a linha não existe ou pertence a outro tenant.

### Erros do banco de dados

O banco de dados verifica suas próprias restrições. Um valor duplicado de uma chave primária ou de um índice único, uma chave estrangeira que não referencia nenhuma linha (ou uma linha ainda referenciada, na exclusão), ou um `null` em uma coluna `NOT NULL` lança a `\PDOException` do PDO, com o SQLSTATE do banco de dados em `getCode()` (como `23505` para uma chave duplicada no PostgreSQL, `23000` no MySQL e no MariaDB). Veja [Erros e solução de problemas](errors.md).

## Inserindo ou atualizando por uma chave única

`upsert()` insere as entidades cuja chave não está na tabela, e atualiza as linhas que a têm, com uma única instrução:

```php
use Eyrie\Mapping\Entity;
use Eyrie\Mapping\Unique;

#[Entity(table: 'products')]
#[Unique('sku')]
final class Product
{
    public private(set) int $id;

    public function __construct(public string $sku, public string $name, public int $price)
    {
    }
}

#[Entity(table: 'stocks')]
#[Unique('product', 'warehouse')]
final class Stock
{
    public private(set) int $id;

    public function __construct(public Product $product, public string $warehouse, public int $quantity)
    {
    }
}

$db->upsert(fn(Product $p) => $p->sku, ...$products);
// INSERT INTO "products" (...) VALUES (...), (...) ON CONFLICT ("sku") DO UPDATE SET "name" = EXCLUDED."name", ...

$db->upsert(fn(Stock $s) => [$s->product, $s->warehouse], ...$stocks);   // a key of several properties
```

`insertMissing()` recebe os mesmos argumentos e deixa inalteradas as linhas que existem.

- A chave é a chave primária, ou um `#[Unique]` da entidade: o banco de dados encontra a linha pelo seu índice único. Um `#[Unique(where: ...)]` parcial funciona no PostgreSQL e no SQLite. Outra chave lança uma `Eyrie\Exception\LogicException`.
- Toda coluna que `insert()` gravaria é atualizada, exceto a chave e a chave primária. Após a chamada, cada entidade tem a chave primária e os valores calculados da sua linha, tenha ela sido inserida ou atualizada.
- Com um [`#[SoftDelete]`](soft-delete-and-tenants.md#soft-delete), `upsert()` restaura a linha excluída que tem a chave: uma importação traz de volta o que um usuário havia excluído.
- Uma propriedade não inicializada mantém o valor da linha existente. A coluna dela deve ter um valor padrão ou aceitar `null`: o banco de dados verifica a linha que inseriria, mesmo quando atualiza outra.
- As entidades de uma chamada são gravadas em uma única transação, mesmo quando há apenas uma: todas ou nenhuma. Uma chamada sem entidades não faz nada.

Algumas chamadas são recusadas antes que qualquer coisa seja enviada ao banco de dados:

| Chamada | Exceção |
|---|---|
| Entidades de classes diferentes: uma chamada recebe uma única classe | `Eyrie\Exception\InvalidArgumentException` |
| Duas entidades com a mesma chave em uma chamada | `Eyrie\Exception\InvalidArgumentException` |
| Uma entidade com um `#[Version]`: a versão da linha existente não pode ser verificada. Use `insert()` e `update()` | `Eyrie\Exception\LogicException` |
| Com `insertMissing()`, uma entidade com um `#[SoftDelete]`, a menos que o `#[Unique]` deixe de fora as linhas excluídas: uma linha excluída teria a chave, e nenhuma consulta a retornaria | `Eyrie\Exception\LogicException` |
| Com um `#[Unique]` que deixa de fora as linhas excluídas, uma entidade cuja data de exclusão está definida: cada chamada a inseriria de novo | `Eyrie\Exception\LogicException` |
| Uma entidade com um [`#[Tenant]`](soft-delete-and-tenants.md#tenants) cuja chave não contém a propriedade do tenant | `Eyrie\Exception\LogicException` |
| No MySQL e no MariaDB, uma entidade com outra chave única, ou que informa sua chave primária (veja abaixo) | `Eyrie\Exception\LogicException` |

O MySQL e o MariaDB atualizam a linha que tem o mesmo valor para qualquer chave única da tabela, não apenas a informada: é por isso que `upsert()` recusa ali uma entidade que tem outra chave única. O MySQL não retorna chaves: uma segunda consulta as lê.

## Excluindo entidades com soft delete

Uma entidade com uma propriedade `#[SoftDelete]` pode ser marcada como excluída, e ocultada das consultas, em vez de ser excluída:

```php
$db->softDelete($invoice);   // UPDATE "invoices" SET "deleted_at" = ? WHERE "id" = ?
$db->restore($invoice);      // UPDATE "invoices" SET "deleted_at" = NULL WHERE "id" = ?
```

Ambos recebem uma ou várias entidades, e lançam uma `Eyrie\Exception\LogicException` para uma entidade sem `#[SoftDelete]`. `delete()` continua excluindo a linha. O mapeamento, as consultas e o `softDelete()` em conjunto são descritos em [Soft delete](soft-delete-and-tenants.md#soft-delete).

## Referenciando uma entidade sem carregá-la

`reference()` fornece uma entidade da qual só se conhece a chave primária, para gravar uma relação ou excluir uma linha:

```php
$customer = $db->reference(Customer::class, 5);   // no query
$db->insert(new Order($customer, amount: 120));
$db->delete($db->reference(Order::class, 42));

$line = $db->reference(OrderLine::class, ['order' => 42, 'product' => 7]);   // a composite key, by property
```

- Ler outra propriedade que não seja a chave primária lança uma `Eyrie\Exception\LogicException`: `This Customer is a reference: only its primary key is known, load it to read the rest`. Nada é carregado sem você saber.
- Uma chave composta é informada como um array, por propriedade. Um único valor para uma chave composta, ou um valor ausente, lança uma `Eyrie\Exception\InvalidArgumentException`.
- Uma chave que não existe não é verificada por `reference()`: a chave estrangeira do banco de dados a recusa quando a relação é gravada (uma `\PDOException`).

## Ligando entidades

As linhas da tabela de ligação de uma relação many-to-many são adicionadas com `link()` e removidas com `unlink()`:

```php
$db->link($user, fn(User $u) => $u->tags, $math, $compiler);   // INSERT INTO "user_tags" ...
$db->unlink($user, fn(User $u) => $u->tags, $math);            // DELETE FROM "user_tags" ...
```

Ambos retornam o número de linhas adicionadas ou removidas. Uma ligação que já existe é mantida, desde que a tabela tenha uma chave primária ou uma restrição de unicidade nas suas duas colunas. A propriedade `$user->tags` não é alterada, e as próprias entidades ligadas não são inseridas nem excluídas.

- Uma closure que não nomeia uma propriedade many-to-many da entidade lança uma `Eyrie\Exception\LogicException`.
- Um alvo que não é da classe da relação lança uma `Eyrie\Exception\InvalidArgumentException`.
- Com [`forTenant()`](soft-delete-and-tenants.md#tenants), uma entidade ou um alvo de outro tenant lança uma `Eyrie\Exception\LogicException`.

## Alterando muitas linhas de uma vez

`delete()` e `update()` em uma consulta alteram todas as linhas correspondentes com uma única instrução, sem carregar as entidades:

```php
$deleted = $db->from(Order::class)->where(fn(Order $o) => $o->amount < 50)->delete();

$updated = $db->from(User::class)
    ->where(fn(User $u) => $u->status === UserStatus::Active)
    ->update(fn(User $u) => ['age' => $u->age + 1, 'status' => UserStatus::Pending]);
```

- Ambos retornam o número de linhas.
- As chaves do array retornado pela closure de `update()` são nomes de propriedades, e não nomes de colunas: `'createdAt'`, e não `'created_at'`.
- Os novos valores só podem ser calculados a partir das colunas da própria entidade.
- O filtro pode navegar por relações e usar `orderBy()`, `take()` e `skip()`: as linhas são então selecionadas pela chave primária em uma subconsulta.
- As linhas que uma consulta não retorna também não são alteradas: linhas ocultadas por um `#[SoftDelete]` (use `withDeleted()` para incluí-las), linhas de outro tenant e linhas excluídas por um [filtro](queries.md#filtros-para-todas-as-consultas). Veja [Soft delete](soft-delete-and-tenants.md#soft-delete).
- Em uma entidade com um `#[Version]`, `update()` incrementa a versão de cada linha, sem verificá-la.
- As entidades carregadas não são alteradas: carregue-as novamente para ver os novos valores.

## Rastreando alterações

`track()` tira um snapshot das entidades fornecidas. Em seguida, `save()` grava apenas as colunas que mudaram:

```php
$changes = $db->track($user);
$user->nickname = 'ada';
$changes->save();            // UPDATE "users" SET "nickname" = ? WHERE "id" = ?
```

- `save()` executa um `UPDATE` para cada entidade que mudou, todos em uma única transação: todas as alterações são gravadas, ou nenhuma. Ele retorna o número de entidades atualizadas. Uma entidade sem alterações não envia nada.
- Após `save()`, os snapshots contêm os valores gravados: um segundo `save()` sem novas alterações não grava nada.
- `save()` lança uma `Eyrie\Exception\StaleEntityException` quando uma entidade com um `#[Version]` foi alterada ou excluída desde que foi carregada, e uma `\PDOException` quando o banco de dados recusa um valor.
- Apenas as entidades passadas para `track()` são comparadas. Para adicionar entidades depois, como uma inserida após a criação do tracker, chame `track()` no próprio tracker:

```php
$changes = $db->track($order);
$line = new OrderLine($order, $product, quantity: 2);
$db->insert($line);
$changes->track($line);

$line->quantity = 3;
$order->status = OrderStatus::Paid;
$changes->save();            // 2: two UPDATE statements, in one transaction
```

Uma entidade que não é mais usada em outro lugar é esquecida pelo tracker, então nada se acumula no modo worker.

## Detectando alterações concorrentes

Duas requisições podem carregar a mesma entidade e depois alterá-la: a segunda gravação apagaria a primeira. Uma propriedade `int` com `#[Version]` impede isso:

```php
use Eyrie\Mapping\Entity;
use Eyrie\Mapping\Version;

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

- A propriedade deve ser um `int` não nullable. Outro tipo lança uma `Eyrie\Exception\MappingException` quando a entidade é usada pela primeira vez.
- `insert()` define como `1` uma versão não inicializada.
- Cada `update()`, `softDelete()`, `restore()` e `save()` incrementa a versão.
- Quando a linha foi alterada ou excluída desde que a entidade foi carregada, `update()`, `delete()`, `softDelete()`, `restore()` e `save()` lançam uma `Eyrie\Exception\StaleEntityException`. Sua propriedade pública `$entity` é a entidade recusada: carregue-a novamente e aplique a alteração outra vez, ou mostre o conflito ao usuário.

```php
use Eyrie\Exception\StaleEntityException;

try {
    $db->update($profile);
} catch (StaleEntityException $e) {
    $fresh = $db->from(Profile::class)->where(fn(Profile $p) => $p->id === $e->entity->id)->first();
    // null when the row was deleted; otherwise, apply the change to $fresh and update it
}
```

Um `update()` em uma consulta também incrementa a versão, sem verificá-la. Após o rollback de uma transação, carregue novamente suas entidades: a versão delas não corresponde mais ao banco de dados.

## Transações

`transaction()` executa uma closure em uma transação. A closure recebe o banco de dados, e seu valor de retorno é retornado por `transaction()`:

```php
use Eyrie\Database;

$order = $db->transaction(function (Database $db) use ($user): Order {
    $order = new Order($user, 120, new \DateTimeImmutable());
    $db->insert($order);
    $db->from(User::class)->where(fn(User $u) => $u->id === $user->id)->update(fn(User $u) => ['status' => UserStatus::Active]);

    return $order;
});
```

- A transação é confirmada (commit) quando a closure retorna, e revertida (rollback) quando ela lança uma exceção. A exceção é então lançada novamente por `transaction()`.
- Uma transação dentro de outra usa um savepoint: quando a closure interna lança uma exceção, apenas as suas próprias alterações são revertidas, e a transação externa pode continuar se a exceção for capturada.
- Use `$db->transaction()` em vez de `$db->pdo->beginTransaction()`: o Eyrie não contabiliza uma transação iniciada no PDO: ele não detectaria um deadlock no MySQL e no MariaDB (veja abaixo), e após uma conexão perdida ele poderia abrir uma nova no meio da sua transação, cujas primeiras instruções foram revertidas pelo servidor.
- O SQL bruto de `execute()` e `fetchAll()` é executado na mesma transação.

### Deadlocks no MySQL e no MariaDB

Quando duas transações esperam uma pela outra, o banco de dados cancela uma delas. O MySQL e o MariaDB revertem então a transação inteira, e não apenas a instrução que falhou: o que foi executado antes é perdido, e não é possível voltar a um savepoint.

A instrução que falhou lança uma `Eyrie\Exception\TransactionCancelledException` (`The database cancelled the transaction after a deadlock: run it again from its beginning`). Ela estende `\PDOException`, com o SQLSTATE `40001` do banco de dados. Se o seu código a captura dentro da transação e continua, a próxima instrução, ou o commit, a lança novamente em vez de gravar o resto sem o início. Execute a transação inteira novamente:

```php
use Eyrie\Database;
use Eyrie\Exception\TransactionCancelledException;

function transfer(Database $db, int $from, int $to, int $amount): void
{
    for ($attempt = 1; ; ++$attempt) {
        try {
            $db->transaction(function (Database $db) use ($from, $to, $amount): void {
                $db->execute('UPDATE accounts SET balance = balance - ? WHERE id = ?', [$amount, $from]);
                $db->execute('UPDATE accounts SET balance = balance + ? WHERE id = ?', [$amount, $to]);
            });

            return;
        } catch (TransactionCancelledException $e) {
            if (3 === $attempt) {
                throw $e;
            }
        }
    }
}
```

Só tente novamente um código cujos efeitos estejam todos no banco de dados: um e-mail enviado de dentro da closure seria enviado outra vez.
