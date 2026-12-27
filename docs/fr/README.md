<!-- source_blob: 90f4b9ee074e -->
<h1 align="center">
  <picture>
    <source media="(prefers-color-scheme: dark)" srcset="../assets/logo-dark.svg">
    <img src="../assets/logo.svg" alt="Eyrie" width="448">
  </picture>
</h1>

<p align="center">
  <a href="https://github.com/Ostrel-php/Eyrie/actions/workflows/ci.yaml"><img src="https://github.com/Ostrel-php/Eyrie/actions/workflows/ci.yaml/badge.svg?branch=main" alt="CI"></a>
  <a href="https://ostrel-php.github.io/Eyrie/coverage/"><img src="https://img.shields.io/endpoint?url=https%3A%2F%2Fostrel-php.github.io%2FEyrie%2Fcoverage.json" alt="Code coverage"></a>
  <a href="https://packagist.org/packages/ostrel-php/eyrie"><img src="https://img.shields.io/packagist/v/ostrel-php/eyrie" alt="Packagist version"></a>
  <img src="https://img.shields.io/badge/PHP-8.4%20%7C%208.5%20%7C%208.6-777bb4" alt="PHP 8.4, 8.5, 8.6">
  <img src="https://img.shields.io/badge/databases-PostgreSQL%20%7C%20MySQL%20%7C%20MariaDB%20%7C%20SQLite-336791" alt="PostgreSQL, MySQL, MariaDB, SQLite">
  <img src="https://img.shields.io/badge/PHPStan-level%20max-brightgreen" alt="PHPStan level max">
  <a href="../../LICENSE"><img src="https://img.shields.io/packagist/l/ostrel-php/eyrie" alt="License"></a>
  <a href="https://ostrel-php.github.io/Eyrie/fr/"><img src="https://img.shields.io/badge/docs-ostrel--php.github.io%2FEyrie-ff8a42" alt="Documentation"></a>
</p>

[English][en] | **Français** | [Español][es] | [Italiano][it] | [Deutsch][de] | [Português (Brasil)][pt-br]

Eyrie est un ORM pour PHP dans l'esprit de LINQ to Entities : les requêtes sont de simples closures PHP, vérifiées par votre IDE et par l'analyse statique, puis traduites en SQL. Il fait partie de l'écosystème [Ostrel][ostrel].

> **Statut :** Eyrie suit le versionnage sémantique depuis la 1.0 : une version mineure ou corrective ne casse pas l'API publique. Vous venez de la 0.12 ? Lisez [UPGRADE-1.0.md](../../UPGRADE-1.0.md).

## Pourquoi Eyrie ?

- **Les requêtes sont du PHP :** aucune chaîne DQL. `fn(User $u) => $u->age >= $min` bénéficie de l'autocomplétion, du refactoring et de la vérification des types.
- **Les documents aussi :** les mêmes closures interrogent [MongoDB][documents], avec des objets embarqués et des listes (expérimental).
- **Rapide par défaut :** chaque closure est traduite une seule fois, puis servie depuis la mémoire (mode worker) ou depuis un cache de fichiers adossé à opcache (php-fpm).
- **Des échecs explicites :** une expression impossible à traduire lève une `UntranslatableExpression` avec son fichier et sa ligne, à la première exécution de la requête ou lors du préchauffage du cache. La règle PHPStan et la commande `eyrie:lint` du bundle Symfony la signalent avant même l'exécution du code. Rien n'est évalué en mémoire à votre insu.
- **La sémantique de PHP est conservée :** `$u->nickname !== 'ada'` correspond aussi aux lignes dont `nickname` vaut `NULL`, comme en PHP.
- **Vos entités sont le schéma :** des migrations SQL générées à partir d'elles, et une vérification de la base de données pour la CI. Aucun autre outil n'est nécessaire.
- **Indépendant du runtime :** fonctionne avec [FrankenPHP][frankenphp] (y compris en mode worker) et avec php-fpm + nginx.
- **Prêt pour votre framework :** un bundle Symfony, un service provider Laravel et un bridge [Ostrel][ostrel], tous optionnels.

## Un aperçu

```php
$users = $db->from(User::class)
    ->where(fn(User $u) => $u->age >= $min && str_starts_with($u->email, $prefix))
    ->orderByDescending(fn(User $u) => $u->createdAt)
    ->select(fn(User $u) => new UserSummary($u->id, label: $u->firstName . ' ' . $u->lastName))
    ->take(20)
    ->toList();
```

`$min`, `$prefix` et la classe `UserSummary` sont vos propres valeurs et votre propre classe : le [guide de démarrage][getting-started] construit un exemple complet, de l'entité à la première requête.

À partir de PHP 8.5, l'opérateur pipe fonctionne aussi dans les requêtes :

```php
->where(fn(User $u) => ($u->email |> trim(...) |> strtolower(...)) === $email)
```

## Prérequis

- PHP 8.4.28 ou supérieur sur la branche 8.4, 8.5.13 ou supérieur sur la branche 8.5, ou PHP 8.6
- PostgreSQL avec l'extension `pdo_pgsql`, [MySQL][mysql] 8.4 ou MariaDB 10.11 avec `pdo_mysql`, ou [SQLite][sqlite] 3.40 avec `pdo_sqlite`
- Pour les documents : MongoDB 8.0 avec l'extension `mongodb`
- L'extension `mbstring`
- Optionnel : Symfony 8.2, Laravel 13 ou Ostrel 1.0

## Installation

```bash
composer require ostrel-php/eyrie
```

Dans une application Symfony, déclarez d'abord le [dépôt de recettes d'Eyrie][recipes] : Flex enregistre alors le bundle et crée sa configuration. Laravel découvre le service provider. Le [site de documentation][site] a un guide pour chacun.

## Développement

Tout s'exécute dans Docker. `PHP_VERSION` choisit la version de PHP (par défaut : 8.4).

```bash
make install
make up                     # RUNTIME=fpm (par défaut), frankenphp ou frankenphp-worker
make test
make smoke
PHP_VERSION=8.6 make up test
docker compose run --rm php php bench/compile.php
make help                   # toutes les cibles
```

Pour proposer une modification, lisez [CONTRIBUTING.md](../../CONTRIBUTING.md). Pour signaler une faille de sécurité, lisez [SECURITY.md](../../SECURITY.md).

## Documentation

Les guides sont sur le [site de documentation][site]. Les documents de conception sont en anglais :

- [Roadmap][roadmap]
- [Benchmark face à Doctrine][benchmark]
- [Architecture Decision Records][adr]

## Licence

Eyrie est distribué sous [Mozilla Public License 2.0][license] (MPL-2.0).

[en]: ../../README.md
[es]: ../es/README.md
[it]: ../it/README.md
[de]: ../de/README.md
[pt-br]: ../pt-br/README.md
[ostrel]: https://github.com/Ostrel-php/ostrel
[frankenphp]: https://frankenphp.dev/
[site]: https://ostrel-php.github.io/Eyrie/
[getting-started]: https://ostrel-php.github.io/Eyrie/fr/getting-started/
[documents]: https://ostrel-php.github.io/Eyrie/fr/guides/documents/
[mysql]: https://ostrel-php.github.io/Eyrie/fr/guides/mysql/
[sqlite]: https://ostrel-php.github.io/Eyrie/fr/guides/sqlite/
[recipes]: https://github.com/Ostrel-php/eyrie-recipes
[roadmap]: ../roadmap.md
[adr]: ../adr/
[benchmark]: ../benchmark.md
[changelog]: ../../CHANGELOG.md
[license]: ../../LICENSE
