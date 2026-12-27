---
title: Symfony
description: Utiliser Eyrie dans une application Symfony, avec le préchauffage du cache, une commande de lint et un panneau du profiler.
source_blob: ca70129dc1b9
---

Eyrie fournit un bundle Symfony, pour Symfony 8.2 et plus.

## Installation

Eyrie a son propre dépôt de recettes [Symfony Flex][flex], car les recettes contribuées de Symfony n'acceptent que les paquets sous licence MIT ou BSD. Déclarez-le une fois dans le `composer.json` de votre application. S'il a déjà une liste `endpoint`, pour Ostrel par exemple, ajoutez-y la première adresse :

```json
{
    "extra": {
        "symfony": {
            "endpoint": [
                "https://api.github.com/repos/Ostrel-php/eyrie-recipes/contents/index.json",
                "flex://defaults"
            ]
        }
    }
}
```

Installez ensuite Eyrie :

```bash
composer require ostrel-php/eyrie
```

La recette enregistre le bundle, crée `config/packages/eyrie.yaml` avec toutes les options, et montre dans `.env` comment définir `DATABASE_URL`.

### Sans Flex

Enregistrez le bundle dans `config/bundles.php` :

```php
return [
    // ...
    Eyrie\Bridge\Symfony\EyrieBundle::class => ['all' => true],
];
```

### Configuration

Par défaut, Eyrie se connecte à la base de données PostgreSQL, [MySQL](mysql.md), MariaDB ou [SQLite](sqlite.md) de `DATABASE_URL`. Chaque clé est optionnelle ; les valeurs ci-dessous sont celles par défaut, à part les exemples de `url`, `documents`, `ignored_tables` et `ignored_columns` :

```yaml
# config/packages/eyrie.yaml
eyrie:
    url: '%env(EYRIE_DATABASE_URL)%'             # par défaut : '%env(resolve:DATABASE_URL)%'
    persistent: false                            # true : conserve la connexion de chaque processus php-fpm
    request_database: Eyrie\Database             # la base de données des arguments de contrôleur et de UniqueEntity
    documents: '%env(MONGODB_URL)%'              # par défaut : null, voir Documents MongoDB plus bas
    request_documents: Eyrie\Document\DocumentStore
    paths: ['%kernel.project_dir%/src']          # les entités, et les requêtes à préchauffer et à vérifier
    migrations: '%kernel.project_dir%/migrations' # répertoire des migrations SQL
    ignored_tables: ['messenger_*']              # par défaut : []
    ignored_columns: ['users.legacy_code']       # par défaut : []
    functions: '%kernel.project_dir%/database'   # fonctions et procédures, un fichier .sql chacune
    ignored_functions: []
```

