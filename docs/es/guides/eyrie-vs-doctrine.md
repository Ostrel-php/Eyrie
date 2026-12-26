---
title: Eyrie frente a Doctrine
description: Lo que ofrece cada ORM, funcionalidad por funcionalidad, con las diferencias medidas.
source_blob: 0e37ddc08627
---

Eyrie y Doctrine ORM mapean objetos PHP a tablas, con diseños distintos. Eyrie escribe las consultas como closures de PHP, escribe de forma explícita y versiona los procedimientos almacenados, las funciones y los triggers con el esquema. Doctrine aporta una unit of work, herencia, eventos y más bases de datos. Los dos siguen el versionado semántico: Eyrie desde la 1.0, Doctrine ORM en sus versiones 3.x. Esta página los compara para ayudarte a elegir; [Migrar desde Doctrine](doctrine.md) muestra cómo convertir una aplicación.

La comparación se hace frente a Doctrine ORM 3.8, DBAL 4.6 y Migrations 3.9, a partir de su código fuente y su documentación. Un punto marcado *No comprobado* no se ha verificado del lado de Doctrine.

## De un vistazo

**Solo en Eyrie:** consultas como closures de PHP comprobadas por el IDE y PHPStan, semántica de null de PHP, un único `INSERT` de varias filas por clase, upsert en cuatro bases de datos, soft delete y tenants comprobados en las escrituras, procedimientos almacenados, funciones y triggers generados por las migraciones, resultados de `groupBy()` tipados.

**Solo en Doctrine:** unit of work, identity map, lazy loading y cascadas, herencia de entidades, eventos del ciclo de vida y listeners, cachés de resultados y de segundo nivel, migraciones hacia atrás, SQL Server, Oracle y Db2.

## En imágenes

El micro-benchmark se midió con `make bench` el 25 de diciembre de 2026; la tienda de `bench/shop`, con el workflow Benchmark en un runner de GitHub Actions. La [página del benchmark][benchmark] da el método.

![Escribir una consulta: una closure frente a una cadena DQL](../../assets/comparison/eyrie-vs-doctrine-1-writing-queries.webp)

![El SQL enviado a PostgreSQL para insertar 1000 entidades](../../assets/comparison/eyrie-vs-doctrine-2-sql.webp)

![Tiempos medianos del micro-benchmark](../../assets/comparison/eyrie-vs-doctrine-3-micro-benchmark.webp)

![La misma tienda Symfony escrita con cada ORM](../../assets/comparison/eyrie-vs-doctrine-4-symfony-app.webp)

![Filtros opcionales: closures frente al QueryBuilder](../../assets/comparison/eyrie-vs-doctrine-5-query-builder-filters.webp)

![Agrupación: closures frente al QueryBuilder](../../assets/comparison/eyrie-vs-doctrine-6-query-builder-group-by.webp)

![Tenants y soft delete: atributos frente a un SQLFilter](../../assets/comparison/eyrie-vs-doctrine-7-soft-delete-and-tenants.webp)

![Importar un feed: upsert() frente a find, persist y flush](../../assets/comparison/eyrie-vs-doctrine-8-upsert.webp)

## Funcionalidad por funcionalidad

*Sí*: admitido. *Con límites*: admitido, con los límites indicados. *Solo SQL directo*: posible con SQL escrito a mano. *Extensión*: en un paquete aparte. *No*: no admitido. *Previsto*: decidido en un ADR, no publicado. *No comprobado*: no verificado.

### Escribir consultas

