---
title: Funções e triggers
description: Manter as funções, os procedimentos e os triggers do PostgreSQL com o código, e usá-los a partir das entidades e das consultas.
source_blob: 2eed3e1d904f
---

Algumas regras são mais bem garantidas pelo banco de dados, como um total que deve estar correto, seja quem for que grave a linha. O Eyrie mantém o SQL delas no seu projeto, acompanha suas alterações nas migrações e permite que as entidades e as closures as usem.

Esta página mostra o SQL do PostgreSQL. [No MySQL](mysql.md#funções-procedimentos-e-triggers), os arquivos são escritos de outra forma; o SQLite não tem código armazenado.

## Funções e procedimentos

Escreva cada um em um arquivo `.sql` do diretório `database/` (`functions` na configuração), com `CREATE OR REPLACE`:

```sql
-- database/set_line_total.sql
CREATE OR REPLACE FUNCTION set_line_total() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    NEW.total := NEW.unit_price * NEW.quantity;
    RETURN NEW;
END $$;
```

`eyrie:migrations:generate` executa esses arquivos em uma transação que ele cancela, e pergunta ao PostgreSQL o que mudou: uma nova função, ou outro corpo, vai para a próxima migração. `eyrie:schema:check` faz o mesmo na CI. Um arquivo pode usar a função de outro, quaisquer que sejam seus nomes. Não execute esses comandos em um banco de produção sob carga: eles bloqueiam por um momento as tabelas dos triggers.

Quando o arquivo de uma função desaparece, a próxima migração propõe removê-la, como comentário. `ignored_functions` lista as que devem ser mantidas.

## Triggers

Um trigger é declarado na sua entidade, e sua função é escrita em um arquivo:

```php
#[Entity(table: 'order_lines')]
#[Trigger(before: ['insert', 'update'], function: 'set_line_total')]
final class OrderLine
{
    public private(set) int $id;

    #[Generated]
    public private(set) int $total;

    public function __construct(public int $unitPrice, public int $quantity)
    {
    }
}

$db->insert($line);
echo $line->total;   // computed by the trigger
```

| Opção | Significado |
|---|---|
| `before`, `after` | As operações: `insert`, `update`, `delete`, `truncate` |
| `function` | A função a executar |
| `name` | O nome do trigger, por padrão o da função |
| `when` | Uma condição SQL, como `'NEW.price <> OLD.price'` |
| `each` | `row`, por padrão, ou `statement` |

Os triggers exigem o PostgreSQL 14 ou posterior. Uma nova versão de uma função não recalcula as linhas existentes: adicione um `UPDATE` à migração se for necessário.

## Valores calculados pelo banco de dados

Uma propriedade com `#[Generated]` nunca é gravada. Ela é lida novamente após cada `insert()`, `update()` e `save()`, sem outra consulta.

Para um cálculo na mesma linha, nenhum trigger é necessário: `#[Generated('unit_price * quantity')]` cria uma coluna calculada pelo PostgreSQL. Apenas o trabalho de um trigger `before` é lido novamente: recarregue a entidade depois de um trigger `after` que a altere.

## Funções nas closures

Um método estático ou uma função com `#[SqlFunction]` representa uma função do banco de dados. Sua assinatura fornece os tipos:

```php
final class Text
{
    #[SqlFunction('similarity')]
    public static function similarity(string $a, string $b): float
    {
        throw new \LogicException('Only available in a query');
    }

    #[SqlFunction(expression: '{0} ILIKE {1}')]
    public static function like(string $text, string $pattern): bool
    {
        throw new \LogicException('Only available in a query');
    }
}

$db->from(Product::class)->where(fn(Product $p) => Text::similarity($p->name, $search) > 0.4);
```

Uma consulta nunca chama o corpo PHP: ele pode lançar uma exceção, ou fazer o mesmo cálculo, para as closures que você também usa em entidades carregadas. `expression` cobre os operadores, com os argumentos por posição.

## Procedimentos

`call()` executa um procedimento e retorna seus parâmetros `OUT` e `INOUT` pelo nome:

```php
$result = $db->call('close_month', 2026, 3);          // CALL close_month(?, ?)
$result = $db->call('close_month', year: 2026, month: 3);
```

## Funções que retornam linhas

Uma função que retorna as linhas de uma tabela (`RETURNS SETOF customers`) é consultada como a tabela:

```php
$db->from(Customer::class, function: 'inactive_customers', arguments: [$since])
    ->where(fn(Customer $c) => $c->phone !== null)
    ->toList();                                       // FROM inactive_customers(?) t0
```

## Quando usar um trigger

Um trigger deixa mais lenta cada gravação da sua tabela, e os testes PHP não veem sua lógica. Reserve-o para a integridade dos dados e mantenha as regras da aplicação em PHP.