- **`paths`** est l'endroit où le préchauffage du cache et `eyrie:lint` cherchent les requêtes, et aussi celui où les migrations et `eyrie:schema:check` trouvent les entités. Une entité en dehors de ces chemins est invisible pour les migrations : sa table n'est jamais créée.
- **`url`** accepte les URL `postgresql://`, `mysql://`, `mariadb://` et `sqlite://`. Sa query string est ignorée, à part pour la détection de MariaDB par `serverVersion` : des options comme `?sslmode=require` ou `?charset=utf8` d'une `DATABASE_URL` de Doctrine n'ont aucun effet. Voir [URL de connexion](configuration.md#url-de-connexion).

`bin/console config:dump-reference eyrie` affiche chaque clé avec sa description. La [référence de configuration](configuration.md#bundle-symfony) donne leurs types et leurs valeurs par défaut.

## Utiliser la base de données

Injectez `Eyrie\Database` là où vous en avez besoin :

```php
use Eyrie\Database;

final readonly class UserRepository
{
    public function __construct(private Database $db)
    {
    }

    /** @return list<User> */
    public function adults(): array
    {
        return $this->db->from(User::class)->where(fn(User $u) => $u->age >= 18)->toList();
    }
}
```

Le service ne conserve aucun état lié à une requête HTTP : il peut être utilisé sans risque dans le mode worker de FrankenPHP.

## Filtrer selon l'utilisateur courant

Le [tenant](soft-delete-and-tenants.md#tenants) et les [filtres](queries.md#filtres-pour-toutes-les-requêtes) dépendent de la requête HTTP : construisez la base de données de la requête lorsqu'elle est nécessaire, à partir de l'utilisateur courant, au lieu de la stocker dans un service.

```php
use Eyrie\Database;
use App\Entity\User;
use Symfony\Bundle\SecurityBundle\Security;

final readonly class TenantDatabase
{
    public function __construct(private Database $db, private Security $security)
    {
    }

    public function get(): Database
    {
        $user = $this->security->getUser(); // null quand personne n'est connecté

        return $user instanceof User ? $this->db->forTenant($user->tenant) : $this->db;
    }
}
```

Sans utilisateur, c'est la base de données sans tenant : les pages publiques fonctionnent, et une requête sur une entité portant un `#[Tenant]` lève une exception, sans jamais retourner les lignes de tous les tenants. `$user->tenant` doit être chargé : le [fournisseur `eyrie`](#authentification) charge la relation marquée par `#[Tenant]`.

`forTenant()` lève `Eyrie\Exception\InvalidArgumentException` lorsque l'objet n'est ni une entité ni une valeur stockée sous forme d'entier ou de texte, comme un `Uuid` ou une backed enum. Chaque appel retourne une nouvelle copie, qui partage la connexion : rien ne passe d'une requête HTTP à la suivante en mode worker.

## Les entités dans les contrôleurs

Un argument de contrôleur typé par une entité reçoit celle que nomme la route. Sa clé primaire est le paramètre de la route qui porte le nom de l'argument, ou `id` :

```php
use App\Entity\Post;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

#[Route('/posts/{id}')]
public function show(Post $post): Response
```

Une autre propriété se nomme dans la route, avant l'argument, avec la [syntaxe de Symfony][route-mapping] :

```php
#[Route('/blog/{slug:post}')]
public function read(Post $post): Response
```

Le `#[MapEntity]` d'Eyrie nomme un autre paramètre, ou plusieurs propriétés :

```php
use Eyrie\Bridge\Symfony\Attribute\MapEntity;

#[Route('/posts/{post_id}/comments/{id}')]
public function comment(#[MapEntity(id: 'post_id')] Post $post, Comment $comment): Response

#[Route('/shops/{shop}/posts/{slug}')]
public function readInShop(#[MapEntity(mapping: ['shop' => 'shop', 'slug' => 'slug'])] Post $post): Response
```

- Une entité introuvable donne une 404, dont le texte en développement est le `message:` de `#[MapEntity]`. Un argument qui peut être nul, `?Post $post`, reçoit `null`.
- Le commentaire ci-dessus est lu par sa propre clé primaire : rien ne vérifie qu'il appartient à l'article. Comparez-les dans le contrôleur lorsque c'est important.
- Une entité dont la clé primaire a plusieurs colonnes a besoin d'un `mapping:`. Une relation, comme `shop` ci-dessus, est donnée par la clé primaire de son entité.
- Votre propre résolveur pour une entité passe en premier lorsque la route n'a qu'un `id` : sa priorité est 0 par défaut, et celle d'Eyrie -10. Lorsque la route nomme l'argument, comme `{post}` ou `{slug:post}`, ou avec `#[MapEntity]`, Eyrie passe en premier, à 110.
- Les relations ne sont pas chargées, sauf celles d'`include:`, comme `#[MapEntity(include: ['author', 'comments.author'])]`. Faites la requête dans le contrôleur lorsqu'il faut une closure d'[`include()`](relations.md#charger-les-relations), pour charger une partie d'une collection.
- `#[MapEntity(disabled: true)]` laisse l'argument aux autres résolveurs. Une classe qui n'est pas une entité d'Eyrie leur est toujours laissée, comme une entité encore gérée par Doctrine.

## Valeurs uniques

`#[UniqueEntity]` vérifie, pendant la [validation][validation], qu'aucune autre entité n'a la même valeur. Il a besoin de `symfony/validator` :

```php
use Eyrie\Bridge\Symfony\Validator\UniqueEntity;
use Eyrie\Mapping\Entity;
use Eyrie\Mapping\Unique;

#[Entity(table: 'users')]
#[UniqueEntity(['email'], message: 'The address {{ value }} is already used.')]
final class User
{
    public private(set) int $id;

    #[Unique]
    public string $email;
}
```

Plusieurs propriétés sont uniques ensemble : `#[UniqueEntity(['shop', 'slug'], errorPath: 'slug')]`. Une entité dont l'une d'elles vaut `null` est valide, sauf avec `ignoreNull: false`. Une entité lue depuis la base de données peut garder sa propre valeur : elle est reconnue par sa clé primaire, que la contrainte ne peut pas vérifier pour cette raison.

La vérification lit les mêmes lignes que la clé unique de la base de données :

- celles qu'un [filtre](queries.md#filtres-pour-toutes-les-requêtes) masque ;
- celles supprimées avec un [`#[SoftDelete]`](soft-delete-and-tenants.md#soft-delete), sauf si le `#[Unique]` les écarte, avec `where: 'deleted_at IS NULL'` ;
- dans le tenant de la requête, ou dans tous les tenants avec `allTenants: true`.

Gardez le [`#[Unique]`](migrations.md#décrire-les-tables) de la base de données : deux requêtes peuvent exécuter la vérification en même temps, avant que l'une ou l'autre n'écrive.

## Authentification

Le fournisseur `eyrie` charge les utilisateurs depuis une entité qui implémente `UserInterface`, et `PasswordAuthenticatedUserInterface` lorsqu'elle a un mot de passe. Il a besoin de `symfony/security-bundle` :

```yaml
# config/packages/security.yaml
security:
    password_hashers:
        App\Entity\User: auto
    providers:
        users:
            eyrie:
                class: App\Entity\User
                property: email               # ce que retourne getUserIdentifier()
                password_property: password   # facultatif
```

- Avec une session, l'utilisateur est relu à chaque requête, par clé primaire.
- `password_property` nomme la propriété qui contient le hash. Lorsque l'algorithme ou son coût change, Symfony hache de nouveau le mot de passe à la connexion suivante, et Eyrie écrit cette colonne seule. Sans cette option, ou lorsque la propriété est `readonly`, le hash précédent est gardé : déclarez-la `private(set)`.
- L'utilisateur est chargé avec la relation marquée par `#[Tenant]`, et aucune autre. Une entité qui a son propre `__serialize()` doit garder sa clé primaire dans la session.
- Le fournisseur lit les utilisateurs de **tous les tenants**, car le tenant vient en général de l'utilisateur. `property` doit alors être unique parmi eux tous : deux utilisateurs trouvés lèvent une `Eyrie\Exception\LogicException`. Mettez un `#[Unique]` sur cette seule propriété, que `eyrie:schema:check` signale car il ne contient pas le tenant, et `#[UniqueEntity(['email'], allTenants: true)]`. Lorsqu'une adresse peut servir dans plusieurs tenants, écrivez [votre propre fournisseur][user-provider], qui trouve d'abord le tenant, par exemple depuis l'hôte.

## La base de données d'une requête

`#[MapEntity]` et `#[UniqueEntity]` lisent le service `Eyrie\Database`. Une entité portant un [`#[Tenant]`](soft-delete-and-tenants.md#tenants) y lève une exception, car le tenant n'est pas choisi. Donnez-leur la base de données de la requête, ici celle du `TenantDatabase` [ci-dessus](#filtrer-selon-lutilisateur-courant) :

```yaml
# config/services.yaml
services:
    app.request_database:
        class: Eyrie\Database
        factory: ['@App\TenantDatabase', 'get']
        shared: false   # une pour chaque utilisation : jamais gardée pour la requête suivante

# config/packages/eyrie.yaml
eyrie:
    request_database: app.request_database
```

Un article d'un autre tenant est alors une 404, et une adresse est unique dans son tenant. Les [filtres](queries.md#filtres-pour-toutes-les-requêtes) de `filtered()` masquent de la même façon les entités des arguments ; `#[UniqueEntity]` lit les lignes qu'ils masquent.

## Les entités dans les formulaires

Un `ChoiceType` liste des entités, sans type particulier :

```php
$builder->add('category', ChoiceType::class, [
    'choices' => $this->db->from(Category::class)->orderBy(fn(Category $c) => $c->name)->toList(),
    'choice_value' => 'id',
    'choice_label' => 'name',
]);
```

## Cache et environnements

- Les requêtes traduites sont stockées dans `var/cache/<env>/eyrie`.
- `autoReload` suit `kernel.debug`. En debug, une requête est traduite de nouveau lorsque son fichier change. Sinon, le cache est considéré comme fiable, et vidé avec le cache de Symfony (`cache:clear`).
- `cache:warmup`, exécuté par `cache:clear`, traduit chaque requête de `paths` : la première requête HTTP n'en paie pas le coût. Une requête qui ne peut pas être traduite est ignorée sans faire échouer le préchauffage : `eyrie:lint` la signale.
- Le préchauffage n'ouvre pas la connexion : il s'exécute lors de la construction de l'image d'un conteneur, sans base de données.

## Vérifier les requêtes

`bin/console eyrie:lint` traduit chaque requête de `paths` et liste celles qui ne peuvent pas être traduites, avec leur fichier et leur ligne. Il n'écrit rien dans le cache, et se termine avec un code non nul lorsqu'il en trouve une : exécutez-le en CI.

## Profiler

En debug, le profiler web affiche un panneau Eyrie : les instructions de la requête avec leurs paramètres et leur durée, et combien de closures de requête ont été trouvées en mémoire, trouvées dans le cache de fichiers, ou traduites. Hors debug, aucune instruction n'est journalisée.

Le bundle n'a pas d'option pour votre propre [`QueryLogger`](../api/extension.md#querylogger).

## Migrations

`eyrie:migrations:generate`, `eyrie:migrations:run`, `eyrie:migrations:status` et `eyrie:schema:check` gèrent les tables des entités : voir [Migrations](migrations.md).

Le bundle enregistre aussi `Eyrie\Schema\Migrations` comme service, construit à partir de la configuration ci-dessus. Injectez-le pour exécuter les migrations depuis PHP, dans un script de déploiement ou un test :

```php
use Eyrie\Schema\Migrations;

final readonly class Deployer
{
    public function __construct(private Migrations $migrations)
    {
    }

    /** @return list<string> les migrations exécutées */
    public function migrate(): array
    {
        return $this->migrations->run();
    }
}
```

Le service `Database` est aussi disponible sous la forme du service public `eyrie`, un alias de `Eyrie\Database`.

## Documents MongoDB

Le [mapper de documents](documents.md), encore expérimental, a sa propre connexion. Son URL nomme la base de données :

```yaml
# config/packages/eyrie.yaml
eyrie:
    documents: '%env(MONGODB_URL)%'   # mongodb://user:password@mongodb:27017/shop?replicaSet=rs0
```

Injectez `Eyrie\Document\DocumentStore` là où vous en avez besoin. Une application qui n'utilise que MongoDB n'a pas à définir `DATABASE_URL`.

Ce que cette page décrit pour les entités s'applique aussi aux documents :

- `#[MapEntity]`, `#[UniqueEntity]` et le provider `eyrie` lisent l'attribut de la classe, `#[Entity]` ou `#[Document]`, pour choisir la base de données. `request_documents` est l'équivalent de `request_database`, avec un service de la classe `Eyrie\Document\DocumentStore`.
- `cache:warmup`, `eyrie:lint` et le panneau du profiler incluent les requêtes sur les documents.
- `eyrie:indexes:check` et `eyrie:indexes:create` remplacent les migrations : voir [Index](documents.md#index).

L'utilisateur et le mot de passe de l'URL sont ceux de la base de données qu'elle nomme. Quand ils sont définis dans `admin`, comme dans l'image Docker de MongoDB, ajoutez `authSource=admin` à ses options.

[flex]: https://symfony.com/doc/current/setup/flex.html
[route-mapping]: https://symfony.com/doc/current/routing.html#parameter-conversion
[validation]: https://symfony.com/doc/current/validation.html
[user-provider]: https://symfony.com/doc/current/security/user_providers.html#creating-a-custom-user-provider
