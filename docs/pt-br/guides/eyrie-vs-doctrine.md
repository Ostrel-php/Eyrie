---
title: Eyrie vs Doctrine
description: O que cada ORM oferece, recurso por recurso, com as diferenças medidas.
source_blob: 0e37ddc08627
---

O Eyrie e o Doctrine ORM mapeiam objetos PHP para tabelas, com designs diferentes. O Eyrie escreve as consultas como closures PHP, grava de forma explícita e versiona os procedimentos armazenados, as funções e os triggers com o esquema. O Doctrine traz uma unit of work, herança, eventos e mais bancos de dados. Os dois seguem o versionamento semântico: o Eyrie desde a 1.0, o Doctrine ORM nas versões 3.x. Esta página os compara para ajudar você a escolher; [Vindo do Doctrine](doctrine.md) mostra como converter uma aplicação.

A comparação é feita com o Doctrine ORM 3.8, o DBAL 4.6 e o Migrations 3.9, a partir do código-fonte e da documentação deles. Um ponto marcado como *Não verificado* não foi verificado do lado do Doctrine.

## Em resumo

**Apenas no Eyrie:** consultas como closures PHP verificadas pela IDE e pelo PHPStan, semântica de null do PHP, um único `INSERT` de várias linhas por classe, upsert em quatro bancos de dados, soft delete e tenants verificados nas gravações, procedimentos armazenados, funções e triggers gerados pelas migrações, resultados de `groupBy()` tipados.

**Apenas no Doctrine:** unit of work, identity map, lazy loading e cascatas, herança de entidades, eventos de ciclo de vida e listeners, caches de resultados e de segundo nível, migrações de reversão (down), SQL Server, Oracle e Db2.

## Em imagens

O micro-benchmark foi medido com `make bench` em 25 de dezembro de 2026; a loja de `bench/shop` pelo workflow Benchmark, em um runner do GitHub Actions. A [página do benchmark][benchmark] apresenta o método.

![Escrevendo uma consulta: uma closure em comparação com uma string DQL](../../assets/comparison/eyrie-vs-doctrine-1-writing-queries.webp)

![O SQL enviado ao PostgreSQL para inserir 1.000 entidades](../../assets/comparison/eyrie-vs-doctrine-2-sql.webp)

![Tempos medianos do micro-benchmark](../../assets/comparison/eyrie-vs-doctrine-3-micro-benchmark.webp)

![A mesma loja Symfony escrita com cada ORM](../../assets/comparison/eyrie-vs-doctrine-4-symfony-app.webp)

![Filtros opcionais: closures em comparação com o QueryBuilder](../../assets/comparison/eyrie-vs-doctrine-5-query-builder-filters.webp)

![Agrupamento: closures em comparação com o QueryBuilder](../../assets/comparison/eyrie-vs-doctrine-6-query-builder-group-by.webp)

![Tenants e soft delete: atributos em comparação com um SQLFilter](../../assets/comparison/eyrie-vs-doctrine-7-soft-delete-and-tenants.webp)

![Importando um feed: upsert() em comparação com find, persist e flush](../../assets/comparison/eyrie-vs-doctrine-8-upsert.webp)

## Recurso por recurso

*Sim*: suportado. *Com limitações*: suportado, com as limitações indicadas. *Somente SQL bruto*: possível com SQL escrito à mão. *Extensão*: em um pacote separado. *Não*: não suportado. *Planejado*: decidido em um ADR, ainda não lançado. *Não verificado*: não verificado.

### Escrevendo consultas

