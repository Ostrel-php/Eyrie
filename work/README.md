# Reprendre le travail

Notes de travail, au 17 décembre 2026. Ce dossier n'est ni dans le paquet Composer (`.gitattributes`), ni sur le site.

## Où en est le projet

- **0.11.0** (MySQL, MariaDB) est publiée : GitHub, Packagist, site, recette Flex.
- **0.12.0** (décidé le 24 décembre 2026) : `Query::page()`, l'upsert ([ADR 0026](../docs/adr/0026-upsert.md)), les filtres ([ADR 0027](../docs/adr/0027-query-filters.md)), le contrôle de compatibilité qui lit les règles Rector et PHPStan, et `Database::$compiler` marqué interne. Les filtres refusent une jointure ou une sous-requête sur une entité filtrée. Les filtres natifs `#[SoftDelete]` et `#[Tenant]` sont faits ([ADR 0028](../docs/adr/0028-native-filters.md)). Les verrous partagés et `NOWAIT` sont faits ([ADR 0029](../docs/adr/0029-shared-locks-and-nowait.md)). La relecture de l'API publique passe dans la 1.0.0.
- **0.12.1** : corrections de la code review de la 0.12 (tenant sur les jointures construites à l'exécution, `link()` et `unlink()`, `update()` sans changement sur MySQL, upsert refusé avec `#[SoftDelete]` et toujours en transaction, tenant de type objet).
- **1.0.0** : un essai dans un projet réel, qui n'existe pas encore ([feuille de route](../docs/roadmap.md)).
- **1.1.0** : l'ODM pour MongoDB, expérimental. [L'ADR 0025](../docs/adr/0025-document-mapper.md) reste au statut « Proposed ». Il passe après la 1.0 pour ne pas retarder le gel de l'API. `LambdaCompiler` et `Database::$compiler` sont internes : l'ODM peut les changer sans casser l'API.

## Décisions à confirmer avant de coder

L'ADR propose une réponse à chacune :

1. **Paquet :** l'ODM reste dans `ostrel-php/eyrie`, namespace `Eyrie\Document`, marqué expérimental.
2. **Noms :** `DocumentStore`, `DocumentQuery`, `#[Document]`, `#[ListOf]`, `#[StoredAs]`, commandes `eyrie:indexes:check` et `eyrie:indexes:create`.
3. **Condition à travers une référence** (`$o->customer->country === 'FR'`) : refusée, avec un message qui donne la requête à écrire.
4. **`insert()` de plusieurs documents :** tout ou rien, donc un replica set obligatoire, même à un seul serveur.
5. **Reporté à la version suivante :** modifier une liste sans la charger, interroger les éléments des listes.

## Étapes de l'ODM (1.1.0), une fois l'ADR validé

1. Passer l'ADR à « Accepted » ; la section 1.1.0 de la feuille de route existe déjà.
2. `LambdaCompiler` : demander une interface au lieu d'un `Dialect` SQL (la classe et `Database::$compiler` sont internes). Le parseur distingue `strtolower()` et `mb_strtolower()`. Augmenter `LambdaCompiler::FORMAT` (20 aujourd'hui) quand le résultat compilé change.
3. Attributs et métadonnées des documents, puis le traducteur : partir de la classe `Mql` de [odm/trials/lib.php](odm/trials/lib.php).
4. Lecture, écriture, `include()`, transactions, index.
5. `Warmer`, règle PHPStan, Symfony, Laravel, recette Flex.
6. Extension `mongodb` dans l'image PHP, MongoDB 8.0 et 9.0 dans `compose.yaml` et la CI. Sur PHP 8.6, l'image n'a pas `pecl` : voir [odm/Dockerfile.86](odm/Dockerfile.86).
7. Documentation dans les six langues, changelog, mesure de l'ORM avant et après (`make bench`).

## Le prototype MongoDB

Il a servi à écrire l'ADR. Ce n'est pas du code à livrer : il ne traduit que les conditions.

```bash
work/odm/run.sh oracle            # 56 conditions comparées à array_filter()
MONGO=8 PHP=8.4 work/odm/run.sh oracle
work/odm/run.sh index load        # crée 300 000 commandes, puis mesure les index
work/odm/run.sh read              # lecture ; demande les données de « index load »
work/odm/run.sh down              # supprime les serveurs
```