| Funcionalidad | Eyrie | Doctrine |
|---|---|---|
| Consultas como closures de PHP | **Sí**: El diseño central: con autocompletado, refactorizables, con tipado comprobado | **No**: Cadenas DQL o un QueryBuilder de cadenas |
| Lenguaje de consultas en cadenas | **No**: Rechazado por diseño (ADR 0003) | **Sí**: DQL: SELECT, UPDATE, DELETE (sin INSERT) |
| Constructor de consultas fluido | **Sí**: `Query` inmutable, reutilizable como base | **Sí**: QueryBuilder del ORM con `Expr`; QueryBuilder de DBAL a nivel SQL |
| Repositorios, `findBy()`, Criteria | **Con límites**: Sin clase base: una clase tuya que recibe `Database` | **Sí**: `find`, `findBy`, `findOneBy`, finders mágicos, `matching()` |
| Errores en una consulta | **Sí**: El código que no se puede traducir lanza una excepción con su archivo y su línea; regla de PHPStan | **Con límites**: DQL analizado cuando se ejecuta la consulta; phpstan-doctrine lo comprueba de forma estática |
| Comparaciones con NULL | **Sí**: Semántica de PHP: `!==` también incluye `NULL` | **Con límites**: Semántica SQL: escribe `IS NULL` tú mismo |
| Funciones de texto | **Sí**: `str_contains`, `str_starts_with`, `strtolower`, `mb_substr`, `trim`... | **Sí**: `CONCAT`, `LOWER`, `SUBSTRING`, `LOCATE`, `TRIM`... |
| Escape de `LIKE` | **Sí**: `%` y `_` escapados automáticamente | **Con límites**: A mano, con `LIKE ... ESCAPE` |
| Funciones de fecha | **Sí**: `modify()`, `diff()->days`, `format()`, `setTimezone()` | **Con límites**: `DATE_ADD`, `DATE_SUB`, `DATE_DIFF`; el formato necesita una función personalizada |
| Funciones SQL personalizadas en las consultas | **Sí**: `#[SqlFunction]` sobre un método PHP | **Sí**: Funciones DQL personalizadas: una clase `FunctionNode` y después su registro |
| Operador pipe, aplicación parcial | **Sí**: `\|>` de PHP 8.5 y aplicación parcial de PHP 8.6 | **No** |
| Proyección en DTOs | **Sí**: `select(fn => new Dto(...))`, argumentos con nombre | **Sí**: `SELECT NEW Dto(...)`, `NEW NAMED`, anidados |
| Agregados | **Sí**: `count`, `any`, `sum`, `average`, `min`, `max` | **Sí**: `COUNT`, `SUM`, `AVG`, `MIN`, `MAX`, `BIT_AND`, `BIT_OR` |
| Agrupar | **Sí**: `groupBy(key, fn)` en objetos tipados; `HAVING` mediante `where()` | **Sí**: `GROUP BY`, `HAVING`; las filas se devuelven como arrays |
| Condiciones sobre colecciones | **Sí**: `array_any`, `array_all`, `count()` sobre relaciones | **Sí**: `EXISTS`, `MEMBER OF`, `SIZE`, `IS EMPTY` |
| Subconsultas | **Sí**: En condiciones: `any()`, agregados, `IN (SELECT ...)` | **Sí**: En `WHERE`, `HAVING`, `SELECT`; no en `FROM` |
| Joins sin relación | **No**: Solo subconsultas correlacionadas | **Sí**: Joins de entidades con `ON` |
| UNION, CTE, funciones de ventana | **Con límites**: en el SQL de `fromSql()`, que devuelve entidades | **Con límites**: no en DQL; `UNION` y CTE en el QueryBuilder de DBAL |
| Filtros y ordenación por ruta | **Sí**: `wherePath()`, `orderByPath()`, comprobados frente al mapeo | **Sí**: Cadenas del QueryBuilder |
| Mostrar el SQL | **Sí**: `toSql()` | **Sí**: `getSQL()` |
| SQL en bruto | **Sí**: `fromSql()`: una consulta sobre entidades, filtrada como las demás; `fetchAll()`, `iterate()`, `execute()`: filas | **Sí**: `NativeQuery` con `ResultSetMapping` hidrata entidades; conexión DBAL |
| Modos de hidratación | **Con límites**: Entidades, DTOs, escalares o arrays, elegidos por `select()` | **Sí**: Objeto, array, escalar, escalar único, columna escalar, hidratadores personalizados |

### Lectura