| Recurso | Eyrie | Doctrine |
|---|---|---|
| Consultas como closures PHP | **Sim**: O núcleo do design: com autocompletar, refatoráveis, com tipos verificados | **Não**: Strings DQL ou um QueryBuilder de strings |
| Linguagem de consulta em strings | **Não**: Rejeitada por design (ADR 0003) | **Sim**: DQL: SELECT, UPDATE, DELETE (sem INSERT) |
| Query builder fluente | **Sim**: `Query` imutável, reutilizável como base | **Sim**: QueryBuilder do ORM com `Expr`; QueryBuilder do DBAL no nível do SQL |
| Repositórios, `findBy()`, Criteria | **Com limitações**: Nenhuma classe base: uma classe sua que recebe `Database` | **Sim**: `find`, `findBy`, `findOneBy`, finders mágicos, `matching()` |
| Erros em uma consulta | **Sim**: Código intraduzível lança uma exceção com seu arquivo e sua linha; regra do PHPStan | **Com limitações**: DQL analisada quando a consulta é executada; o phpstan-doctrine a verifica estaticamente |
| Comparações com NULL | **Sim**: Semântica do PHP: `!==` também corresponde a `NULL` | **Com limitações**: Semântica do SQL: escreva `IS NULL` você mesmo |
| Funções de texto | **Sim**: `str_contains`, `str_starts_with`, `strtolower`, `mb_substr`, `trim`... | **Sim**: `CONCAT`, `LOWER`, `SUBSTRING`, `LOCATE`, `TRIM`... |
| Escape de `LIKE` | **Sim**: `%` e `_` escapados automaticamente | **Com limitações**: À mão, com `LIKE ... ESCAPE` |
| Funções de data | **Sim**: `modify()`, `diff()->days`, `format()`, `setTimezone()` | **Com limitações**: `DATE_ADD`, `DATE_SUB`, `DATE_DIFF`; a formatação precisa de uma função personalizada |
| Funções SQL personalizadas nas consultas | **Sim**: `#[SqlFunction]` em um método PHP | **Sim**: Funções DQL personalizadas: uma classe `FunctionNode` e, depois, o registro |
| Operador pipe, aplicação parcial | **Sim**: `\|>` do PHP 8.5 e aplicação parcial do PHP 8.6 | **Não** |
| Projeção em DTOs | **Sim**: `select(fn => new Dto(...))`, argumentos nomeados | **Sim**: `SELECT NEW Dto(...)`, `NEW NAMED`, aninhados |
| Agregações | **Sim**: `count`, `any`, `sum`, `average`, `min`, `max` | **Sim**: `COUNT`, `SUM`, `AVG`, `MIN`, `MAX`, `BIT_AND`, `BIT_OR` |
| Agrupamento | **Sim**: `groupBy(key, fn)` em objetos tipados; `HAVING` através de `where()` | **Sim**: `GROUP BY`, `HAVING`; as linhas voltam como arrays |
| Condições sobre coleções | **Sim**: `array_any`, `array_all`, `count()` nas relações | **Sim**: `EXISTS`, `MEMBER OF`, `SIZE`, `IS EMPTY` |
| Subconsultas | **Sim**: Nas condições: `any()`, agregações, `IN (SELECT ...)` | **Sim**: Em `WHERE`, `HAVING`, `SELECT`; não em `FROM` |
| Joins sem relação | **Não**: Apenas subconsultas correlacionadas | **Sim**: Joins de entidades com `ON` |
| UNION, CTE, funções de janela | **Com limites**: no SQL de `fromSql()`, que retorna entidades | **Com limites**: não em DQL; `UNION` e CTE no QueryBuilder do DBAL |
| Filtros e ordenação por caminho | **Sim**: `wherePath()`, `orderByPath()`, verificados em relação ao mapeamento | **Sim**: Strings do QueryBuilder |
| Exibir o SQL | **Sim**: `toSql()` | **Sim**: `getSQL()` |
| SQL puro | **Sim**: `fromSql()`: uma consulta sobre entidades, filtrada como as outras; `fetchAll()`, `iterate()`, `execute()`: linhas | **Sim**: `NativeQuery` com `ResultSetMapping` hidrata entidades; conexão DBAL |
| Modos de hidratação | **Com limitações**: Entidades, DTOs, escalares ou arrays, escolhidos por `select()` | **Sim**: Objeto, array, escalar, escalar único, coluna escalar, hidratadores personalizados |

### Leitura

