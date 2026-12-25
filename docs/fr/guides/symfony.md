---
title: Symfony
description: Utiliser Eyrie dans une application Symfony, avec le préchauffage du cache, une commande de lint et un panneau du profiler.
source_blob: db2b1f348256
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

Par défaut, Eyrie se connecte à la base de données PostgreSQL, [MySQL](mysql.md), MariaDB ou [SQLite](sqlite.md) de `DATABASE_URL`. Chaque clé est optionnelle ; les valeurs ci-dessous sont celles par défaut, à part les exemples de `url`, `ignored_tables` et `ignored_columns` :

```yaml
# config/packages/eyrie.yaml
eyrie:
    url: '%env(EYRIE_DATABASE_URL)%'             # par défaut : '%env(resolve:DATABASE_URL)%'
    persistent: false                            # true : conserve la connexion de chaque processus php-fpm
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
        $user = $this->security->getUser();
        if (!$user instanceof User) { // getUser() retourne une UserInterface, ou null lorsque personne n'est connecté
            throw new \LogicException('No user of the application is logged in');
        }

        return $this->db->forTenant($user->tenant);
    }
}
```

`forTenant()` lève `Eyrie\Exception\InvalidArgumentException` lorsque l'objet n'est ni une entité ni une valeur stockée sous forme d'entier ou de texte, comme un `Uuid` ou une backed enum. Chaque appel retourne une nouvelle copie, qui partage la connexion : rien ne passe d'une requête HTTP à la suivante en mode worker.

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

[flex]: https://symfony.com/doc/current/setup/flex.html