| Funcionalidad | Eyrie | Doctrine |
|---|---|---|
| Streaming de resultados grandes | **Sí**: `foreach` por lotes de 1000 con un cursor de PostgreSQL, relaciones incluidas por lote | **Con límites**: `toIterable()`: sin colecciones con fetch join, el driver puede almacenar en búfer |
| Paginación por offset | **Sí**: `skip()`, `take()` | **Sí**: `OffsetPaginator` (3.7), `setFirstResult()` |
| Paginación keyset | **Sí**: `page(20, $cursor)`, cursores siguiente y anterior | **Sí**: `CursorPaginator` (3.7) |
| Bloqueos pesimistas | **Sí**: `forUpdate()`, `forShare()`, `skipLocked`, `noWait` con `LockNotAvailableException` | **Con límites**: Bloqueos de lectura y de escritura; `SKIP LOCKED` solo en el QueryBuilder de DBAL |
| Bloqueos optimistas | **Sí**: `#[Version]` (entero) | **Sí**: `#[Version]` |
| Filtros globales | **Sí**: `filtered()` con una closure `Filter`, también en joins y subconsultas | **Sí**: `SQLFilter`, cadenas SQL añadidas a cada consulta |
| Soft delete | **Sí**: `#[SoftDelete]`: oculto en las consultas, las colecciones y las subconsultas, `withDeleted()`, `restore()` | **Extensión**: Un `SQLFilter`, o la extensión SoftDeleteable de Gedmo |
| Multi-tenancy | **Sí**: `#[Tenant]`, `forTenant()`: consultas, joins y escrituras comprobados; un tenant olvidado lanza una excepción | **Con límites**: Un `SQLFilter` en las consultas; `persist()` y `flush()` no se comprueban |

### Mapeo

| Funcionalidad | Eyrie | Doctrine |
|---|---|---|
| Atributos PHP | **Sí** | **Sí** |
| Mapeo XML o PHP | **No** | **Sí**: XML y PHP; YAML y anotaciones eliminados en la 3.0 |
| Propiedades mapeadas por defecto | **Sí**: `#[NotMapped]` para excluir una | **No**: Cada campo declara su `#[Column]` |
| Tipos a partir de los tipos PHP | **Sí**: Sin registro de tipos | **Sí**: `TypedFieldMapper` |
| Backed enums | **Sí** | **Sí**: Columna `ENUM` nativa también en MySQL y MariaDB |
| Tipos personalizados | **Con límites**: Objetos de valor: `fromString()`/`__toString()` o `#[ValueObject]` | **Sí**: Tipos DBAL personalizados |
| JSON | **Sí**: `array` en `JSONB` o `JSON`; cambios internos seguidos | **Sí**: `json`, `jsonb`, `json_object`; sin operadores JSON en DQL |
| Embeddables | **Sí**: `#[ValueObject]` de varias columnas, anidados, nullables, comparados enteros | **Sí**: `#[Embeddable]` |
| Herencia de entidades | **No**: Sin single table, joined ni mapped superclass | **Sí**: Single table, joined, mapped superclass |
| Claves primarias compuestas | **Sí**: Una relación puede formar parte de la clave | **Sí** |
| Generación de identificadores | **Con límites**: Identity, valor por defecto SQL o un valor asignado en PHP | **Sí**: `AUTO`, `IDENTITY`, `SEQUENCE`, `CUSTOM` |
| Columnas generadas | **Sí**: `#[Generated]`, vueltas a leer después de cada escritura | **Sí**: `generated`, `insertable`, `updatable`, vueltas a leer |
| Lazy objects de PHP 8.4 | **Sí**: Para `reference()` | **Sí**: `enableNativeLazyObjects()` |
| Property hooks | **Con límites**: No se ejecutan al cargar ni al escribir: se usa el valor bruto | **Con límites**: Solo con lazy objects nativos |

### Relaciones

| Funcionalidad | Eyrie | Doctrine |
|---|---|---|
| Many-to-one, one-to-many, one-to-one, many-to-many | **Sí** | **Sí**: Unidireccionales o bidireccionales |
| Lazy loading | **No**: Una relación no cargada está sin inicializar y lanza una excepción al leerla | **Sí**: Lazy ghosts, colecciones `EXTRA_LAZY` |
| Eager loading | **Sí**: `include()` por consulta, encadenado; colecciones en una segunda consulta | **Sí**: Fetch joins, `fetch: EAGER` por lotes |
| Cascada, eliminación de huérfanos | **No**: `insert()` ordena las entidades relacionadas; la base de datos conserva su `ON DELETE` | **Sí**: `persist`, `remove`, `refresh`, `detach`, `orphanRemoval` |
| Colecciones ordenadas | **Sí**: `orderBy:` en `#[ReferencedBy]` y `#[LinkedBy]` | **Sí**: `#[OrderBy]` |
| Colecciones indexadas | **Sí**: `indexBy:` en `#[ReferencedBy]` y `#[LinkedBy]` | **Sí**: `indexBy`, `INDEX BY` |