| Recurso | Eyrie | Doctrine |
|---|---|---|
| Streaming de resultados grandes | **Sim**: `foreach` em lotes de 1.000 com um cursor do PostgreSQL, relações incluídas por lote | **Com limitações**: `toIterable()`: sem coleções com fetch join, o driver pode armazenar em buffer |
| Paginação por offset | **Sim**: `skip()`, `take()` | **Sim**: `OffsetPaginator` (3.7), `setFirstResult()` |
| Paginação por keyset | **Sim**: `page(20, $cursor)`, cursores da próxima página e da anterior | **Sim**: `CursorPaginator` (3.7) |
| Bloqueios pessimistas | **Sim**: `forUpdate()`, `forShare()`, `skipLocked`, `noWait` com `LockNotAvailableException` | **Com limitações**: Bloqueios de leitura e de escrita; `SKIP LOCKED` apenas no QueryBuilder do DBAL |
| Bloqueios otimistas | **Sim**: `#[Version]` (inteiro) | **Sim**: `#[Version]` |
| Filtros globais | **Sim**: `filtered()` com uma closure `Filter`, também em joins e subconsultas | **Sim**: `SQLFilter`, strings SQL adicionadas a cada consulta |
| Soft delete | **Sim**: `#[SoftDelete]`: oculto nas consultas, coleções e subconsultas, `withDeleted()`, `restore()` | **Extensão**: Um `SQLFilter`, ou a extensão SoftDeleteable do Gedmo |
| Multi-tenancy | **Sim**: `#[Tenant]`, `forTenant()`: consultas, joins e gravações verificados; um tenant esquecido lança uma exceção | **Com limitações**: Um `SQLFilter` nas consultas; `persist()` e `flush()` não são verificados |

### Mapeamento

| Recurso | Eyrie | Doctrine |
|---|---|---|
| Atributos PHP | **Sim** | **Sim** |
| Mapeamento em XML ou PHP | **Não** | **Sim**: XML e PHP; YAML e annotations removidos na 3.0 |
| Propriedades mapeadas por padrão | **Sim**: `#[NotMapped]` para deixar uma de fora | **Não**: Cada campo declara sua `#[Column]` |
| Tipos a partir dos tipos PHP | **Sim**: Nenhum registro de tipos | **Sim**: `TypedFieldMapper` |
| Backed enums | **Sim** | **Sim**: Coluna `ENUM` nativa também no MySQL e no MariaDB |
| Tipos personalizados | **Com limitações**: Objetos de valor: `fromString()`/`__toString()` ou `#[ValueObject]` | **Sim**: Tipos DBAL personalizados |
| JSON | **Sim**: `array` para `JSONB` ou `JSON`; alterações internas rastreadas | **Sim**: `json`, `jsonb`, `json_object`; sem operadores JSON na DQL |
| Embeddables | **Sim**: `#[ValueObject]` de várias colunas, aninhado, nullable, comparado por inteiro | **Sim**: `#[Embeddable]` |
| Herança de entidades | **Não**: Nem single table, nem joined, nem mapped superclass | **Sim**: Single table, joined, mapped superclass |
| Chaves primárias compostas | **Sim**: Uma relação pode fazer parte da chave | **Sim** |
| Geração de identificadores | **Com limitações**: Identity, valor padrão SQL ou um valor definido em PHP | **Sim**: `AUTO`, `IDENTITY`, `SEQUENCE`, `CUSTOM` |
| Colunas geradas | **Sim**: `#[Generated]`, lidas de volta após cada gravação | **Sim**: `generated`, `insertable`, `updatable`, lidas de volta |
| Lazy objects do PHP 8.4 | **Sim**: Para `reference()` | **Sim**: `enableNativeLazyObjects()` |
| Property hooks | **Com limitações**: Não executados na carga e na gravação: o valor bruto é usado | **Com limitações**: Apenas com lazy objects nativos |

### Relações

| Recurso | Eyrie | Doctrine |
|---|---|---|
| Many-to-one, one-to-many, one-to-one, many-to-many | **Sim** | **Sim**: Unidirecionais ou bidirecionais |
| Lazy loading | **Não**: Uma relação não carregada fica não inicializada e lança uma exceção quando lida | **Sim**: Lazy ghosts, coleções `EXTRA_LAZY` |
| Eager loading | **Sim**: `include()` por consulta, encadeado; coleções em uma segunda consulta | **Sim**: Fetch joins, `fetch: EAGER` em lotes |
| Cascata, remoção de órfãos | **Não**: `insert()` ordena as entidades relacionadas; o banco de dados mantém seu `ON DELETE` | **Sim**: `persist`, `remove`, `refresh`, `detach`, `orphanRemoval` |
| Coleções ordenadas | **Sim**: `orderBy:` em `#[ReferencedBy]` e `#[LinkedBy]` | **Sim**: `#[OrderBy]` |
| Coleções indexadas | **Sim**: `indexBy:` em `#[ReferencedBy]` e `#[LinkedBy]` | **Sim**: `indexBy`, `INDEX BY` |

