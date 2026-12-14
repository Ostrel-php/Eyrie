<!-- source_blob: a3ea89cd3e04 -->
<h1 align="center">
  <picture>
    <source media="(prefers-color-scheme: dark)" srcset="../assets/logo-dark.svg">
    <img src="../assets/logo.svg" alt="Eyrie" width="448">
  </picture>
</h1>

[English][en] | **Français** | [Español][es] | [Italiano][it] | [Deutsch][de] | [Português (Brasil)][pt-br]

Eyrie est un ORM pour PHP dans l'esprit de LINQ to Entities : les requêtes sont de simples closures PHP, vérifiées par votre IDE et par l'analyse statique, puis traduites en SQL. Il fait partie de l'écosystème [Ostrel][ostrel].

> **Statut :** Eyrie est un spike technique. Rien n'est encore publié et toute l'API peut changer.

## Pourquoi Eyrie ?

- **Les requêtes sont du PHP :** aucune chaîne DQL. `fn(User $u) => $u->age >= $min` bénéficie de l'autocomplétion, du refactoring et de la vérification des types.
- **Rapide par défaut :** chaque closure est traduite une seule fois, puis servie depuis la mémoire (mode worker) ou depuis un cache de fichiers adossé à opcache (php-fpm).
- **Des échecs explicites :** une expression impossible à traduire lève une exception à la compilation, avec son fichier et sa ligne. Rien n'est évalué en mémoire à votre insu.
- **La sémantique de PHP est conservée :** `$u->nickname !== 'ada'` correspond aussi aux lignes dont `nickname` vaut `NULL`, comme en PHP.
- **Indépendant du runtime :** fonctionne avec [FrankenPHP][frankenphp] (y compris en mode worker) et avec php-fpm + nginx.

## Un aperçu

```php
$users = $db->from(User::class)
    ->where(fn(User $u) => $u->age >= $min && str_starts_with($u->email, $prefix))
    ->orderByDescending(fn(User $u) => $u->createdAt)
    ->select(fn(User $u) => new UserSummary($u->id, label: $u->firstName . ' ' . $u->lastName))
    ->take(20)
    ->toList();
```

À partir de PHP 8.5, l'opérateur pipe fonctionne aussi dans les requêtes :

```php
->where(fn(User $u) => ($u->email |> trim(...) |> strtolower(...)) === $email)
```

## Prérequis

- PHP 8.4.28 ou supérieur sur la branche 8.4, 8.5.13 ou supérieur sur la branche 8.5, ou PHP 8.6
- PostgreSQL (d'autres bases de données suivront)

## Développement

Tout s'exécute dans Docker. `PHP_VERSION` choisit la version de PHP (par défaut : 8.4).

```bash
make install
make up                     # RUNTIME=fpm (default), frankenphp or frankenphp-worker
make test
make smoke
PHP_VERSION=8.6 make up test
docker compose run --rm php php bench/compile.php
make help                   # every target
```

## Documentation

Les guides sont sur le [site de documentation][site]. Les documents de conception sont disponibles en anglais uniquement.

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
[roadmap]: ../roadmap.md
[adr]: ../adr/
[benchmark]: ../benchmark.md
[license]: ../../LICENSE