### Escritura

| Funcionalidad | Eyrie | Doctrine |
|---|---|---|
| Unit of work, identity map | **No**: Por diseño: las lecturas no se siguen | **Sí** |
| Cómo se guardan los cambios | **Sí**: `insert()`, `update()`, `delete()` explícitos | **Sí**: `persist()`, `remove()` y después `flush()` |
| Varias entidades a la vez | **Sí**: Una llamada las escribe todas o ninguna, en una transacción | **Sí**: `flush()` se ejecuta en una transacción |
| Seguimiento de cambios | **Sí**: Opcional: `track()` y después `save()` solo escribe las columnas cambiadas | **Sí**: Cada entidad gestionada se compara en `flush()`, o política explícita |
| Insertar muchas filas | **Sí**: Un único `INSERT` de varias filas por clase | **No**: Una sentencia por entidad |
| Actualización y eliminación sobre el conjunto | **Sí**: Closures, una sentencia | **Sí**: `UPDATE`, `DELETE` en DQL; se saltan la unit of work y los eventos |
| Upsert | **Sí**: `upsert()` e `insertMissing()` en las cuatro bases de datos, por clave primaria o `#[Unique]` | **No**: Limitación conocida |
| Referencia sin consulta | **Sí**: `reference()` | **Sí**: `getReference()` |
| Enlaces many-to-many | **Sí**: `link()`, `unlink()`, idempotentes | **Sí**: A través de las colecciones y `flush()` |
| Transacciones, savepoints | **Sí**: `transaction()`, savepoints anidados | **Sí**: `wrapInTransaction()`, savepoints anidados |
| Refresh, detach, merge | **No**: Vuelve a cargar la entidad | **Con límites**: `refresh()`, `detach()`; `merge()` eliminado en la 3.0 |

### Eventos y caché

| Funcionalidad | Eyrie | Doctrine |
|---|---|---|
| Callbacks del ciclo de vida | **No**: El constructor, o un trigger de la base de datos | **Sí**: `PrePersist`, `PostLoad`, `PreFlush`... |
| Listeners y subscribers | **No**: Solo `QueryLogger` | **Sí**: Event manager, entity listeners, `onFlush` |
| Caché de traducción de consultas | **Sí**: Closures traducidas una sola vez: memoria y después archivos de opcache | **Sí**: Cachés de metadatos y de consultas (PSR-6) |
| Caché de resultados | **No** | **Sí** |
| Caché de segundo nivel | **No** | **Extensión**: `doctrine/orm-plugin-second-level-cache` desde la 3.8 |

### Esquema y migraciones

| Funcionalidad | Eyrie | Doctrine |
|---|---|---|
| Esquema a partir de las entidades | **Sí** | **Sí** |
| Generar una migración | **Sí**: Un borrador `.sql`, comparado con la base de datos; los pasos destructivos quedan como comentarios | **Sí**: `migrations:diff`: una clase PHP con `up()` y `down()` |
| Migraciones hacia atrás | **No**: Solo hacia adelante | **Sí**: `execute --down` |
| Ejecutar las migraciones | **Sí**: Transacción por archivo, checksums, advisory lock para despliegues concurrentes | **Sí**: `migrate`, `status`, `rollup`, dry run |
| Migración no transaccional | **Sí**: `-- eyrie: no-transaction` | **Sí**: `isTransactional()` |
| Comprobar el esquema en la CI | **Sí**: `eyrie:schema:check` | **Sí**: `orm:validate-schema` |
| Tablas en las pruebas | **Sí**: `createTables()`, SQLite en memoria | **Sí**: `SchemaTool` |

### Código almacenado y objetos de la base de datos