### Escrita

| Recurso | Eyrie | Doctrine |
|---|---|---|
| Unit of work, identity map | **Não**: Por design: as leituras não são rastreadas | **Sim** |
| Como as alterações são salvas | **Sim**: `insert()`, `update()`, `delete()` explícitos | **Sim**: `persist()`, `remove()` e, depois, `flush()` |
| Várias entidades de uma vez | **Sim**: Uma chamada grava todas ou nenhuma, em uma transação | **Sim**: `flush()` é executado em uma transação |
| Rastreamento de alterações | **Sim**: Opcional: `track()` e depois `save()` grava apenas as colunas alteradas | **Sim**: Toda entidade gerenciada é comparada no `flush()`, ou política explícita |
| Inserção de muitas linhas | **Sim**: Um único `INSERT` de várias linhas por classe | **Não**: Uma instrução por entidade |
| Update e delete em conjunto | **Sim**: Closures, uma única instrução | **Sim**: `UPDATE`, `DELETE` em DQL; ignoram a unit of work e os eventos |
| Upsert | **Sim**: `upsert()` e `insertMissing()` nos quatro bancos de dados, por chave primária ou `#[Unique]` | **Não**: Limitação conhecida |
| Referência sem consulta | **Sim**: `reference()` | **Sim**: `getReference()` |
| Ligações many-to-many | **Sim**: `link()`, `unlink()`, idempotentes | **Sim**: Através das coleções e do `flush()` |
| Transações, savepoints | **Sim**: `transaction()`, savepoints aninhados | **Sim**: `wrapInTransaction()`, savepoints aninhados |
| Refresh, detach, merge | **Não**: Carregue a entidade novamente | **Com limitações**: `refresh()`, `detach()`; `merge()` removido na 3.0 |

### Eventos e cache

| Recurso | Eyrie | Doctrine |
|---|---|---|
| Callbacks de ciclo de vida | **Não**: O construtor, ou um trigger do banco de dados | **Sim**: `PrePersist`, `PostLoad`, `PreFlush`... |
| Listeners e subscribers | **Não**: Apenas `QueryLogger` | **Sim**: Event manager, entity listeners, `onFlush` |
| Cache de tradução das consultas | **Sim**: Closures traduzidas uma única vez: memória e, depois, arquivos no opcache | **Sim**: Caches de metadados e de consultas (PSR-6) |
| Cache de resultados | **Não** | **Sim** |
| Cache de segundo nível | **Não** | **Extensão**: `doctrine/orm-plugin-second-level-cache` desde a 3.8 |

### Esquema e migrações

| Recurso | Eyrie | Doctrine |
|---|---|---|
| Esquema a partir das entidades | **Sim** | **Sim** |
| Gerar uma migração | **Sim**: Um rascunho `.sql`, comparado com o banco de dados; etapas destrutivas deixadas como comentários | **Sim**: `migrations:diff`: uma classe PHP com `up()` e `down()` |
| Migrações de reversão (down) | **Não**: Apenas para frente | **Sim**: `execute --down` |
| Executar as migrações | **Sim**: Uma transação por arquivo, checksums, advisory lock para implantações concorrentes | **Sim**: `migrate`, `status`, `rollup`, dry run |
| Migração não transacional | **Sim**: `-- eyrie: no-transaction` | **Sim**: `isTransactional()` |
| Verificar o esquema na CI | **Sim**: `eyrie:schema:check` | **Sim**: `orm:validate-schema` |
| Tabelas nos testes | **Sim**: `createTables()`, SQLite em memória | **Sim**: `SchemaTool` |

### Código armazenado e objetos do banco de dados

