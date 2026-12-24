---
title: SQLite
description: "Usar Eyrie en SQLite, para una aplicación pequeña o para pruebas sin servidor."
source_blob: 5381bbdbff54
---

Eyrie funciona en SQLite 3.40 o posterior, con la extensión `pdo_sqlite`. Las entidades y las closures son las mismas que en PostgreSQL, y significan lo mismo:

```php
use Eyrie\Database;

$db = new Database(\PDO::connect('sqlite::memory:'), __DIR__.'/var/eyrie');
$db = new Database(\PDO::connect('sqlite:'.__DIR__.'/var/app.db'), __DIR__.'/var/eyrie');
```

Cuando una closure abre la conexión, indica el driver:

```php
$db = new Database(fn() => \PDO::connect('sqlite:app.db'), __DIR__.'/var/eyrie', driver: 'sqlite');
```

En un framework, el driver viene de la configuración: una URL `sqlite:///%kernel.project_dir%/var/app.db` para [Symfony](symfony.md), una conexión `sqlite` para [Laravel](laravel.md).

## Pruebas sin servidor

`createTables()` crea las tablas de las entidades, sin migraciones. También funciona en PostgreSQL:

```php
protected function setUp(): void
{
    $this->db = new Database(\PDO::connect('sqlite::memory:'), sys_get_temp_dir().'/eyrie-tests');
    $this->db->createTables([__DIR__.'/../src/Entity']);
}
```

En Symfony, define la URL del entorno de pruebas:

```yaml
# config/packages/eyrie.yaml
when@test:
    eyrie:
        url: 'sqlite:///:memory:'
```

Una base de datos en memoria termina con su conexión. El cliente de pruebas de Symfony abre una nueva en cada petición: llama a `$client->disableReboot()`, o usa un archivo.

Estas pruebas son un primer paso rápido. Conserva algunas en la base de datos de producción, como explica la sección siguiente.

## Lo que difiere de PostgreSQL

- **Funciones:** lo que le falta a SQLite lo hace PHP, llamado desde la consulta: `mb_strtolower()`, `format()`, `modify()`. Una condición así no usa ningún índice.
- **`#[SqlFunction]`:** la consulta ejecuta el cuerpo PHP de la [función](database.md#funciones-en-las-closures), y no la de la base de datos. Un cuerpo que lanza una excepción hace fallar la consulta.
- **Las fechas** son textos en UTC, `2026-12-16 10:00:00.000000+00:00`, para que su orden sea el del tiempo. Escríbelas así si insertas filas sin Eyrie.
- **Las columnas `NUMERIC`** son números de coma flotante: guarda un importe exacto en un `int` de céntimos.
- **Los tamaños** no se comprueban: un `VARCHAR(50)` acepta un texto más largo.
- **El orden de los textos** sigue los códigos de los caracteres, como en PHP, y no el alfabeto de un idioma.
- **Una división por cero** da `null`, mientras que PostgreSQL lanza un error.
- **`forUpdate()` y `forShare()`** no tienen efecto: una sola conexión escribe a la vez, y una transacción que leyó un valor modificado después no puede escribir. `skipLocked: true` y `noWait: true` lanzan una excepción.
- **`insert()`** ejecuta una sentencia por entidad, en una transacción: unos 50 ms para 1 000 entidades.

SQLite no tiene código almacenado. Los [triggers](database.md), los procedimientos, las funciones que devuelven filas, `#[Generated]` sin expresión y la opción `using` de un índice se rechazan.

## Cambiar las tablas

Las [migraciones](migrations.md) se generan y se comprueban como en PostgreSQL. SQLite no puede cambiar la mayoría de las columnas: la migración crea la tabla con otro nombre, copia sus filas y luego sustituye a la anterior. Se conservan las columnas, los índices, los triggers y las claves foráneas que la entidad no conoce.

- **`-- eyrie: foreign-keys-off`,** al principio de un archivo así, desactiva las claves foráneas mientras se ejecuta. Si no, SQLite borraría las filas que hacen referencia a la tabla. Se comprueban al final: una fila que no hace referencia a nada cancela la migración. Conserva esta línea, y añádela a tus propios archivos que eliminan una tabla.
- **Una restricción que Eyrie no escribe,** como `CHECK`, se señala, y las sentencias quedan en un comentario: complétalas.
- **Las tablas de otra herramienta,** como [Doctrine](doctrine.md), se convierten de la misma manera. Sus fechas se leen en la zona horaria de PHP.
