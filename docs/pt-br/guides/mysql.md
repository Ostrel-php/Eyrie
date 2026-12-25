---
title: MySQL e MariaDB
description: "Usar o Eyrie no MySQL 8.4 ou no MariaDB 10.11, ou posterior: conexão, textos, datas, migrações, triggers e procedimentos."
source_blob: 4df15257f1bd
---

O Eyrie funciona no MySQL 8.4 ou posterior, e no MariaDB 10.11 ou posterior, com a extensão `pdo_mysql`. As entidades e as closures são as mesmas do PostgreSQL, e significam o mesmo:

```php
use Eyrie\Database;

$pdo = \PDO::connect('mysql:host=localhost;dbname=app;charset=utf8mb4', 'app', 'secret', [
    \Pdo\Mysql::ATTR_FOUND_ROWS => true,
    \Pdo\Mysql::ATTR_MULTI_STATEMENTS => false,
]);
$db = new Database($pdo, __DIR__.'/var/eyrie');
```

- **`charset=utf8mb4`** é obrigatório: o Eyrie recusa uma conexão com outro conjunto de caracteres, com uma `Eyrie\Exception\LogicException`.
- **`ATTR_FOUND_ROWS`** faz `update()` retornar o número de linhas encontradas, como no PostgreSQL, e não apenas o das linhas cujos valores mudam.
- **`ATTR_MULTI_STATEMENTS => false`** é recomendado: com várias instruções em um mesmo texto, o PDO relataria apenas os erros da primeira.

