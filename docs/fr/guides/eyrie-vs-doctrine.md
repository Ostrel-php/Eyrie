---
title: Eyrie face à Doctrine
description: Ce que propose chaque ORM, fonctionnalité par fonctionnalité, avec les différences mesurées.
source_blob: 0e37ddc08627
---

Eyrie et Doctrine ORM mappent tous deux des objets PHP sur des tables, avec des conceptions différentes. Eyrie écrit les requêtes sous forme de closures PHP, écrit de manière explicite et versionne les procédures stockées, les fonctions et les triggers avec le schéma. Doctrine apporte une unit of work, l'héritage, des événements et davantage de bases de données. Les deux suivent le versionnage sémantique : Eyrie depuis la 1.0, Doctrine ORM dans ses versions 3.x. Cette page les compare pour vous aider à choisir ; [Venir de Doctrine](doctrine.md) montre comment convertir une application.

La comparaison est faite avec Doctrine ORM 3.8, DBAL 4.6 et Migrations 3.9, à partir de leur code source et de leur documentation. Un point marqué *Non vérifié* n'a pas été vérifié du côté de Doctrine.

## En un coup d'œil

**Uniquement dans Eyrie :** des requêtes sous forme de closures PHP vérifiées par l'IDE et PHPStan, la sémantique de null de PHP, un seul `INSERT` multi-lignes par classe, l'upsert sur quatre bases de données, le soft delete et les tenants vérifiés lors des écritures, les procédures stockées, fonctions et triggers générés par les migrations, des résultats de `groupBy()` typés.

**Uniquement dans Doctrine :** unit of work, identity map, lazy loading et cascades, héritage d'entités, événements de cycle de vie et listeners, caches de résultats et de second niveau, migrations descendantes, SQL Server, Oracle et Db2.

## En images

Le micro-benchmark a été mesuré avec `make bench` le 25 décembre 2026 ; la boutique de `bench/shop` par le workflow Benchmark, sur un runner de GitHub Actions. La [page du benchmark][benchmark] donne la méthode.

![Écrire une requête : une closure face à une chaîne DQL](../../assets/comparison/eyrie-vs-doctrine-1-writing-queries.webp)

![Le SQL envoyé à PostgreSQL pour insérer 1 000 entités](../../assets/comparison/eyrie-vs-doctrine-2-sql.webp)

![Temps médians du micro-benchmark](../../assets/comparison/eyrie-vs-doctrine-3-micro-benchmark.webp)

![La même boutique Symfony écrite avec chaque ORM](../../assets/comparison/eyrie-vs-doctrine-4-symfony-app.webp)

![Filtres optionnels : des closures face au QueryBuilder](../../assets/comparison/eyrie-vs-doctrine-5-query-builder-filters.webp)

![Regroupement : des closures face au QueryBuilder](../../assets/comparison/eyrie-vs-doctrine-6-query-builder-group-by.webp)

![Tenants et soft delete : des attributs face à un SQLFilter](../../assets/comparison/eyrie-vs-doctrine-7-soft-delete-and-tenants.webp)

![Importer un flux : upsert() face à find, persist et flush](../../assets/comparison/eyrie-vs-doctrine-8-upsert.webp)

## Fonctionnalité par fonctionnalité

*Oui* : pris en charge. *Avec limites* : pris en charge, avec les limites indiquées. *SQL brut uniquement* : possible avec du SQL écrit à la main. *Extension* : dans un paquet séparé. *Non* : non pris en charge. *Prévu* : décidé dans un ADR, pas encore publié. *Non vérifié* : non vérifié.

### Écrire des requêtes

