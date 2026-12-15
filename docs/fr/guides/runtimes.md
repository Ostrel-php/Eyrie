---
title: Cache et runtimes
description: Comment Eyrie met ses requêtes en cache sur php-fpm et FrankenPHP, y compris en mode worker.
source_blob: 207aad9cc7ed
---

Eyrie fonctionne sur php-fpm derrière nginx, sur [FrankenPHP][frankenphp] en mode classique, et sur FrankenPHP en mode worker. Chaque runtime a été vérifié avec PHP 8.4, 8.5 et 8.6.

## Mise en cache d'une requête

Traduire une closure implique de lire et d'analyser son fichier source : quelques millisecondes, une seule fois par closure. Le résultat est conservé à deux niveaux :

| Niveau | Durée de vie | Utilisé par |
|---|---|---|
| Mémoire | Le processus | Le mode worker, après la première requête |
| Fichiers PHP dans le répertoire de cache | Jusqu'au vidage du cache | php-fpm et FrankenPHP en mode classique, partagés par tous les processus via opcache |

Une closure est identifiée par son emplacement dans le code source : une fois le cache chaud, plus rien n'est analysé. Construire une requête avec quatre closures prend alors environ 5 µs depuis la mémoire et 15 µs depuis le cache de fichiers.

## Préchauffer le cache

La première requête HTTP qui utilise une closure paie sa traduction. Pour la payer plutôt au déploiement, traduisez toutes les requêtes de l'application dans le cache :

```php
$result = $db->warm([__DIR__.'/src']);   // ['compiled' => 42, 'errors' => []]
```

Le bundle Symfony le fait lors de `cache:warmup`, et le service provider Laravel lors de `php artisan optimize`. Le préchauffage trouve les closures écrites directement dans une requête (`->where(fn(User $u) => ...)`) dont le paramètre est typé par une entité. Une closure d'abord stockée dans une variable est traduite à sa première exécution.

Les closures impossibles à traduire sont signalées avec leur fichier et leur ligne : lancez `bin/console eyrie:lint` ou `php artisan eyrie:warm` en CI pour les trouver avant la production.

## Développement et production

Par défaut, Eyrie vérifie la date de modification du fichier source et traduit à nouveau une closure quand son fichier change. En production, désactivez cette vérification et videz le répertoire de cache à chaque déploiement :

```php
$db = new Database($pdo, $cacheDirectory, autoReload: false);
```

## Connexions persistantes

Sur php-fpm, chaque requête HTTP ouvre sa propre connexion à PostgreSQL : environ 5 ms, souvent plus que les requêtes SQL de la page. Une connexion persistante est gardée par le processus php-fpm pour ses requêtes suivantes :

```yaml
# config/packages/eyrie.yaml
eyrie:
    persistent: true
```

Dans Laravel, définissez `EYRIE_PERSISTENT=true`. Sans framework, donnez `[\PDO::ATTR_PERSISTENT => true]` à l'objet `PDO` créé dans la closure reçue par `Database`. Eyrie remet la connexion à zéro au début de chaque requête, et la rouvre si elle a été perdue.

PostgreSQL garde alors une connexion par processus php-fpm : son `max_connections` doit être supérieur à leur nombre. Le mode worker conserve de toute façon sa connexion.

## Mode worker

En mode worker, créez l'objet `Database` une seule fois, avant la boucle de traitement des requêtes :

```php
$db = new Database(static fn() => new \PDO($dsn, $user, $password), $cacheDirectory);

while (frankenphp_handle_request(static fn() => handle($db))) {
    gc_collect_cycles();
}
```

Eyrie ne conserve rien de lié à une requête : son cache mémoire ne contient que des closures traduites, et leur nombre est borné par votre code source, si bien que la mémoire reste stable d'une requête à l'autre.

Eyrie ouvre la connexion à la première instruction : créer l'objet `Database` ne nécessite pas la base de données.

La base de données peut fermer la connexion d'un worker : redémarrage, délai d'inactivité, proxy. Avec une closure qui crée la connexion, comme ci-dessus, Eyrie la vérifie avant une instruction qui suit une seconde d'inactivité ou une erreur, et la rouvre si elle est perdue. Aucune instruction n'est exécutée deux fois, et une transaction ne continue jamais sur une autre connexion : l'instruction qui perd sa connexion lève sa `PDOException`. Un objet `PDO` donné à la place de la closure n'est jamais remplacé.

Le bundle Symfony et le service provider Laravel fournissent une telle closure. Ouvrez vos transactions avec `$db->transaction()`, et non sur l'objet `PDO`, pour qu'Eyrie en ait connaissance.

[frankenphp]: https://frankenphp.dev/