Essas configurações só importam sem framework. O bundle [Symfony](symfony.md) e o service provider [Laravel](laravel.md) já abrem a conexão com `charset=utf8mb4`, `ATTR_FOUND_ROWS` e `ATTR_MULTI_STATEMENTS => false`: veja [Opções PDO definidas pelas integrações](configuration.md#opções-pdo-definidas-pelas-integrações).

Quando uma closure abre a conexão, informe o driver. Sem ele, a closure é lida como uma conexão PostgreSQL, e a primeira instrução lança `Eyrie\Exception\LogicException`:

```php
$db = new Database(fn() => \PDO::connect('mysql:...'), __DIR__.'/var/eyrie', driver: 'mysql');
```

Em um framework, tudo isso vem da configuração: uma URL `mysql://app:secret@localhost:3306/app` para o [Symfony](symfony.md), uma conexão `mysql` para o [Laravel](laravel.md). A query string de uma URL é ignorada: `?charset=` não tem efeito, já que as integrações sempre usam `utf8mb4`.

O Eyrie altera a sessão da sua conexão: modo estrito, UTC, e nomes entre aspas duplas, como no SQL padrão. Não compartilhe essa conexão com código que escreve textos entre aspas duplas.

**Para o MariaDB,** informe o driver `mariadb`: no construtor, em uma URL `mariadb://`, ou com uma conexão `mariadb` do Laravel. Uma URL `mysql://` que contém `serverVersion=11.8.10-MariaDB`, como para o Doctrine, também funciona. O Eyrie lança uma exceção quando o servidor não é o que o driver indica: `Eyrie\Exception\InvalidArgumentException` no construtor para um objeto `PDO`, `Eyrie\Exception\LogicException` na primeira instrução para uma closure.

## Os textos

Por padrão, o MySQL ignora maiúsculas e acentos: `'ada' = 'ÀDA'`. As tabelas criadas pelo Eyrie comparam os textos exatamente, como o PHP, com a collation `utf8mb4_0900_bin`, ou `utf8mb4_nopad_bin` no MariaDB. Isso vale também para os grupos e as restrições de unicidade.

Uma `string` é um `LONGTEXT`. Em uma chave, um índice, uma restrição de unicidade ou uma chave estrangeira, é um `VARCHAR(255)`, porque o MySQL só indexa um texto de tamanho limitado. `#[Column]` define outro tamanho:

```php
#[Entity(table: 'customers')]
#[Index('name')]
final class Customer
{
    public private(set) int $id;

    public string $name;                                             // VARCHAR(255): indexada

    #[Unique, Column(type: 'VARCHAR(100)')]
    public string $email;                                            // VARCHAR(100)

    #[Column(type: 'VARCHAR(50) COLLATE utf8mb4_unicode_ci')]
    public string $city;                                             // ignora maiúsculas e acentos

    public string $notes;                                            // LONGTEXT
}
```

Um texto mais longo é recusado, nunca cortado. Para `#[Index(expression: 'lower(email)')]`, dê à coluna um tipo `VARCHAR`.

## O que difere do PostgreSQL

- **As datas** são colunas `DATETIME(6)` em UTC. Escreva-as assim se você inserir linhas sem o Eyrie.
- **Os fusos horários:** `format()`, `modify()` e `setTimezone()` precisam dos fusos horários do servidor quando o do PHP não é UTC. Carregue-os uma vez, com `mariadb-tzinfo-to-sql` no MariaDB:

```bash
mysql_tzinfo_to_sql /usr/share/zoneinfo | mysql --user=root --password mysql
```

- **Um número comparado com um texto:** o MySQL sozinho considera `'1abc'` igual a `1`, e `'abc'` igual a `0`. O Eyrie compara os textos, e recusa um texto que não é um número para uma coluna de números.
- **As chaves:** uma chave calculada por um valor padrão, como `(UUID())`, não pode ser lida de volta. Defina-a no PHP.
- **`#[Generated]`:** os valores são lidos de volta com uma consulta a mais para cada entidade.
- **As chaves estrangeiras** são verificadas imediatamente, e não no fim da transação. Insira duas entidades que se referem uma à outra uma sem a outra e, depois, atualize.
- **`foreach` em uma consulta:** o driver mantém todo o resultado em memória, cerca de 5 MB para 100.000 linhas de três colunas.
- **Uma divisão por zero** resulta em `null` em uma consulta, enquanto o PostgreSQL lança um erro.
- **JSON:** `->>` exige outra sintaxe em [`#[SqlFunction]`](types.md#json):

```php
#[SqlFunction(expression: "JSON_UNQUOTE(JSON_EXTRACT({0}, CONCAT('$.', {1})))")]
public static function text(array $json, string $key): ?string
```

`from(function: ...)` e as opções `where` e `using` de um índice são recusados.

## O que difere no MariaDB

- **Os valores calculados:** as chaves e os valores de `#[Generated]` são retornados pelo próprio `insert()`, também para uma chave como `(UUID())`.
- **Os índices:** um índice sobre uma expressão não existe. Dê a expressão a uma propriedade, `#[Generated('lower(email)')]`, e indexe essa propriedade.
- **`forUpdate()` e `forShare()`** bloqueiam também as linhas lidas através de `include()` ou de uma relação. `forShare()` é escrito `LOCK IN SHARE MODE`.
- **O JSON** é guardado como um texto, com a ordem das suas chaves. Mesmo assim, dois valores são comparados sem essa ordem.

## Alterando as tabelas

As [migrações](migrations.md) são geradas e verificadas como no PostgreSQL, com estas diferenças:

- **Uma migração que falha não é cancelada:** o MySQL faz commit depois de cada `CREATE` e `ALTER`. `eyrie:migrations:status` a mostra como `failed`. Corrija o arquivo a partir da instrução que falhou e, em seguida, execute `eyrie:migrations:run`: ele continua dali.
- **Em tabelas existentes,** os tipos que contêm os mesmos valores são mantidos, como `INT` ou `DATETIME`. Os textos que ignoram maiúsculas são convertidos: verifique antes os valores únicos, e indique a collation das colunas que devem ficar como estão. Cada `MODIFY COLUMN` copia a tabela: agrupe-os em um só `ALTER TABLE` para uma tabela grande.
- **`createTables()`** não pode ser executado em uma transação: ele lança `Eyrie\Exception\LogicException`, já que o MySQL faria o commit da transação quando uma tabela é criada. Veja [Testes](testing.md).
- **Uma conexão persistente** mantém as tabelas temporárias e as variáveis da requisição anterior.

## Funções, procedimentos e triggers

Eles funcionam como em [Funções e triggers](database.md), com o SQL do MySQL nos arquivos. Uma função ou um procedimento é escrito como é, sem `DELIMITER`:

```sql
-- database/initials.sql
CREATE FUNCTION initials(name TEXT) RETURNS TEXT DETERMINISTIC
BEGIN
    RETURN UPPER(LEFT(name, 2));
END
```

Um trigger do MySQL contém seu próprio código: `function` indica o arquivo do seu corpo.

```php
#[Trigger(before: ['insert', 'update'], function: 'set_line_total')]
```

```sql
-- database/set_line_total.sql
SET NEW.total = NEW.unit_price * NEW.quantity
```

- Um trigger é criado para cada operação, com o nome da tabela: `order_lines_set_line_total_insert`.
- As opções `when` e `each: 'statement'` e a operação `truncate` são recusadas: escreva a condição no corpo, com `IF`.
- **As permissões:** com seu log binário, ativado por padrão, o MySQL só permite que um administrador crie uma função ou um trigger. Execute as migrações com um usuário assim, ou ative `log_bin_trust_function_creators`. Os procedimentos não precisam dessa permissão.