| Recurso | Eyrie | Doctrine |
|---|---|---|
| Procedimentos armazenados: criar e versionar | **Sim**: Arquivos `.sql` executados e comparados pelas migrações: PostgreSQL, MySQL, MariaDB | **Somente SQL bruto**: SQL bruto em uma migração, sem comparação |
| Chamar um procedimento armazenado | **Sim**: `call()`: argumentos posicionais ou nomeados, `OUT` e `INOUT` por nome | **Somente SQL bruto**: `executeQuery('CALL ...')` ou uma `NativeQuery` |
| Funções armazenadas | **Sim**: Os mesmos arquivos; `DROP` gerado quando o tipo de retorno muda | **Somente SQL bruto**: SQL bruto em uma migração |
| Consultar uma função que retorna linhas | **Com limitações**: Apenas PostgreSQL: `from(Class, function: ...)` | **Somente SQL bruto**: `NativeQuery` |
| Triggers | **Sim**: `#[Trigger]` na entidade; MySQL e MariaDB sem `when`, por instrução ou truncate | **Somente SQL bruto**: SQL bruto em uma migração |
| Views | **Não**: Ignoradas pelas migrações | **Com limitações**: Criadas e listadas pelo schema manager, nunca comparadas |
| Sequências | **Não**: Apenas como valor padrão de uma coluna | **Sim**: Criadas, comparadas e incluídas no diff |
| Índices parciais | **Sim**: PostgreSQL e SQLite | **Com limitações**: Apenas PostgreSQL |
| Índices de expressão, métodos de índice | **Sim**: Expressões no PostgreSQL e no MySQL; `using` no PostgreSQL | **Não verificado** |
| Índice para soft delete e tenants | **Sim**: `(tenant, deleted_at)` adicionado pelas migrações | **Não** |
| Restrições de verificação | **Sim**: `#[Check]`, criadas e removidas pelas migrações | **Não**: SQL puro em uma migração |
| Comentários de colunas | **Sim**: `comment:` nas colunas e na tabela | **Sim**: conforme a plataforma |
| Charset e collation por coluna | **Com limitações**: Através do tipo SQL | **Sim** |
| Esquemas do banco de dados (namespaces) | **Não** | **Com limitações**: PostgreSQL e SQL Server |

### Bancos de dados

| Recurso | Eyrie | Doctrine |
|---|---|---|
| PostgreSQL | **Sim**: O banco de dados de referência; os triggers exigem 14+ | **Sim**: 10 e posteriores |
| MySQL | **Sim**: 8.4 e 9.x | **Sim**: 5.7.9 e posteriores |
| MariaDB | **Sim**: 10.11 a 12.x | **Sim**: 10.4.3 e posteriores |
| SQLite | **Sim**: 3.40 e posteriores, tabelas STRICT; sem código armazenado | **Sim**: 3.37.2 e posteriores |
| SQL Server, Oracle, Db2 | **Não** | **Sim** |
| MongoDB | **Planejado**: mapeador de documentos planejado para a 1.3 (ADR 0025) | **Extensão**: Doctrine MongoDB ODM, um projeto separado |

### Runtimes e ferramentas

| Recurso | Eyrie | Doctrine |
|---|---|---|
| Modo worker do FrankenPHP | **Sim**: Nenhum estado por requisição; reconecta após inatividade ou erro | **Sim**: Medido em bench/shop; entity manager redefinido a cada requisição |
| Symfony | **Sim**: bundle, receita do Flex, painel do profiler, aquecimento do cache, entidades nos controllers, `UniqueEntity`, provedor de usuários | **Sim**: DoctrineBundle, DoctrineMigrationsBundle |
| Laravel | **Sim**: service provider, compatível com Octane, provedor de usuários, regras `Unique` e `Exists` | **Extensão**: laravel-doctrine/orm, de terceiros |
| PHPStan | **Sim**: Extensão que usa o tradutor real | **Extensão**: phpstan/phpstan-doctrine |
| Migração entre os dois | **Sim**: O `eyrie-port` converte as entidades, as consultas, os repositórios e o `flush()`; funciona nas tabelas do Doctrine | **Não verificado** |
| Uma interface para todas as exceções | **Sim**: `EyrieException` | **Não verificado** |
| Estabilidade da API | **Sim**: 1.x: versionamento semântico desde a 1.0, depreciações antes das remoções | **Sim**: 3.x, versionamento semântico |
| Licença | **Sim**: MPL-2.0 | **Sim**: MIT |

[benchmark]: https://github.com/Ostrel-php/Eyrie/blob/main/docs/benchmark.md