| Funcionalidad | Eyrie | Doctrine |
|---|---|---|
| Procedimientos almacenados: crear y versionar | **Sí**: Archivos `.sql` ejecutados y comparados por las migraciones: PostgreSQL, MySQL, MariaDB | **Solo SQL directo**: SQL directo en una migración, no comparado |
| Llamar a un procedimiento almacenado | **Sí**: `call()`: argumentos por posición o con nombre, `OUT` e `INOUT` por nombre | **Solo SQL directo**: `executeQuery('CALL ...')` o una `NativeQuery` |
| Funciones almacenadas | **Sí**: Los mismos archivos; `DROP` generado cuando cambia el tipo de retorno | **Solo SQL directo**: SQL directo en una migración |
| Consultar una función que devuelve filas | **Con límites**: Solo PostgreSQL: `from(Class, function: ...)` | **Solo SQL directo**: `NativeQuery` |
| Triggers | **Sí**: `#[Trigger]` en la entidad; MySQL y MariaDB sin `when`, por sentencia ni truncate | **Solo SQL directo**: SQL directo en una migración |
| Vistas | **No**: Ignoradas por las migraciones | **Con límites**: Creadas y listadas por el schema manager, nunca comparadas |
| Secuencias | **No**: Solo como valor por defecto de una columna | **Sí**: Creadas, comparadas y diferenciadas |
| Índices parciales | **Sí**: PostgreSQL y SQLite | **Con límites**: Solo PostgreSQL |
| Índices de expresión, métodos de índice | **Sí**: Expresiones en PostgreSQL y MySQL; `using` en PostgreSQL | **No comprobado** |
| Índice para el soft delete y los tenants | **Sí**: `(tenant, deleted_at)` añadido por las migraciones | **No** |
| Restricciones de comprobación | **Sí**: `#[Check]`, creadas y eliminadas por las migraciones | **No**: SQL en bruto en una migración |
| Comentarios de columnas | **Sí**: `comment:` en las columnas y la tabla | **Sí**: según la plataforma |
| Charset y collation por columna | **Con límites**: A través del tipo SQL | **Sí** |
| Esquemas de base de datos (namespaces) | **No** | **Con límites**: PostgreSQL y SQL Server |

### Bases de datos

| Funcionalidad | Eyrie | Doctrine |
|---|---|---|
| PostgreSQL | **Sí**: La base de datos de referencia; los triggers necesitan la 14+ | **Sí**: 10 y posteriores |
| MySQL | **Sí**: 8.4 y 9.x | **Sí**: 5.7.9 y posteriores |
| MariaDB | **Sí**: De 10.11 a 12.x | **Sí**: 10.4.3 y posteriores |
| SQLite | **Sí**: 3.40 y posteriores, tablas STRICT; sin código almacenado | **Sí**: 3.37.2 y posteriores |
| SQL Server, Oracle, Db2 | **No** | **Sí** |
| MongoDB | **Previsto**: mapeador de documentos previsto para la 1.3 (ADR 0025) | **Extensión**: Doctrine MongoDB ODM, un proyecto aparte |

### Runtimes y herramientas

| Funcionalidad | Eyrie | Doctrine |
|---|---|---|
| Modo worker de FrankenPHP | **Sí**: Sin estado por petición; se reconecta tras inactividad o error | **Sí**: Medido en bench/shop; entity manager reiniciado en cada petición |
| Symfony | **Sí**: bundle, receta de Flex, panel del profiler, precalentamiento de la caché, entidades en los controladores, `UniqueEntity`, proveedor de usuarios | **Sí**: DoctrineBundle, DoctrineMigrationsBundle |
| Laravel | **Sí**: service provider, compatible con Octane, proveedor de usuarios, reglas `Unique` y `Exists` | **Extensión**: laravel-doctrine/orm, de terceros |
| PHPStan | **Sí**: Extensión que usa el traductor real | **Extensión**: phpstan/phpstan-doctrine |
| Migrar de uno a otro | **Sí**: `eyrie-port` convierte las entidades, las consultas, los repositorios y `flush()`; funciona sobre las tablas de Doctrine | **No comprobado** |
| Una interfaz para todas las excepciones | **Sí**: `EyrieException` | **No comprobado** |
| Estabilidad de la API | **Sí**: 1.x: versionado semántico desde la 1.0, obsolescencias antes de las eliminaciones | **Sí**: 3.x, versionado semántico |
| Licencia | **Sí**: MPL-2.0 | **Sí**: MIT |

[benchmark]: https://github.com/Ostrel-php/Eyrie/blob/main/docs/benchmark.md
