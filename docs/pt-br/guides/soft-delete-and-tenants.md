---
title: Soft delete e tenants
description: Oculte as linhas excluídas e restrinja cada tenant às suas próprias linhas, em todas as consultas e em todas as gravações.
source_blob: 61c028e1bae8
---

Dois atributos de mapeamento ocultam linhas de todas as consultas de uma entidade e verificam as gravações dela:

- `#[SoftDelete]` marca uma linha como excluída com uma data, em vez de removê-la.
- `#[Tenant]` restringe uma consulta ou uma gravação às linhas de um tenant, como o cliente de uma aplicação SaaS.

O próprio Eyrie os aplica, também nos joins e nas subconsultas que chegam à entidade. Eles não podem ser esquecidos em uma consulta, como poderia acontecer com uma condição copiada em cada `where()`. Os [filtros](queries.md#filtros-para-todas-as-consultas) cobrem as outras condições que todas as consultas devem ter.

Os exemplos desta página usam estas duas entidades:

```php
use Eyrie\Database;
use Eyrie\Mapping\Entity;
use Eyrie\Mapping\SoftDelete;
use Eyrie\Mapping\Tenant;

#[Entity(table: 'customers')]
final class Customer
{
    public int $id;
    public string $name;
}

#[Entity(table: 'invoices')]
final class Invoice
{
    public int $id;
    public int $total;

    #[Tenant]
    public Customer $tenant;                         // column tenant_id

    #[SoftDelete]
    public ?\DateTimeImmutable $deletedAt = null;    // column deleted_at
}
```

Uma entidade pode ter um dos dois atributos, ambos, ou nenhum. Os dois são descritos na [referência do mapeamento](../api/mapping.md#softdelete).

## Soft delete

`#[SoftDelete]` é colocado em uma propriedade `DateTimeImmutable` nullable. Uma linha está excluída quando sua coluna não é `NULL`.

### Leitura

As linhas excluídas ficam de fora:

- de todas as consultas da entidade: `toList()`, `first()`, `count()`, as agregações, `page()`, `groupBy()`;
- das coleções carregadas por `include()`, como `$c->invoices`;
- das subconsultas de `array_any()`, `array_all()` e `count()` em uma coleção, e das consultas de outra entidade escritas em uma closure (veja [Outras entidades](queries.md#outras-entidades)).

```php
$invoices = $db->from(Invoice::class)->toList();
// SELECT ... FROM "invoices" t0 WHERE t0."deleted_at" IS NULL AND ...
```

Uma entidade alcançada por uma relação many-to-one continua sendo lida quando está excluída, em uma condição, uma projeção ou `include()`. Uma linha excluída ainda existe, assim como a linha que faz referência a ela: ocultá-la tornaria `null` uma relação não nullable. Se `Customer` tivesse um `#[SoftDelete]`, uma fatura de um cliente excluído manteria seu cliente.

Dois métodos leem as linhas excluídas sob demanda:

```php
$db->from(Invoice::class)->withDeleted()->toList();   // the deleted rows too
$db->from(Invoice::class)->onlyDeleted()->toList();   // only the deleted rows
```

Eles se aplicam à entidade consultada. As coleções carregadas por `include()` e as subconsultas continuam deixando de fora suas linhas excluídas. Em uma entidade sem `#[SoftDelete]`, `withDeleted()` e `onlyDeleted()` lançam uma `Eyrie\Exception\LogicException`.

### Escrita

| Chamada | O que faz |
|---|---|
| `$db->softDelete(...$invoices)` | Escreve a data atual na coluna, pela chave primária, e a atribui a cada entidade |
| `$db->restore(...$invoices)` | Escreve `NULL` na coluna, e o atribui a cada entidade |
| `$query->softDelete()` | Escreve a data atual em todas as linhas correspondentes, em uma única instrução. Retorna o número de linhas |
| `$db->delete(...$invoices)`, `$query->delete()` | Executam um `DELETE`: as linhas são removidas, como em qualquer entidade |

```php
$db->softDelete($invoice);
$db->restore($invoice);

$db->from(Invoice::class)->where(fn(Invoice $i) => $i->total === 0)->softDelete();
```

Várias entidades passadas para `softDelete()` ou `restore()` são gravadas em uma única transação. Esses métodos lançam uma `Eyrie\Exception\LogicException` para uma entidade sem `#[SoftDelete]`, e uma `Eyrie\Exception\StaleEntityException` quando uma entidade com um `#[Version]` foi alterada desde que foi carregada.

Os `delete()`, `update()` e `softDelete()` em conjunto de uma consulta deixam de fora as linhas já excluídas, como qualquer consulta. Para eliminá-las definitivamente, adicione `withDeleted()`:

```php
$db->from(Invoice::class)
    ->withDeleted()
    ->where(fn(Invoice $i) => $i->deletedAt !== null && $i->deletedAt < new \DateTimeImmutable('-1 year'))
    ->delete();
```

`upsert()` **restaura** a linha excluída que tem a chave, pois a entidade informada não está excluída: uma importação traz de volta o que um usuário havia excluído. Uma entidade cuja data de exclusão está definida a grava. Com uma chave que deixa de fora as linhas excluídas, `#[Unique('sku', where: 'deleted_at IS NULL')]` no PostgreSQL e no SQLite, uma nova linha é inserida ao lado da excluída, e uma entidade excluída lança uma `Eyrie\Exception\LogicException`: cada chamada a inseriria de novo.

`insertMissing()` não altera nenhuma linha existente: ele recusa uma entidade com um `#[SoftDelete]`, com uma `Eyrie\Exception\LogicException`, a menos que a sua chave deixe de fora as linhas excluídas.

## Tenants

`#[Tenant]` é colocado em uma propriedade: uma relação many-to-one, como `public Customer $tenant`, ou uma coluna, como `public int $tenantId`. Todas as entidades com um `#[Tenant]` compartilham o mesmo tipo de tenant.

### Escolhendo o tenant

`forTenant()` retorna uma cópia do banco de dados que só vê as linhas de um tenant. `allTenants()` retorna uma cópia que vê as linhas de todos os tenants, para as páginas de administração e os comandos:

```php
$db = $db->forTenant($customer);
$db->from(Invoice::class)->toList();
// SELECT ... FROM "invoices" t0 WHERE ... AND t0."tenant_id" = ?

$admin = $db->allTenants();
```

O tenant passado para `forTenant()` pode ser:

- uma entidade, como o cliente da requisição;
- o valor da coluna do tenant: um `int`, uma `string`, um `BackedEnum`, ou um [objeto de valor](types.md#objetos-de-valor) armazenado como inteiro ou texto, como um `Uuid`.

Qualquer outro objeto lança uma `Eyrie\Exception\InvalidArgumentException`.

A cópia compartilha a conexão e a transação do banco de dados de onde vem, que permanece inalterado. Crie-a para cada requisição, a partir do usuário atual: um tenant guardado em um serviço compartilhado passaria para a próxima requisição no modo worker. Os guias do [Symfony](symfony.md#filtrando-pelo-usuário-atual) e do [Laravel](laravel.md#filtrando-pelo-usuário-atual) mostram onde.

### À prova de falhas

Uma consulta ou uma gravação em uma entidade com um `#[Tenant]` lança uma `Eyrie\Exception\LogicException` quando o banco de dados não tem nem `forTenant()` nem `allTenants()`:

```
Invoice has a #[Tenant]: choose it with forTenant(), or read every tenant with allTenants()
```

Um tenant esquecido é um erro, nunca as linhas de todos os tenants.

### Leitura

A condição sobre o tenant é adicionada:

- a todas as consultas da entidade, incluindo suas agregações, páginas e grupos;
- às coleções carregadas por `include()`, e às subconsultas de `array_any()`, `array_all()` e `count()`;
- às consultas de outra entidade escritas em uma closure;
- à cláusula `ON` dos joins de uma relação para uma entidade, também quando o caminho vem de `orderByPath()` ou `wherePath()`.

Quando os dados são consistentes, uma linha relacionada tem o mesmo tenant, e a condição do join não muda nada. Desde a 1.1, um join feito dentro de uma subconsulta, como `array_any($c->invoices, fn(Invoice $i) => $i->author->name === $name)`, também a recebe: uma consulta que lê ali uma entidade com um `#[Tenant]` precisa de `forTenant()` ou `allTenants()`, como qualquer outra.

Quando os dados não são consistentes, uma relação para uma linha de outro tenant é lida como `null`. O `include()` de uma relação que não pode ser nula lança então uma `Eyrie\Exception\LogicException` que a cita: corrija a chave estrangeira, ou leia a linha com `allTenants()`.

### Escrita

| Chamada | Regra |
|---|---|
| `insert()` | Atribui o tenant a uma entidade cuja propriedade de tenant não está inicializada. Uma entidade de outro tenant lança uma `Eyrie\Exception\LogicException` |
| `update()`, `delete()`, `softDelete()` de entidades | Só alteram uma linha do tenant. A linha de outro tenant fica inalterada, e a chamada lança uma `Eyrie\Exception\StaleEntityException`, como para uma entidade desatualizada |
| `$query->update()`, `$query->delete()`, `$query->softDelete()` | Adicionam a condição: só as linhas do tenant mudam |
| `link()`, `unlink()` | Recusam uma entidade ou um alvo de outro tenant com uma `Eyrie\Exception\LogicException`. Uma referência é verificada lendo sua linha |
| `upsert()`, `insertMissing()` | A chave deve conter a propriedade do tenant, para que a linha de outro tenant nunca seja atualizada. Caso contrário, eles lançam uma `Eyrie\Exception\LogicException` |

```php
$db = $db->forTenant($customer);

$invoice = new Invoice();
$invoice->total = 1200;
$db->insert($invoice);          // $invoice->tenant is now $customer
```

Com `allTenants()`, as gravações não são verificadas: as entidades fornecem seu próprio tenant.

Uma relação que pode ser nula para uma linha de outro tenant é lida como `null` por `include()`, e `update()` mantém a sua chave estrangeira. Use `track()` para atualizar um `clone` da entidade, ou uma recuperada de uma sessão: veja [Atualizando a cópia de uma entidade com uma relação oculta](queries.md#atualizando-a-cópia-de-uma-entidade-com-uma-relação-oculta).

### Esquema

Uma migração gerada (`eyrie:migrations:generate`) cria um índice na coluna do tenant e, depois, na coluna da data de exclusão, que toda consulta da entidade lê: `(tenant_id, deleted_at)`, ou uma delas quando a entidade tem um único atributo. Ele também atende a uma chave estrangeira para o tenant, e não é criado quando um índice já começa com essas colunas. Veja [Migrações](migrations.md).

Um `#[Unique]` de uma entidade com um `#[Tenant]` deveria conter a coluna do tenant: caso contrário, dois tenants não poderiam ter o mesmo valor. `eyrie:schema:check` avisa sobre um que não a contém.

## O que não é filtrado

O SQL puro (`fetchAll()`, `iterate()`, `execute()`), `call()` e `reference()` não são filtrados: o Eyrie não altera o SQL escrito à mão, e `reference()` não lê nenhuma linha. As linhas de [`fromSql()`](queries.md#entidades-a-partir-de-sql-puro) são filtradas, não as tabelas que o seu SQL lê.

No PostgreSQL, a [row-level security][rls] verifica uma condição no próprio banco de dados, também para o SQL bruto e os outros clientes. Por exemplo, com o tenant armazenado em uma configuração da transação:

```sql
ALTER TABLE invoices ENABLE ROW LEVEL SECURITY;
CREATE POLICY tenant_isolation ON invoices
    USING (tenant_id = current_setting('app.tenant_id')::int);
```

```php
$db->transaction(function (Database $db) use ($customer) {
    $db->fetchAll("SELECT set_config('app.tenant_id', ?, true)", [(string) $customer->id]);
    // the queries of this transaction only see the rows of this customer
});
```

O dono de uma tabela e os superusuários não estão sujeitos às políticas dela, a menos que a tabela tenha `FORCE ROW LEVEL SECURITY`: conecte a aplicação com outro role.

[rls]: https://www.postgresql.org/docs/current/ddl-rowsecurity.html
