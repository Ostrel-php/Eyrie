---
title: Vindo do Doctrine
description: "Converter uma aplicação do Doctrine para o Eyrie: as entidades, as consultas, os repositórios, o flush() e os carregamentos sob demanda, nas mesmas tabelas."
source_blob: f774ed4eb560
---

Para comparar os dois ORMs antes de escolher, leia [Eyrie vs Doctrine](eyrie-vs-doctrine.md).

O Eyrie funciona nas tabelas que o Doctrine criou. O `eyrie-port` converte o código de uma aplicação que usa o Doctrine ORM 3 com atributos: ele faz a parte mecânica da migração, e lista o que falta. Ele não prova que o resultado é equivalente: revise-o, e execute seus testes.

## Convertendo a aplicação

Faça primeiro o commit do seu trabalho, depois instale as ferramentas, que só são necessárias para a conversão. Mantenha os pacotes do Doctrine até o fim:

```bash
composer require ostrel-php/eyrie
composer require --dev phpstan/phpstan rector/rector

vendor/bin/eyrie-port analyse   # prints what would be converted, and changes nothing
vendor/bin/eyrie-port convert   # changes the files
vendor/bin/eyrie-port report    # lists what is left to do, by file and line
```

Os comandos leem os diretórios de `autoload` e `autoload-dev` no `composer.json`, os templates de `templates/`, e o banco de dados de `DATABASE_URL`. Para indicar outros: `vendor/bin/eyrie-port convert src lib --templates=views --database=mysql`. O `convert` se recusa a rodar quando há mudanças sem commit, ou quando o Git não conhece um dos arquivos a converter, para que o `git diff` mostre a conversão, e nada mais. Os diretórios `vendor/`, `var/` e `node_modules/` do projeto não são lidos.

`phpstan/phpstan-doctrine` e `phpstan/phpstan-symfony` são usados quando estão instalados: eles conhecem mais tipos, como os de `$container->get()`.

