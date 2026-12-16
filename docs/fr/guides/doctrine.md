---
title: Venir de Doctrine
description: "Convertir les entités de Doctrine en entités d'Eyrie avec Rector, sur les mêmes tables."
source_blob: 966fd753017d
---

Eyrie fonctionne sur les tables que Doctrine a créées. Une règle pour [Rector][rector], 2.9.3 ou plus, convertit les entités mappées avec des attributs :

```php
// rector.php
use Eyrie\Bridge\Rector\DoctrineEntityRector;
use Rector\Config\RectorConfig;

return RectorConfig::configure()
    ->withPaths([__DIR__.'/src/Entity'])
    ->withRules([DoctrineEntityRector::class])
    ->withImportNames(removeUnusedImports: true);
```

Gardez `doctrine/orm` installé pendant son exécution, et convertissez en même temps les entités liées entre elles. Lancez ensuite votre outil de formatage.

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

- **Colonnes :** elles gardent leur nom et leur type. Les noms sans argument sont ceux de la stratégie `underscore`, celle de la recette Symfony de Doctrine.
- **Visibilité :** une closure lit les propriétés, donc `private` devient `public private(set)`. Seule la classe peut encore les écrire.
- **Null :** le type suit la colonne. Une propriété obligatoire qui commençait à `null` reste maintenant non initialisée jusqu'à ce qu'elle ait une valeur.
- **Collections :** elles deviennent des tableaux, dans le constructeur aussi.
- **Autres propriétés :** Eyrie mappe toutes les propriétés. Celles que Doctrine ignorait ont `#[NotMapped]`.

## Ce qu'il reste à faire

Ce qui n'a pas d'équivalent garde son attribut Doctrine, avec les arguments encore à traiter. Cherchez `ORM\` :

| Doctrine | Avec Eyrie |
|---|---|
| `cascade: ['persist']` | donnez toutes les entités à [`insert()`](writes.md), qui les trie |
| `cascade: ['remove']`, `orphanRemoval`, `onDelete` | les clés étrangères de la base gardent leur `ON DELETE` ; sinon, supprimez vous-même les entités |
| `fetch` | [`include()`](relations.md#charger-les-relations), dans chaque requête |
| `#[OrderBy]` | une collection est triée par clé primaire : triez le tableau, ou écrivez une requête |
| `repositoryClass` | une classe à vous, qui reçoit la `Database` |
| `#[PrePersist]` et les autres callbacks | le constructeur, ou un [trigger](database.md) |
| un générateur d'identifiants | `Uuid::v7()` dans le constructeur |
| `simple_array` et vos propres types | un `array` stocké en [JSON](types.md#json), ou un [objet valeur](types.md#objets-valeur) |
| l'héritage (`#[InheritanceType]`) | pas d'équivalent : ces entités ne sont pas converties |

Les méthodes qui utilisent une collection, comme `$this->comments->add($comment)`, ne sont pas modifiées : PHPStan les signale.

Une colonne dont la propriété n'a pas de type n'est pas convertie : lancez d'abord l'ensemble `doctrineCodeQuality` de Rector, qui ajoute les types.

## Vérifier le résultat

`eyrie:schema:check` compare les entités avec la base de données ([migrations](migrations.md)). Deux différences sont normales :

- **Un index avec une condition** est créé à nouveau : Eyrie le reconnaît au nom qu'il lui donne. Supprimez l'ancien.
- **Une séquence :** avec DBAL 3, Doctrine lisait les identifiants dans une séquence, et la colonne n'a pas de valeur par défaut. Rien ne le signale avant le premier `insert()`, qui échoue. Déclarez la séquence :

```php
#[Column(default: "nextval('article_id_seq')")]
public private(set) int $id;
```

[rector]: https://getrector.com
