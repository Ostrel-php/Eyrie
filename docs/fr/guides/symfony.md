---
title: Symfony
description: Utiliser Eyrie dans une application Symfony, avec le préchauffage du cache, une commande de lint et un panneau du profiler.
source_blob: 6d8ec5825c91
---

Eyrie fournit un bundle Symfony, pour Symfony 8.2 et versions ultérieures.

## Installation

Eyrie a son propre dépôt de recettes [Symfony Flex][flex], car les recettes contribuées de Symfony n'acceptent que les paquets sous licence MIT ou BSD. Déclarez-le une fois dans le `composer.json` de votre application. Si elle a déjà une liste `endpoint`, pour Ostrel par exemple, ajoutez-y la première adresse :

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

Par défaut, Eyrie se connecte à la base de données PostgreSQL, [MySQL](mysql.md), MariaDB ou [SQLite](sqlite.md) de `DATABASE_URL`. Pour en utiliser une autre, ou pour changer l'endroit où les requêtes sont recherchées :

```yaml
# config/packages/eyrie.yaml
eyrie:
    url: '%env(EYRIE_DATABASE_URL)%'   # default: '%env(DATABASE_URL)%'
    persistent: false                  # true: keeps the connection on php-fpm
    paths: ['%kernel.project_dir%/src'] # where the warm-up searches the queries
    migrations: '%kernel.project_dir%/migrations'
    ignored_tables: ['messenger_*']
    ignored_columns: ['users.legacy_code']
    functions: '%kernel.project_dir%/database'
    ignored_functions: []
```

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

Le service ne conserve aucun état lié à une requête : il peut être utilisé sans risque dans le mode worker de FrankenPHP.

## Filtrer selon l'utilisateur courant

Le [tenant](queries.md#soft-delete-et-tenants) et les [filtres](queries.md#filtres-pour-toutes-les-requêtes) dépendent de la requête HTTP : construisez la base de données de la requête HTTP quand vous en avez besoin, à partir de l'utilisateur courant, au lieu de la stocker dans un service.

```php
use Eyrie\Database;
use Symfony\Bundle\SecurityBundle\Security;

final readonly class TenantDatabase
{
    public function __construct(private Database $db, private Security $security)
    {
    }

    public function get(): Database
    {
        $user = $this->security->getUser() ?? throw new \LogicException('No user is logged in');

        return $this->db->forTenant($user->tenant);
    }
}
```

Chaque appel retourne une nouvelle copie, qui partage la connexion : rien ne passe d'une requête HTTP à la suivante en mode worker.

## Cache et environnements

- Les requêtes traduites sont stockées dans `var/cache/<env>/eyrie`.
- En debug, une requête est traduite à nouveau quand son fichier change. Sinon, le cache est considéré comme fiable, et il est vidé avec le cache de Symfony.
- `cache:warmup`, lancé par `cache:clear`, traduit toutes les requêtes de `paths` : la première requête HTTP n'en paie pas le coût.

## Vérifier les requêtes

`bin/console eyrie:lint` traduit toutes les requêtes de `paths` et liste celles qui ne peuvent pas être traduites, avec leur fichier et leur ligne. La commande échoue dès qu'elle en trouve une : lancez-la en CI.

## Profiler

En debug, le profiler web affiche un panneau Eyrie : les instructions de la requête HTTP avec leurs paramètres et leur durée, et le nombre de closures de requête trouvées en mémoire, trouvées dans le cache de fichiers, ou traduites.

## Migrations

`eyrie:migrations:generate`, `eyrie:migrations:run`, `eyrie:migrations:status` et `eyrie:schema:check` gèrent les tables des entités : voir [Migrations](migrations.md).

[flex]: https://symfony.com/doc/current/setup/flex.html