| Doctrine | Convertido em |
|---|---|
| As entidades mapeadas com atributos | [as do Eyrie](#as-entidades) |
| `createQueryBuilder()`, `createQuery()`, também quando uma consulta é montada em vários métodos | [closures](queries.md) |
| Um repositório | uma classe que recebe o `Database`, com o trait `FindsEntities` quando seu `find()`, `findBy()` ou `findOneBy()` é usado |
| Um `EntityManagerInterface` ou um `ManagerRegistry` injetado | o `Database` |
| `persist()`, `remove()` e `flush()` | `insert()`, `delete()`, e [`track()`](writes.md) com `save()` para uma entidade que foi carregada e depois alterada |
| Uma relação lida em PHP, no Twig, por um voter ou pelo serializer | [`include()`](relations.md#carregando-relações) na consulta que carrega a entidade, ou `#[MapEntity(include: [...])]` em um controller |
| `Collection` | um array |
| `$post->getAuthor() === $user` | uma comparação das chaves primárias: cada consulta dá seus próprios objetos |
| `catch (OptimisticLockException $e)` | `catch (StaleEntityException $e)` |

## Revisando o resultado

O código original fica acima do convertido, em um comentário:

```php
/* @doctrine
return $this->createQueryBuilder('a')
    ->andWhere('a.status = :status')->setParameter('status', $status)
    ->orderBy('a.publishedAt', 'DESC')
    ->getQuery()->getResult();
*/
return $this->db->from(Article::class)
    ->where(fn(Article $a) => $a->status === $status)
    ->orderByDescending(fn(Article $a) => $a->publishedAt)
    ->toList();
```

- **`@doctrine`** marca cada original: compare, depois remova o comentário. As entidades não têm nenhum, o `git diff` as mostra.
- **`TODO eyrie:`** marca o que pode ser diferente, ou o que foi deixado como estava, com o motivo. Um `flush()` que não é compreendido é mantido; aquele para o qual nenhuma mudança foi encontrada é removido, com este comentário.
- **Vários gerenciadores de entidades:** o código que nomeia um deles, como `getManager('archive')`, é mantido. Um gerenciador injetado pelo nome do seu argumento, como `$archiveEntityManager`, parece ser o padrão: verifique se ele recebe a `Database` correta.
- **`eyrie-port report`** lista esses comentários, as classes do Doctrine que ainda são importadas, e a configuração a mudar.

Depois execute sua ferramenta de estilo, o PHPStan com [as regras do Eyrie](code-tools.md), e seus testes.

## Registrando os carregamentos sob demanda

Uma relação que não está no `include()` lança um `Error` quando é lida. A conversão encontra as relações que o código e os templates leem, mas não as que estão atrás de um nome de template em uma variável, por exemplo. Registre-as enquanto os testes da aplicação rodam com o Doctrine, antes de converter. O `LazyLoadRecorder` é um [middleware][middleware] do DBAL, que o DoctrineBundle registra:

```yaml
# config/services.yaml
when@test:
    services:
        Eyrie\Bridge\Doctrine\LazyLoadRecorder:
            autoconfigure: true
            arguments: ['%kernel.project_dir%/var/eyrie-lazy-loads.jsonl']
```

O `eyrie-port` lê `var/eyrie-lazy-loads.jsonl`, ou o arquivo indicado com `--recorded`. O arquivo contém os caminhos do seu código: registre e converta na mesma máquina, ou no mesmo contêiner. Nem o SQL nem os valores são registrados. Remova o serviço antes de converter.

## As entidades

O `eyrie-port` converte as entidades com uma regra para o [Rector][rector], 2.9.3 ou posterior. Ela também pode rodar sozinha, para converter apenas as entidades:

```php
// rector.php
use Eyrie\Bridge\Rector\DoctrineEntityRector;
use Rector\Config\RectorConfig;

return RectorConfig::configure()
    ->withPaths([__DIR__.'/src/Entity'])
    ->withRules([DoctrineEntityRector::class])
    ->withImportNames(removeUnusedImports: true);
```

Mantenha o `doctrine/orm` instalado durante a execução, e converta ao mesmo tempo as entidades que fazem referência umas às outras. Depois, execute sua ferramenta de estilo.

```diff
-#[ORM\Entity(repositoryClass: ArticleRepository::class)]
+#[Entity]
+#[ORM\Entity(repositoryClass: ArticleRepository::class)]
 class Article
 {
-    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
-    private ?int $id = null;
+    public private(set) int $id;

-    #[ORM\Column(length: 180, unique: true)]
-    private ?string $slug = null;
+    #[Column(type: 'VARCHAR(180)')]
+    #[Unique]
+    public private(set) string $slug;

-    #[ORM\ManyToOne(inversedBy: 'articles')]
-    #[ORM\JoinColumn(nullable: false)]
-    private ?User $author = null;
+    public private(set) User $author;

-    /** @var Collection<int, Comment> */
-    #[ORM\OneToMany(targetEntity: Comment::class, mappedBy: 'article')]
-    private Collection $comments;
+    /** @var list<Comment> */
+    #[ReferencedBy(Comment::class, 'article')]
+    public private(set) array $comments;

+    #[NotMapped]
     private ?string $preview = null;
 }
```

- **Colunas:** elas mantêm o nome e o tipo. Uma coluna sem `name` explícito recebe o nome que o Doctrine lhe dá com sua [estratégia de nomenclatura][naming] `underscore`, que a receita Symfony do Doctrine define: `createdAt` é armazenada em `created_at`, e a classe `BlogPost` na tabela `blog_post`. O Eyrie também nomeia as colunas e as tabelas em snake case por padrão, então esses nomes não precisam de nenhum atributo. Um `name` informado para `ORM\Column` ou `ORM\Table` é mantido.
- **Visibilidade:** uma closure lê as propriedades, então `private` vira `public private(set)`. Só a classe continua podendo escrevê-las.
- **Null:** o tipo segue a coluna. Uma propriedade obrigatória que começava em `null` agora fica não inicializada até ter um valor. O `eyrie-port` altera o código da entidade que ainda espera `null` antes disso, como os getters: `return $this->title ?? null;`.
- **Coleções:** tornam-se arrays, também no construtor. `#[ORM\OrderBy]` e `indexBy` tornam-se os argumentos [`orderBy:` e `indexBy:`](relations.md#coleções-ordenadas-e-indexadas) da relação.
- **Outras propriedades:** o Eyrie mapeia todas as propriedades. As que o Doctrine ignorava recebem `#[NotMapped]`.

## O que falta fazer

Nas entidades, o que não tem equivalente mantém seu atributo do Doctrine, com os argumentos que falta tratar. Procure por `ORM\`:

| Doctrine | Com o Eyrie |
|---|---|
| `cascade: ['persist']` | passe todas as entidades para [`insert()`](writes.md), que as ordena: o `eyrie-port` faz isso, depois o argumento pode ser removido |
| `cascade: ['remove']`, `orphanRemoval`, `onDelete` | as chaves estrangeiras do banco de dados mantêm seu `ON DELETE`; caso contrário, exclua você mesmo as entidades: o `eyrie-port` faz isso onde converte `remove()` |
| `fetch` | [`include()`](relations.md#carregando-relações), em cada consulta |
| `#[OrderBy]` por uma associação, `indexBy` por uma associação ou por uma coluna que pode ser nula | a coleção é ordenada pela chave primária: ordene o array, ou escreva uma consulta |
| `repositoryClass` | uma classe sua, que recebe o `Database`. O `eyrie-port` remove o argumento |
| `#[PrePersist]` e os outros callbacks | o construtor, ou um [trigger](database.md) |
| um gerador de identificadores | `Uuid::v7()` no construtor |
| `simple_array` e seus próprios tipos | um `array` armazenado como [JSON](types.md#json), ou um [objeto de valor](types.md#objetos-de-valor) |
| herança (`#[InheritanceType]`) | sem equivalente: essas entidades não são convertidas |

No resto da aplicação:

| Doctrine | Com o Eyrie |
|---|---|
| Os listeners e os callbacks do ciclo de vida | o código que grava a entidade, ou um [trigger](database.md) |
| `EntityType` em um formulário | um `ChoiceType` que recebe as entidades, ou um data transformer |
| As fixtures do DoctrineFixturesBundle | um comando que chama `insert()` |
| DAMADoctrineTestBundle | uma [transação revertida depois de cada teste](testing.md#revertendo-cada-teste) |
| SQL nativo | [`fetchAll()`, `execute()` e `fromSql()`](database.md#sql-bruto) |
| As exceções do DBAL, como `UniqueConstraintViolationException` | uma `\PDOException`, cujo `errorInfo` permite distingui-las |
| `DATE_DIFF()`, `INSTANCE OF`, uma função DQL da aplicação | outra consulta, ou [`fromSql()`](queries.md#entidades-a-partir-de-sql-puro) |

A regra sozinha não altera os métodos que usam uma coleção, como `$this->comments->add($comment)`: o PHPStan os aponta.

Uma coluna cuja propriedade não tem tipo não é convertida: execute antes o conjunto `doctrineCodeQuality` do Rector, que adiciona os tipos.

## A configuração do Symfony

O `eyrie-port` não altera a configuração. À mão:

- Instale o [bundle](symfony.md), que lê `DATABASE_URL`.
- No `security.yaml`, chame o provider de `eyrie` em vez de `entity`: ele tem os mesmos `class` e `property`.
- Com `auto_mapping` na validação, uma relação que não está carregada é `null` para o validador, que a recusa. Adicione `#[Assert\DisableAutoMapping]` às relações das entidades.
- No fim, remova o `doctrine.yaml`, os bundles e os pacotes do Doctrine, depois o PHPStan e o Rector se você não os usava antes.

## Conectando ao mesmo banco de dados

O Eyrie lê a mesma `DATABASE_URL` que o Doctrine no Symfony. Uma URL escrita para o Doctrine, como `postgresql://app:secret@127.0.0.1:5432/app?serverVersion=16&charset=utf8`, é aceita, mas sua query string é ignorada: `serverVersion` serve apenas para reconhecer o MariaDB, e `charset`, `sslmode` e as outras opções não têm efeito. Veja [URLs de conexão](configuration.md#urls-de-conexão).

## Verificando o resultado

`eyrie:schema:check` compara as entidades com o banco de dados ([migrações](migrations.md)). Três diferenças são normais:

- **Um índice com uma condição** é criado de novo: o Eyrie o reconhece pelo nome que dá a ele. Remova o anterior.
- **As datas do SQLite** são armazenadas em outro formato: execute a migração que o `eyrie:migrations:generate` escreve, que as converte.
- **Uma sequência:** com o DBAL 3, o Doctrine lia os identificadores de uma sequência, e a coluna não tem valor padrão. Nada aponta isso antes do primeiro `insert()`, que falha. Declare a sequência:

```php
#[Column(default: "nextval('article_id_seq')")]
public private(set) int $id;
```

## O que esperar

Duas aplicações foram convertidas para testar a ferramenta, em 26 de dezembro de 2026:

| | [Symfony Demo][demo] | [A loja do benchmark][shop] |
|---|---|---|
| Arquivos PHP | 46 | 9 |
| Partes convertidas | 28 | 17 |
| Pontos restantes | 21, dos quais 5 na configuração | 10, dos quais 2 na configuração |
| Resultado, depois de tratar os pontos | seus 54 testes passam sem os bundles do Doctrine | as mesmas respostas a 156 chamadas, e as mesmas linhas gravadas, que com o Doctrine no PostgreSQL |

Os pontos do Symfony Demo eram suas fixtures, um transformer de formulário, uma verificação da plataforma do DBAL, um paginador, as cascatas, um teste, e a extensão que isola seus testes. Na loja, uma consulta com uma função DQL da aplicação foi deixada como estava, e não foi comparada.

[demo]: https://github.com/symfony/demo
[middleware]: https://www.doctrine-project.org/projects/doctrine-dbal/en/current/reference/architecture.html#middlewares
[naming]: https://www.doctrine-project.org/projects/doctrine-orm/en/current/reference/namingstrategy.html
[rector]: https://getrector.com
[shop]: https://github.com/Ostrel-php/Eyrie/tree/main/bench/shop
