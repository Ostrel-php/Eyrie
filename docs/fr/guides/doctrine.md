---
title: Venir de Doctrine
description: "Convertir les entités de Doctrine en entités d'Eyrie avec Rector, sur les mêmes tables."
source_blob: 50101a44d7a6
---

Pour comparer les deux ORM avant de choisir, lisez [Eyrie face à Doctrine](eyrie-vs-doctrine.md).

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

Gardez `doctrine/orm` installé pendant son exécution, et convertissez en même temps les entités qui font référence les unes aux autres. Exécutez ensuite votre standard de code.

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

- **Colonnes :** elles conservent leurs noms et leurs types. Une colonne sans `name` explicite reçoit le nom que Doctrine lui donne avec sa [stratégie de nommage][naming] `underscore`, que la recette Symfony de Doctrine définit : `createdAt` est stockée dans `created_at`, et la classe `BlogPost` dans la table `blog_post`. Eyrie nomme lui aussi par défaut les colonnes et les tables en snake case : ces noms n'ont donc besoin d'aucun attribut. Un `name` donné à `ORM\Column` ou `ORM\Table` est conservé.
- **Visibilité :** une closure lit les propriétés, `private` devient donc `public private(set)`. Seule la classe peut encore les écrire.
- **Null :** le type suit la colonne. Une propriété obligatoire qui commençait à `null` est désormais non initialisée tant qu'elle n'a pas de valeur.
- **Collections :** elles deviennent des tableaux, dans le constructeur aussi. `#[ORM\OrderBy]` et `indexBy` deviennent les arguments [`orderBy:` et `indexBy:`](relations.md#collections-triées-et-indexées) de la relation.
- **Autres propriétés :** Eyrie mappe chaque propriété. Celles que Doctrine ignorait portent `#[NotMapped]`.

## Ce qu'il reste à faire

Ce qui n'a pas d'équivalent conserve son attribut Doctrine, avec les arguments restant à traiter. Cherchez `ORM\` :

| Doctrine | Avec Eyrie |
|---|---|
| `cascade: ['persist']` | donnez chaque entité à [`insert()`](writes.md), qui les ordonne |
| `cascade: ['remove']`, `orphanRemoval`, `onDelete` | les clés étrangères de la base de données conservent leur `ON DELETE` ; sinon, supprimez vous-même les entités |
| `fetch` | [`include()`](relations.md#charger-les-relations), dans chaque requête |
| `#[OrderBy]` sur une association, `indexBy` sur une association ou une colonne qui peut être nulle | la collection est triée par clé primaire : triez le tableau, ou écrivez une requête |
| `repositoryClass` | une classe à vous, qui reçoit la `Database` |
| `#[PrePersist]` et les autres callbacks | le constructeur, ou un [trigger](database.md) |
| un générateur d'identifiants | `Uuid::v7()` dans le constructeur |
| `simple_array` et vos propres types | un `array` stocké en [JSON](types.md#json), ou un [objet valeur](types.md#objets-valeur) |
| l'héritage (`#[InheritanceType]`) | aucun équivalent : ces entités ne sont pas converties |

Les méthodes qui utilisent une collection, comme `$this->comments->add($comment)`, ne sont pas modifiées : PHPStan les signale.

Une colonne dont la propriété n'a pas de type n'est pas convertie : exécutez d'abord le set `doctrineCodeQuality` de Rector, qui ajoute les types.

## Se connecter à la même base de données

Eyrie lit la même `DATABASE_URL` que Doctrine dans Symfony. Une URL écrite pour Doctrine, comme `postgresql://app:secret@127.0.0.1:5432/app?serverVersion=16&charset=utf8`, est acceptée, mais sa query string est ignorée : `serverVersion` ne sert qu'à reconnaître MariaDB, et `charset`, `sslmode` et les autres options n'ont aucun effet. Voir [URL de connexion](configuration.md#url-de-connexion).

## Vérifier le résultat

`eyrie:schema:check` compare les entités avec la base de données ([migrations](migrations.md)). Deux différences sont normales :

- **Un index avec une condition** est recréé : Eyrie le reconnaît par son propre nom. Supprimez le précédent.
- **Une séquence :** avec DBAL 3, Doctrine lisait les identifiants depuis une séquence, et la colonne n'a pas de valeur par défaut. Rien ne le signale avant le premier `insert()`, qui échoue. Déclarez la séquence :

```php
#[Column(default: "nextval('article_id_seq')")]
public private(set) int $id;
```

[naming]: https://www.doctrine-project.org/projects/doctrine-orm/en/current/reference/namingstrategy.html
[rector]: https://getrector.com
