---
title: Symfony
description: Utiliser Eyrie dans une application Symfony, avec le préchauffage du cache, une commande de lint et un panneau du profiler.
source_blob: 927135168b9b
---

Eyrie fournit un bundle Symfony, pour Symfony 8.2 et versions ultérieures.

## Installation

Enregistrez le bundle dans `config/bundles.php` :

```php
return [
    // ...
    Eyrie\Bridge\Symfony\EyrieBundle::class => ['all' => true],
];
```

Par défaut, Eyrie se connecte à la base de données PostgreSQL de `DATABASE_URL`. Pour en utiliser une autre, ou pour changer l'endroit où les requêtes sont recherchées :

```yaml
# config/packages/eyrie.yaml
eyrie:
    url: '%env(EYRIE_DATABASE_URL)%'   # default: '%env(DATABASE_URL)%'
    paths: ['%kernel.project_dir%/src'] # where the warm-up searches the queries
    migrations: '%kernel.project_dir%/migrations'
    ignored_tables: ['messenger_*']
    ignored_columns: ['users.legacy_code']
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
