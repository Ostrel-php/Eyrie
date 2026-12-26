---
title: Venir de Doctrine
description: "Convertir une application de Doctrine vers Eyrie : les entités, les requêtes, les repositories, flush() et les chargements paresseux, sur les mêmes tables."
source_blob: f774ed4eb560
---

Pour comparer les deux ORM avant de choisir, lisez [Eyrie face à Doctrine](eyrie-vs-doctrine.md).

Eyrie fonctionne sur les tables que Doctrine a créées. `eyrie-port` convertit le code d'une application qui utilise Doctrine ORM 3 avec des attributs : il fait la partie mécanique de la migration, et liste ce qu'il reste à faire. Il ne prouve pas que le résultat est équivalent : relisez-le, et exécutez vos tests.

## Convertir l'application

Commencez par commiter votre travail, puis installez les outils, qui ne servent qu'à la conversion. Gardez les paquets de Doctrine jusqu'à la fin :

```bash
composer require ostrel-php/eyrie
composer require --dev phpstan/phpstan rector/rector

vendor/bin/eyrie-port analyse   # prints what would be converted, and changes nothing
vendor/bin/eyrie-port convert   # changes the files
vendor/bin/eyrie-port report    # lists what is left to do, by file and line
```

Les commandes lisent les dossiers d'`autoload` et d'`autoload-dev` dans `composer.json`, les templates de `templates/`, et la base de données de `DATABASE_URL`. Pour en donner d'autres : `vendor/bin/eyrie-port convert src lib --templates=views --database=mysql`. `convert` refuse de s'exécuter lorsque des changements ne sont pas commités, ou lorsque Git ne connaît pas un des fichiers à convertir, afin que `git diff` montre la conversion, et rien d'autre. Les dossiers `vendor/`, `var/` et `node_modules/` du projet ne sont pas lus.

`phpstan/phpstan-doctrine` et `phpstan/phpstan-symfony` sont utilisés lorsqu'ils sont installés : ils connaissent plus de types, comme ceux de `$container->get()`.