| Essai | Sujet |
|---|---|
| `oracle` | Mêmes résultats que PHP : 55 sur 56, `mb_strtolower()` excepté |
| `index` | Index ou lecture complète, `$lookup` ou deux requêtes, tri |
| `naive` | Ce qui arrive sans précaution : injections, null, types, casse |
| `write` | Insertions, transactions, conflits, `#[Version]`, index |
| `sparse` | Index unique avec des champs absents, serveur sans replica set |
| `read` | Vitesse de création des objets |
| `edge` | Tableaux à trous, UTF-8 invalide, grands entiers |
| `lost`, `http`, `info` | Connexion perdue, réutilisée, version du serveur : à lancer à la main, `run.sh` ne prépare pas tout ce qu'ils demandent |

Les résultats sont dans [odm/results](odm/results). Ceux de `lost`, `http` et `info` n'ont pas été enregistrés :

- après un redémarrage, l'extension rouvre la connexion seule (4 ms) ; pendant le démarrage du serveur, elle échoue, sauf avec `serverSelectionTryOnce=false` ;
- d'une requête HTTP à l'autre, la connexion est réutilisée : 1,24 ms puis 0,26 ms, mesuré avec `php -S` ;
- la version du serveur et le nom du replica set se lisent sans aller-retour (environ 15 microsecondes).

Versions vérifiées le 16 décembre 2026 : MongoDB 8.0 et 9.0, `ext-mongodb` 2.5.10 sur PHP 8.4, 8.5 et 8.6.

**Pas vérifié :** la vitesse face à Doctrine ODM, MongoDB 7.0 et 8.3, la réutilisation des connexions avec php-fpm et FrankenPHP. Les projections, les groupes et `include()` n'ont été essayés qu'avec des requêtes écrites à la main.

## Installer le projet sur un autre ordinateur

Il faut Docker, Git 2.29 ou plus (le dépôt utilise SHA-256), une clé SSH et `gh auth login` pour publier. PHP n'est pas nécessaire sur la machine.

```bash
git clone git@github.com:Ostrel-php/Eyrie.git && cd Eyrie
git log -1 --format='%an <%ae>'   # l'identité à reprendre dans git config user.name et user.email
make install
PHP_VERSION=8.5 make up
make qa
make test-mysql                   # MYSQL_VERSION=8.4 ou 9.7
make test-mariadb                 # MARIADB_VERSION=10.11, 11.4, 11.8 ou 12.3
```

`make help` donne les autres commandes.

## Publier une version

1. Dater la version dans `CHANGELOG.md` et commiter « Prepare x.y.z ».
2. `work/scripts/publish.sh x.y.z HEAD notes` affiche les notes, sans rien envoyer.
3. `work/scripts/publish.sh x.y.z HEAD` pousse `main`, attend la CI, puis crée le tag et la release. Packagist suit le tag.
4. Si la recette Flex change : `make recipe`, puis copier `var/recipes` dans le dépôt `Ostrel-php/eyrie-recipes`.
5. Essayer la version publiée dans une application Symfony neuve : `work/scripts/check-release.sh`, dont la version est en tête du fichier, après `make test-mysql` et `make test-mariadb`, qui démarrent les serveurs :

```bash
docker compose cp work/scripts/check-release.sh fpm:/tmp/check.sh
docker compose exec -T --user $(id -u):$(id -g) fpm sh /tmp/check.sh
```

Packagist fige les versions publiées : ne jamais déplacer un tag. Les versions 0.1.0 à 0.4.0 y ont été supprimées volontairement.

## Conventions

- **Méthode :** un ADR proposé, puis validé, puis le code. Chaque commit, push et publication est approuvé avant.
- **Noms :** propres à Eyrie plutôt que repris de Doctrine.
- **Code :** conditions Yoda de php-cs-fixer, PHPStan au niveau maximal. L'arbre de `src/Expression` ne dépend d'aucune base. Aucun état de requête dans des propriétés statiques, à cause de FrankenPHP en mode worker.
- **Documentation :** anglais dans `docs/`, traductions dans `docs/{fr,es,it,de,pt-br}`. Le français vouvoie ; l'espagnol, l'italien et l'allemand tutoient. Les termes techniques restent en anglais (flush, snapshot, commit, many-to-one). ADR, feuille de route et benchmark en anglais seulement.
- **Traductions :** `source_blob` contient le hash de la page anglaise traduite. `stamp('guides/queries')`, dans [scripts/doclib.py](scripts/doclib.py), le met à jour ; `make docs-translations` liste les pages en retard.
- **Benchmarks :** même façon d'écrire des deux côtés, un seul serveur démarré à la fois, on garde le meilleur tour.
