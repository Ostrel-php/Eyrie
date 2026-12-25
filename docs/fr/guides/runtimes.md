---
title: Cache et runtimes
description: Comment Eyrie met ses requêtes en cache sur php-fpm et FrankenPHP, y compris en mode worker.
source_blob: 3c23b3a0831a
---

Eyrie fonctionne sur php-fpm derrière nginx, sur [FrankenPHP][frankenphp] en mode classique, et sur FrankenPHP en mode worker. Chaque runtime a été vérifié avec PHP 8.4, 8.5 et 8.6.

## Mise en cache d'une requête

Traduire une closure implique de lire et d'analyser son fichier source : quelques millisecondes, une seule fois par closure. Le résultat est conservé à deux niveaux :

| Niveau | Durée de vie | Utilisé par |
|---|---|---|
| Mémoire | Le processus | Le mode worker, après la première requête |
| Fichiers PHP dans le répertoire de cache | Jusqu'à ce que le cache soit vidé | php-fpm et le mode classique de FrankenPHP, partagés par tous les processus via opcache |

Une closure est identifiée par sa place dans le code source : rien n'est donc analysé de nouveau une fois le cache chaud. Construire une requête avec quatre closures prend alors environ 5 µs depuis la mémoire et 15 µs depuis le cache de fichiers.

## Préchauffer le cache

La première requête qui utilise une closure paie sa traduction. Pour la payer plutôt au déploiement, traduisez toutes les requêtes de l'application dans le cache :

```php
use Eyrie\Database;

$result = $db->warm([__DIR__.'/src']);   // ['compiled' => 42, 'errors' => []]
```

Le bundle Symfony le fait lors de `cache:warmup`, et le service provider Laravel lors de `php artisan optimize`. Le préchauffage trouve les closures écrites directement dans une requête (`->where(fn(User $u) => ...)`) dont le paramètre est typé avec une entité. Une closure d'abord stockée dans une variable est traduite à sa première exécution.