| Doctrine | Converti en |
|---|---|
| Les entités mappées avec des attributs | [celles d'Eyrie](#les-entités) |
| `createQueryBuilder()`, `createQuery()`, même lorsqu'une requête est construite dans plusieurs méthodes | des [closures](queries.md) |
| Un repository | une classe qui reçoit la `Database`, avec le trait `FindsEntities` lorsque ses `find()`, `findBy()` ou `findOneBy()` sont utilisés |
| Un `EntityManagerInterface` ou un `ManagerRegistry` injecté | la `Database` |
| `persist()`, `remove()` et `flush()` | `insert()`, `delete()`, et [`track()`](writes.md) avec `save()` pour une entité chargée, puis modifiée |
| Une relation lue en PHP, dans Twig, par un voter ou par le serializer | [`include()`](relations.md#charger-les-relations) dans la requête qui charge l'entité, ou `#[MapEntity(include: [...])]` dans un contrôleur |
| `Collection` | un tableau |
| `$post->getAuthor() === $user` | une comparaison des clés primaires : chaque requête donne ses propres objets |
| `catch (OptimisticLockException $e)` | `catch (StaleEntityException $e)` |

## Relire le résultat

Le code d'origine reste au-dessus du code converti, dans un commentaire :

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

- **`@doctrine`** marque chaque original : comparez, puis supprimez le commentaire. Les entités n'en ont pas, `git diff` les montre.
- **`TODO eyrie:`** marque ce qui peut différer, ou ce qui a été laissé tel quel, avec la raison. Un `flush()` qui n'est pas compris reste en place ; celui pour lequel aucun changement n'a été trouvé est supprimé, avec ce commentaire.
- **Plusieurs gestionnaires d'entités :** le code qui en nomme un, comme `getManager('archive')`, reste en place. Un gestionnaire injecté par le nom de son argument, comme `$archiveEntityManager`, ressemble à celui par défaut : vérifiez qu'il reçoit la bonne `Database`.
- **`eyrie-port report`** liste ces commentaires, les classes de Doctrine encore importées, et la configuration à changer.

Exécutez ensuite votre standard de code, PHPStan avec [les règles d'Eyrie](code-tools.md), et vos tests.

## Enregistrer les chargements paresseux

Une relation absente d'`include()` lève une `Error` lorsqu'elle est lue. La conversion trouve les relations que lisent le code et les templates, mais pas celles qui se cachent derrière un nom de template dans une variable, par exemple. Enregistrez-les pendant que les tests de l'application s'exécutent avec Doctrine, avant de convertir. `LazyLoadRecorder` est un [middleware][middleware] de DBAL, que DoctrineBundle enregistre :

```yaml
# config/services.yaml
when@test:
    services:
        Eyrie\Bridge\Doctrine\LazyLoadRecorder:
            autoconfigure: true
            arguments: ['%kernel.project_dir%/var/eyrie-lazy-loads.jsonl']
```

`eyrie-port` lit `var/eyrie-lazy-loads.jsonl`, ou le fichier donné avec `--recorded`. Le fichier contient les chemins de votre code : enregistrez et convertissez sur la même machine, ou dans le même conteneur. Ni le SQL ni les valeurs ne sont enregistrés. Supprimez le service avant de convertir.

## Les entités

`eyrie-port` convertit les entités avec une règle pour [Rector][rector], 2.9.3 ou plus. Elle peut aussi s'exécuter seule, pour ne convertir que les entités :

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
- **Null :** le type suit la colonne. Une propriété obligatoire qui commençait à `null` est désormais non initialisée tant qu'elle n'a pas de valeur. `eyrie-port` modifie le code de l'entité qui attend encore `null` avant cela, comme les getters : `return $this->title ?? null;`.
- **Collections :** elles deviennent des tableaux, dans le constructeur aussi. `#[ORM\OrderBy]` et `indexBy` deviennent les arguments [`orderBy:` et `indexBy:`](relations.md#collections-triées-et-indexées) de la relation.
- **Autres propriétés :** Eyrie mappe chaque propriété. Celles que Doctrine ignorait portent `#[NotMapped]`.

## Ce qu'il reste à faire

Dans les entités, ce qui n'a pas d'équivalent conserve son attribut Doctrine, avec les arguments restant à traiter. Cherchez `ORM\` :

| Doctrine | Avec Eyrie |
|---|---|
| `cascade: ['persist']` | donnez chaque entité à [`insert()`](writes.md), qui les ordonne : `eyrie-port` le fait, l'argument peut ensuite être supprimé |
| `cascade: ['remove']`, `orphanRemoval`, `onDelete` | les clés étrangères de la base de données conservent leur `ON DELETE` ; sinon, supprimez vous-même les entités : `eyrie-port` le fait là où il convertit `remove()` |
| `fetch` | [`include()`](relations.md#charger-les-relations), dans chaque requête |
| `#[OrderBy]` sur une association, `indexBy` sur une association ou une colonne qui peut être nulle | la collection est triée par clé primaire : triez le tableau, ou écrivez une requête |
| `repositoryClass` | une classe à vous, qui reçoit la `Database`. `eyrie-port` supprime l'argument |
| `#[PrePersist]` et les autres callbacks | le constructeur, ou un [trigger](database.md) |
| un générateur d'identifiants | `Uuid::v7()` dans le constructeur |
| `simple_array` et vos propres types | un `array` stocké en [JSON](types.md#json), ou un [objet valeur](types.md#objets-valeur) |
| l'héritage (`#[InheritanceType]`) | aucun équivalent : ces entités ne sont pas converties |

Dans le reste de l'application :

| Doctrine | Avec Eyrie |
|---|---|
| Les listeners et les callbacks du cycle de vie | le code qui écrit l'entité, ou un [trigger](database.md) |
| `EntityType` dans un formulaire | un `ChoiceType` qui reçoit les entités, ou un data transformer |
| Les fixtures de DoctrineFixturesBundle | une commande qui appelle `insert()` |
| DAMADoctrineTestBundle | une [transaction annulée après chaque test](testing.md#annuler-chaque-test) |
| Du SQL natif | [`fetchAll()`, `execute()` et `fromSql()`](database.md#sql-brut) |
| Les exceptions de DBAL, comme `UniqueConstraintViolationException` | une `\PDOException`, que son `errorInfo` permet de distinguer |
| `DATE_DIFF()`, `INSTANCE OF`, une fonction DQL de l'application | une autre requête, ou [`fromSql()`](queries.md#des-entités-depuis-du-sql-brut) |

La règle seule ne modifie pas les méthodes qui utilisent une collection, comme `$this->comments->add($comment)` : PHPStan les signale.

Une colonne dont la propriété n'a pas de type n'est pas convertie : exécutez d'abord le set `doctrineCodeQuality` de Rector, qui ajoute les types.

## La configuration de Symfony

`eyrie-port` ne modifie pas la configuration. À la main :

- Installez le [bundle](symfony.md), qui lit `DATABASE_URL`.
- Dans `security.yaml`, nommez le provider `eyrie` au lieu d'`entity` : il a les mêmes `class` et `property`.
- Avec `auto_mapping` dans la validation, une relation qui n'est pas chargée vaut `null` pour le validateur, qui la refuse. Ajoutez `#[Assert\DisableAutoMapping]` aux relations des entités.
- À la fin, supprimez `doctrine.yaml`, les bundles et les paquets de Doctrine, puis PHPStan et Rector si vous ne les utilisiez pas avant.

## Se connecter à la même base de données

Eyrie lit la même `DATABASE_URL` que Doctrine dans Symfony. Une URL écrite pour Doctrine, comme `postgresql://app:secret@127.0.0.1:5432/app?serverVersion=16&charset=utf8`, est acceptée, mais sa query string est ignorée : `serverVersion` ne sert qu'à reconnaître MariaDB, et `charset`, `sslmode` et les autres options n'ont aucun effet. Voir [URL de connexion](configuration.md#url-de-connexion).

## Vérifier le résultat

`eyrie:schema:check` compare les entités avec la base de données ([migrations](migrations.md)). Trois différences sont normales :

- **Un index avec une condition** est recréé : Eyrie le reconnaît par son propre nom. Supprimez le précédent.
- **Les dates de SQLite** sont stockées dans un autre format : exécutez la migration qu'écrit `eyrie:migrations:generate`, qui les convertit.
- **Une séquence :** avec DBAL 3, Doctrine lisait les identifiants depuis une séquence, et la colonne n'a pas de valeur par défaut. Rien ne le signale avant le premier `insert()`, qui échoue. Déclarez la séquence :

```php
#[Column(default: "nextval('article_id_seq')")]
public private(set) int $id;
```

## À quoi s'attendre

Deux applications ont été converties pour tester l'outil, le 26 décembre 2026 :

| | [Symfony Demo][demo] | [La boutique du benchmark][shop] |
|---|---|---|
| Fichiers PHP | 46 | 9 |
| Parties converties | 28 | 17 |
| Points restants | 21, dont 5 dans la configuration | 10, dont 2 dans la configuration |
| Résultat, une fois les points traités | ses 54 tests passent sans les bundles de Doctrine | les mêmes réponses à 156 appels, et les mêmes lignes écrites, qu'avec Doctrine sur PostgreSQL |

Les points de Symfony Demo étaient ses fixtures, un transformer de formulaire, une vérification de la plateforme DBAL, un paginateur, les cascades, un test, et l'extension qui isole ses tests. Dans la boutique, une requête avec une fonction DQL de l'application a été laissée, et n'a pas été comparée.

[demo]: https://github.com/symfony/demo
[middleware]: https://www.doctrine-project.org/projects/doctrine-dbal/en/current/reference/architecture.html#middlewares
[naming]: https://www.doctrine-project.org/projects/doctrine-orm/en/current/reference/namingstrategy.html
[rector]: https://getrector.com
[shop]: https://github.com/Ostrel-php/Eyrie/tree/main/bench/shop