| Fonctionnalité | Eyrie | Doctrine |
|---|---|---|
| Requêtes sous forme de closures PHP | **Oui** : le cœur de la conception : autocomplétion, refactoring, vérification des types | **Non** : des chaînes DQL ou un QueryBuilder de chaînes |
| Langage de requête en chaînes | **Non** : rejeté par conception (ADR 0003) | **Oui** : DQL : SELECT, UPDATE, DELETE (pas d'INSERT) |
| Query builder fluide | **Oui** : `Query` immuable, réutilisable comme base | **Oui** : QueryBuilder de l'ORM avec `Expr` ; QueryBuilder de DBAL au niveau SQL |
| Repositories, `findBy()`, Criteria | **Avec limites** : pas de classe de base : une classe à vous qui reçoit `Database` | **Oui** : `find`, `findBy`, `findOneBy`, finders magiques, `matching()` |
| Erreurs dans une requête | **Oui** : le code non traduisible lève une exception avec son fichier et sa ligne ; règle PHPStan | **Avec limites** : DQL analysé à l'exécution de la requête ; phpstan-doctrine le vérifie statiquement |
| Comparaisons avec NULL | **Oui** : sémantique de PHP : `!==` correspond aussi à `NULL` | **Avec limites** : sémantique SQL : écrivez vous-même `IS NULL` |
| Fonctions de texte | **Oui** : `str_contains`, `str_starts_with`, `strtolower`, `mb_substr`, `trim`... | **Oui** : `CONCAT`, `LOWER`, `SUBSTRING`, `LOCATE`, `TRIM`... |
| Échappement de `LIKE` | **Oui** : `%` et `_` échappés automatiquement | **Avec limites** : à la main, avec `LIKE ... ESCAPE` |
| Fonctions de date | **Oui** : `modify()`, `diff()->days`, `format()`, `setTimezone()` | **Avec limites** : `DATE_ADD`, `DATE_SUB`, `DATE_DIFF` ; le formatage nécessite une fonction personnalisée |
| Fonctions SQL personnalisées dans les requêtes | **Oui** : `#[SqlFunction]` sur une méthode PHP | **Oui** : fonctions DQL personnalisées : une classe `FunctionNode`, puis un enregistrement |
| Opérateur pipe, application partielle | **Oui** : `\|>` de PHP 8.5 et application partielle de PHP 8.6 | **Non** |
| Projection dans des DTO | **Oui** : `select(fn => new Dto(...))`, arguments nommés | **Oui** : `SELECT NEW Dto(...)`, `NEW NAMED`, imbriqués |
| Agrégats | **Oui** : `count`, `any`, `sum`, `average`, `min`, `max` | **Oui** : `COUNT`, `SUM`, `AVG`, `MIN`, `MAX`, `BIT_AND`, `BIT_OR` |
| Group by | **Oui** : `groupBy(key, fn)` vers des objets typés ; `HAVING` via `where()` | **Oui** : `GROUP BY`, `HAVING` ; les lignes reviennent sous forme de tableaux |
| Conditions sur les collections | **Oui** : `array_any`, `array_all`, `count()` sur les relations | **Oui** : `EXISTS`, `MEMBER OF`, `SIZE`, `IS EMPTY` |
| Sous-requêtes | **Oui** : dans les conditions : `any()`, agrégats, `IN (SELECT ...)` | **Oui** : dans `WHERE`, `HAVING`, `SELECT` ; pas dans `FROM` |
| Jointures sans relation | **Non** : sous-requêtes corrélées uniquement | **Oui** : jointures d'entités avec `ON` |
| UNION, CTE, fonctions de fenêtre | **Avec limites** : dans le SQL de `fromSql()`, qui retourne des entités | **Avec limites** : pas en DQL ; `UNION` et CTE dans le QueryBuilder du DBAL |
| Filtres et tri par chemin | **Oui** : `wherePath()`, `orderByPath()`, vérifiés par rapport au mapping | **Oui** : chaînes du QueryBuilder |
| Afficher le SQL | **Oui** : `toSql()` | **Oui** : `getSQL()` |
| SQL brut | **Oui** : `fromSql()` : une requête sur des entités, filtrée comme les autres ; `fetchAll()`, `iterate()`, `execute()` : des lignes | **Oui** : `NativeQuery` avec `ResultSetMapping` hydrate des entités ; connexion DBAL |
| Modes d'hydratation | **Avec limites** : entités, DTO, scalaires ou tableaux, choisis par `select()` | **Oui** : objet, tableau, scalaire, scalaire unique, colonne scalaire, hydrateurs personnalisés |

### Lecture

| Fonctionnalité | Eyrie | Doctrine |
|---|---|---|
| Lecture en flux de gros résultats | **Oui** : `foreach` par lots de 1 000 avec un curseur PostgreSQL, relations incluses par lot | **Avec limites** : `toIterable()` : pas de collections chargées par fetch join, le driver peut mettre en mémoire tampon |
| Pagination par offset | **Oui** : `skip()`, `take()` | **Oui** : `OffsetPaginator` (3.7), `setFirstResult()` |
| Pagination par clé (keyset) | **Oui** : `page(20, $cursor)`, curseurs suivant et précédent | **Oui** : `CursorPaginator` (3.7) |
| Verrous pessimistes | **Oui** : `forUpdate()`, `forShare()`, `skipLocked`, `noWait` avec `LockNotAvailableException` | **Avec limites** : verrous en lecture et en écriture ; `SKIP LOCKED` uniquement dans le QueryBuilder de DBAL |
| Verrous optimistes | **Oui** : `#[Version]` (entier) | **Oui** : `#[Version]` |
| Filtres globaux | **Oui** : `filtered()` avec une closure `Filter`, y compris dans les jointures et les sous-requêtes | **Oui** : `SQLFilter`, chaînes SQL ajoutées à chaque requête |
| Soft delete | **Oui** : `#[SoftDelete]` : masqué dans les requêtes, les collections et les sous-requêtes, `withDeleted()`, `restore()` | **Extension** : un `SQLFilter`, ou l'extension SoftDeleteable de Gedmo |
| Multi-tenant | **Oui** : `#[Tenant]`, `forTenant()` : requêtes, jointures et écritures vérifiées ; un tenant oublié lève une exception | **Avec limites** : un `SQLFilter` sur les requêtes ; `persist()` et `flush()` ne sont pas vérifiés |

### Mapping

| Fonctionnalité | Eyrie | Doctrine |
|---|---|---|
| Attributs PHP | **Oui** | **Oui** |
| Mapping XML ou PHP | **Non** | **Oui** : XML et PHP ; YAML et annotations supprimés en 3.0 |
| Propriétés mappées par défaut | **Oui** : `#[NotMapped]` pour en exclure une | **Non** : chaque champ déclare sa `#[Column]` |
| Types déduits des types PHP | **Oui** : pas de registre de types | **Oui** : `TypedFieldMapper` |
| Backed enums | **Oui** | **Oui** : colonne `ENUM` native sur MySQL et MariaDB aussi |
| Types personnalisés | **Avec limites** : objets valeur : `fromString()`/`__toString()` ou `#[ValueObject]` | **Oui** : types DBAL personnalisés |
| JSON | **Oui** : `array` vers `JSONB` ou `JSON` ; modifications internes suivies | **Oui** : `json`, `jsonb`, `json_object` ; pas d'opérateurs JSON en DQL |
| Embeddables | **Oui** : `#[ValueObject]` sur plusieurs colonnes, imbriqué, nullable, comparé en entier | **Oui** : `#[Embeddable]` |
| Héritage d'entités | **Non** : ni table unique, ni jointure, ni mapped superclass | **Oui** : table unique, jointure, mapped superclass |
| Clés primaires composées | **Oui** : une relation peut faire partie de la clé | **Oui** |
| Génération d'identifiants | **Avec limites** : identity, valeur par défaut SQL ou valeur définie en PHP | **Oui** : `AUTO`, `IDENTITY`, `SEQUENCE`, `CUSTOM` |
| Colonnes générées | **Oui** : `#[Generated]`, relue après chaque écriture | **Oui** : `generated`, `insertable`, `updatable`, relues |
| Lazy objects de PHP 8.4 | **Oui** : pour `reference()` | **Oui** : `enableNativeLazyObjects()` |
| Property hooks | **Avec limites** : non exécutés au chargement et à l'écriture : la valeur brute est utilisée | **Avec limites** : uniquement avec les lazy objects natifs |

### Relations

| Fonctionnalité | Eyrie | Doctrine |
|---|---|---|
| Many-to-one, one-to-many, one-to-one, many-to-many | **Oui** | **Oui** : unidirectionnelles ou bidirectionnelles |
| Lazy loading | **Non** : une relation non chargée est non initialisée et lève une exception à la lecture | **Oui** : lazy ghosts, collections `EXTRA_LAZY` |
| Eager loading | **Oui** : `include()` par requête, chaînable ; collections dans une seconde requête | **Oui** : fetch joins, `fetch: EAGER` par lots |
| Cascade, suppression des orphelins | **Non** : `insert()` ordonne les entités liées ; la base de données conserve son `ON DELETE` | **Oui** : `persist`, `remove`, `refresh`, `detach`, `orphanRemoval` |
| Collections triées | **Oui** : `orderBy:` sur `#[ReferencedBy]` et `#[LinkedBy]` | **Oui** : `#[OrderBy]` |
| Collections indexées | **Oui** : `indexBy:` sur `#[ReferencedBy]` et `#[LinkedBy]` | **Oui** : `indexBy`, `INDEX BY` |

### Écriture

| Fonctionnalité | Eyrie | Doctrine |
|---|---|---|
| Unit of work, identity map | **Non** : par conception : les lectures ne sont pas suivies | **Oui** |
| Enregistrement des modifications | **Oui** : `insert()`, `update()`, `delete()` explicites | **Oui** : `persist()`, `remove()`, puis `flush()` |
| Plusieurs entités à la fois | **Oui** : un appel les écrit toutes ou aucune, dans une transaction | **Oui** : `flush()` s'exécute dans une transaction |
| Suivi des modifications | **Oui** : optionnel : `track()` puis `save()` n'écrit que les colonnes modifiées | **Oui** : chaque entité gérée est comparée lors de `flush()`, ou politique explicite |
| Insertion de nombreuses lignes | **Oui** : un seul `INSERT` multi-lignes par classe | **Non** : une instruction par entité |
| Mise à jour et suppression ensemblistes | **Oui** : des closures, une seule instruction | **Oui** : `UPDATE`, `DELETE` en DQL ; contournent l'unit of work et les événements |
| Upsert | **Oui** : `upsert()` et `insertMissing()` sur les quatre bases de données, par clé primaire ou `#[Unique]` | **Non** : limitation connue |
| Référence sans requête | **Oui** : `reference()` | **Oui** : `getReference()` |
| Liens many-to-many | **Oui** : `link()`, `unlink()`, idempotents | **Oui** : via les collections et `flush()` |
| Transactions, savepoints | **Oui** : `transaction()`, savepoints imbriqués | **Oui** : `wrapInTransaction()`, savepoints imbriqués |
| Refresh, detach, merge | **Non** : rechargez l'entité | **Avec limites** : `refresh()`, `detach()` ; `merge()` supprimé en 3.0 |

### Événements et cache

| Fonctionnalité | Eyrie | Doctrine |
|---|---|---|
| Callbacks de cycle de vie | **Non** : le constructeur, ou un trigger de la base de données | **Oui** : `PrePersist`, `PostLoad`, `PreFlush`... |
| Listeners et subscribers | **Non** : `QueryLogger` uniquement | **Oui** : gestionnaire d'événements, entity listeners, `onFlush` |
| Cache de traduction des requêtes | **Oui** : closures traduites une seule fois : mémoire, puis fichiers opcache | **Oui** : caches des métadonnées et des requêtes (PSR-6) |
| Cache de résultats | **Non** | **Oui** |
| Cache de second niveau | **Non** | **Extension** : `doctrine/orm-plugin-second-level-cache` depuis la 3.8 |

### Schéma et migrations

| Fonctionnalité | Eyrie | Doctrine |
|---|---|---|
| Schéma à partir des entités | **Oui** | **Oui** |
| Générer une migration | **Oui** : un brouillon `.sql`, comparé à la base de données ; les étapes destructives laissées en commentaires | **Oui** : `migrations:diff` : une classe PHP avec `up()` et `down()` |
| Migrations descendantes | **Non** : uniquement vers l'avant | **Oui** : `execute --down` |
| Exécuter les migrations | **Oui** : une transaction par fichier, sommes de contrôle, verrou consultatif pour les déploiements concurrents | **Oui** : `migrate`, `status`, `rollup`, simulation |
| Migration non transactionnelle | **Oui** : `-- eyrie: no-transaction` | **Oui** : `isTransactional()` |
| Vérifier le schéma en CI | **Oui** : `eyrie:schema:check` | **Oui** : `orm:validate-schema` |
| Tables dans les tests | **Oui** : `createTables()`, SQLite en mémoire | **Oui** : `SchemaTool` |

### Code stocké et objets de la base de données

| Fonctionnalité | Eyrie | Doctrine |
|---|---|---|
| Procédures stockées : création et versionnement | **Oui** : fichiers `.sql` exécutés et comparés par les migrations : PostgreSQL, MySQL, MariaDB | **SQL brut uniquement** : SQL brut dans une migration, non comparé |
| Appeler une procédure stockée | **Oui** : `call()` : arguments positionnels ou nommés, `OUT` et `INOUT` par nom | **SQL brut uniquement** : `executeQuery('CALL ...')` ou une `NativeQuery` |
| Fonctions stockées | **Oui** : mêmes fichiers ; `DROP` généré lorsque le type de retour change | **SQL brut uniquement** : SQL brut dans une migration |
| Interroger une fonction qui retourne des lignes | **Avec limites** : PostgreSQL uniquement : `from(Class, function: ...)` | **SQL brut uniquement** : `NativeQuery` |
| Triggers | **Oui** : `#[Trigger]` sur l'entité ; MySQL et MariaDB sans `when`, par instruction ou truncate | **SQL brut uniquement** : SQL brut dans une migration |
| Vues | **Non** : ignorées par les migrations | **Avec limites** : créées et listées par le schema manager, jamais comparées |
| Séquences | **Non** : uniquement comme valeur par défaut d'une colonne | **Oui** : créées, comparées et différenciées |
| Index partiels | **Oui** : PostgreSQL et SQLite | **Avec limites** : PostgreSQL uniquement |
| Index sur expression, méthodes d'index | **Oui** : expressions sur PostgreSQL et MySQL ; `using` sur PostgreSQL | **Non vérifié** |
| Index pour le soft delete et les tenants | **Oui** : `(tenant, deleted_at)` ajouté par les migrations | **Non** |
| Contraintes de vérification | **Oui** : `#[Check]`, créées et supprimées par les migrations | **Non** : SQL brut dans une migration |
| Commentaires de colonnes | **Oui** : `comment:` sur les colonnes et la table | **Oui** : selon la plateforme |
| Jeu de caractères et collation par colonne | **Avec limites** : via le type SQL | **Oui** |
| Schémas de base de données (namespaces) | **Non** | **Avec limites** : PostgreSQL et SQL Server |

### Bases de données

| Fonctionnalité | Eyrie | Doctrine |
|---|---|---|
| PostgreSQL | **Oui** : la base de données de référence ; les triggers nécessitent la 14+ | **Oui** : 10 et plus |
| MySQL | **Oui** : 8.4 et 9.x | **Oui** : 5.7.9 et plus |
| MariaDB | **Oui** : 10.11 à 12.x | **Oui** : 10.4.3 et plus |
| SQLite | **Oui** : 3.40 et plus, tables STRICT ; pas de code stocké | **Oui** : 3.37.2 et plus |
| SQL Server, Oracle, Db2 | **Non** | **Oui** |
| MongoDB | **Prévu** : mapper de documents prévu pour la 1.3 (ADR 0025) | **Extension** : Doctrine MongoDB ODM, un projet séparé |

### Runtimes et outillage

| Fonctionnalité | Eyrie | Doctrine |
|---|---|---|
| Mode worker de FrankenPHP | **Oui** : aucun état par requête ; se reconnecte après une inactivité ou une erreur | **Oui** : mesuré dans bench/shop ; entity manager réinitialisé à chaque requête |
| Symfony | **Oui** : bundle, recette Flex, panneau du profiler, préchauffage du cache, entités dans les contrôleurs, `UniqueEntity`, fournisseur d'utilisateurs | **Oui** : DoctrineBundle, DoctrineMigrationsBundle |
| Laravel | **Oui** : service provider, compatible Octane, fournisseur d'utilisateurs, règles `Unique` et `Exists` | **Extension** : laravel-doctrine/orm, projet tiers |
| PHPStan | **Oui** : extension utilisant le vrai traducteur | **Extension** : phpstan/phpstan-doctrine |
| Migrer de l'un à l'autre | **Oui** : `eyrie-port` convertit les entités, les requêtes, les repositories et `flush()` ; fonctionne sur les tables de Doctrine | **Non vérifié** |
| Une interface pour toutes les exceptions | **Oui** : `EyrieException` | **Non vérifié** |
| Stabilité de l'API | **Oui** : 1.x : versionnage sémantique depuis la 1.0, dépréciations avant les suppressions | **Oui** : 3.x, versionnage sémantique |
| Licence | **Oui** : MPL-2.0 | **Oui** : MIT |

[benchmark]: https://github.com/Ostrel-php/Eyrie/blob/main/docs/benchmark.md
