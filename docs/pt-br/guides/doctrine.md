---
title: Vindo do Doctrine
description: "Converter as entidades do Doctrine em entidades do Eyrie com o Rector, nas mesmas tabelas."
source_blob: 966fd753017d
---

O Eyrie funciona nas tabelas que o Doctrine criou. Uma regra para o [Rector][rector], 2.9.3 ou posterior, converte as entidades mapeadas com atributos:

```php
// rector.php
use Eyrie\Bridge\Rector\DoctrineEntityRector;
use Rector\Config\RectorConfig;

return RectorConfig::configure()
    ->withPaths([__DIR__.'/src/Entity'])
    ->withRules([DoctrineEntityRector::class])
    ->withImportNames(removeUnusedImports: true);
```

Mantenha o `doctrine/orm` instalado durante a execução, e converta ao mesmo tempo as entidades relacionadas entre si. Depois, execute sua ferramenta de formatação.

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

- **Colunas:** elas mantêm o nome e o tipo. Os nomes sem argumento são os da estratégia `underscore`, a da receita Symfony do Doctrine.
- **Visibilidade:** uma closure lê as propriedades, então `private` vira `public private(set)`. Só a classe continua podendo escrevê-las.
- **Null:** o tipo segue a coluna. Uma propriedade obrigatória que começava em `null` agora fica não inicializada até ter um valor.
- **Coleções:** elas viram arrays, também no construtor.
- **Outras propriedades:** o Eyrie mapeia todas as propriedades. As que o Doctrine ignorava recebem `#[NotMapped]`.

## O que falta fazer

O que não tem equivalente mantém seu atributo do Doctrine, com os argumentos que falta tratar. Procure por `ORM\`:

| Doctrine | Com o Eyrie |
|---|---|
| `cascade: ['persist']` | passe todas as entidades para [`insert()`](writes.md), que as ordena |
| `cascade: ['remove']`, `orphanRemoval`, `onDelete` | as chaves estrangeiras do banco mantêm seu `ON DELETE`; caso contrário, exclua você mesmo as entidades |
| `fetch` | [`include()`](relations.md#carregando-relações), em cada consulta |
| `#[OrderBy]` | uma coleção é ordenada pela chave primária: ordene o array, ou escreva uma consulta |
| `repositoryClass` | uma classe sua, que recebe a `Database` |
| `#[PrePersist]` e os outros callbacks | o construtor, ou um [trigger](database.md) |
| um gerador de identificadores | `Uuid::v7()` no construtor |
| `simple_array` e seus próprios tipos | um `array` armazenado como [JSON](types.md#json), ou um [objeto de valor](types.md#objetos-de-valor) |
| a herança (`#[InheritanceType]`) | sem equivalente: essas entidades não são convertidas |

Os métodos que usam uma coleção, como `$this->comments->add($comment)`, não são alterados: o PHPStan os aponta.

Uma coluna cuja propriedade não tem tipo não é convertida: execute antes o conjunto `doctrineCodeQuality` do Rector, que adiciona os tipos.

## Verificando o resultado

`eyrie:schema:check` compara as entidades com o banco de dados ([migrações](migrations.md)). Duas diferenças são normais:

- **Um índice com uma condição** é criado de novo: o Eyrie o reconhece pelo nome que dá a ele. Remova o anterior.
- **Uma sequência:** com o DBAL 3, o Doctrine lia os identificadores de uma sequência, e a coluna não tem valor padrão. Nada aponta isso antes do primeiro `insert()`, que falha. Declare a sequência:

```php
#[Column(default: "nextval('article_id_seq')")]
public private(set) int $id;
```

[rector]: https://getrector.com