Les closures qui ne peuvent pas être traduites sont signalées avec leur fichier et leur ligne : exécutez `bin/console eyrie:lint` ou `php artisan eyrie:warm` en CI pour les trouver avant la production. La [référence de configuration](configuration.md#commandes) fait la correspondance entre ces commandes pour chaque intégration.

### Sans framework

À chaque déploiement, videz le répertoire de cache, puis préchauffez-le. Un petit script fait les deux, et se termine avec un code non nul lorsqu'une requête ne peut pas être traduite, ce qui arrête le déploiement :

```php
<?php
// bin/warm.php
use Eyrie\Database;

require dirname(__DIR__).'/vendor/autoload.php';

$cacheDir = dirname(__DIR__).'/var/eyrie';

// les closures traduites de la version précédente
array_map(unlink(...), glob($cacheDir.'/*.php') ?: []);

// la closure n'est pas appelée : le préchauffage n'a pas besoin de la base de données
$db = new Database(static fn (): \PDO => throw new \LogicException('Not needed to warm up'), $cacheDir, autoReload: false, driver: 'pgsql');

$result = $db->warm([dirname(__DIR__).'/src']);
foreach ($result['errors'] as $error) {
    fwrite(\STDERR, $error."\n");
}
echo $result['compiled']." query closure(s) translated\n";

exit([] === $result['errors'] ? 0 : 1);
```

```bash
php bin/warm.php
```

Donnez le même `driver` que l'application : le SQL écrit dans le cache en dépend. Exécutez le script avec l'utilisateur qui exécute PHP, ou rendez le répertoire de cache accessible en écriture pour lui.

## Développement et production

Par défaut, Eyrie vérifie la date de modification du fichier source et traduit de nouveau une closure lorsque son fichier change. En production, désactivez cette vérification et videz le répertoire de cache à chaque déploiement :

```php
$db = new Database($pdo, $cacheDirectory, autoReload: false);
```

Avec `autoReload: false`, une closure dont le fichier a changé conserve sa traduction précédente jusqu'à ce que le cache soit vidé. Le bundle Symfony suit `kernel.debug`, et le service provider Laravel `APP_DEBUG`.

## Connexions persistantes

Sur php-fpm, chaque requête ouvre sa propre connexion à PostgreSQL : environ 5 ms, souvent plus que les requêtes de la page. Une connexion persistante est conservée par le processus php-fpm pour ses requêtes suivantes :

```yaml
# config/packages/eyrie.yaml
eyrie:
    persistent: true
```

Dans Laravel, définissez `EYRIE_PERSISTENT=true`. Sans framework, donnez `[\PDO::ATTR_PERSISTENT => true]` à l'objet `PDO` créé dans la closure reçue par `Database` :

```php
$db = new Database(
    static fn (): \PDO => \PDO::connect('pgsql:host=db;dbname=app', 'app', 'secret', [\PDO::ATTR_PERSISTENT => true]),
    $cacheDirectory,
    autoReload: false,
);
```

Une connexion persistante peut encore contenir l'état de la requête précédente. Eyrie la prépare chaque fois que sa closure retourne une connexion, ce qui arrive à la première instruction de chaque objet `Database`, donc une fois par requête sur php-fpm :

- **PostgreSQL :** `DISCARD ALL`, lorsque la connexion est persistante. Cela supprime les tables temporaires, les requêtes préparées, les réglages de session et les verrous consultatifs de la requête précédente.
- **MySQL et MariaDB :** les réglages de session d'Eyrie sont redéfinis (mode SQL, fuseau horaire UTC, collation). Les tables temporaires et les variables utilisateur de la requête précédente sont conservées.
- **SQLite :** les clés étrangères sont activées, et les fonctions PHP d'Eyrie sont enregistrées.

Si la préparation de la connexion échoue avec une `\PDOException`, comme avec une connexion persistante fermée par le serveur, Eyrie appelle la closure une fois de plus et prépare la nouvelle connexion. Une connexion donnée sous forme d'objet `PDO`, au lieu d'une closure, est préparée une seule fois dans le constructeur, sans `DISCARD ALL`.

PostgreSQL détient alors une connexion pour chaque processus php-fpm : son `max_connections` doit être supérieur à leur nombre. Le mode worker conserve de toute façon sa connexion.

## Mode worker

En mode worker, créez l'objet `Database` une seule fois, avant la boucle des requêtes :

```php
use Eyrie\Database;

// pgsql par défaut : ajoutez driver: 'mysql', 'mariadb' ou 'sqlite' pour les autres bases de données. Une closure qui ouvre
// une connexion d'un autre driver lève Eyrie\Exception\LogicException à la première instruction.
$db = new Database(static fn() => new \PDO($dsn, $user, $password), $cacheDirectory, autoReload: false);

while (frankenphp_handle_request(static fn() => handle($db))) {
    gc_collect_cycles();
}
```

Eyrie ne conserve rien de lié à une requête : son cache en mémoire ne contient que des closures traduites, et leur nombre est borné par votre code source, la mémoire reste donc stable d'une requête à l'autre.

Eyrie ouvre la connexion pour la première instruction : créer l'objet `Database` n'a pas besoin de la base de données.

La base de données peut fermer la connexion d'un worker : un redémarrage, un délai d'expiration, un proxy. Avec une closure qui crée la connexion, comme ci-dessus, Eyrie la vérifie avant une instruction qui suit une seconde d'inactivité ou une erreur, et la rouvre lorsqu'elle est perdue. Aucune instruction n'est exécutée deux fois, et une transaction ne continue jamais sur une autre connexion : l'instruction qui perd sa connexion lève sa `PDOException`. Un objet `PDO` donné à la place de la closure n'est jamais remplacé.

En détail, avant une instruction qui s'exécute en dehors d'une transaction ouverte par Eyrie, la connexion est vérifiée avec `SELECT 1` lorsque l'instruction précédente a échoué, ou lorsqu'aucune instruction ne s'est exécutée depuis plus d'une seconde et qu'aucune transaction n'est ouverte sur la connexion. Si la vérification échoue, la closure est appelée de nouveau et la nouvelle connexion est préparée comme décrit dans [Connexions persistantes](#connexions-persistantes). À l'intérieur de `$db->transaction()`, la connexion n'est jamais vérifiée ni remplacée.

Le bundle Symfony et le service provider Laravel fournissent une telle closure. Ouvrez vos transactions avec `$db->transaction()`, pas sur l'objet `PDO`, afin qu'Eyrie en ait connaissance.

[frankenphp]: https://frankenphp.dev/
