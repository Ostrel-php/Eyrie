---
title: Actualizar
description: "Qué hacer después de cada actualización de Eyrie, y los cambios que revisar al actualizar desde la 0.12 o la 1.0."
source_blob: 5df7806798b0
---

Esta página indica qué hacer después de actualizar Eyrie, y enumera los cambios que pueden requerir un cambio en tu código. El [registro de cambios][changelog] enumera cada cambio de cada versión.

## Después de cada actualización

1. **Lee el registro de cambios** de cada versión entre la tuya y la nueva. Los cambios que pueden romper tu código están en "Changed" y "Removed", con el cambio que hay que hacer.
2. **Vacía y precalienta la caché** de las consultas traducidas. El formato de los archivos compilados puede cambiar en cualquier versión, y una nueva versión puede traducir una closure de otra forma.
   - Symfony: `bin/console cache:clear`, que también precalienta la caché.
   - Laravel: `php artisan optimize:clear` y después `php artisan optimize`.
   - Sin framework: elimina los archivos del directorio de caché y después llama a `$db->warm()`: consulta [Caché y runtimes](runtimes.md#sin-framework).
3. **Comprueba las consultas y el esquema** en la CI: `eyrie:lint` (Symfony) o `eyrie:warm` (Laravel), y después `eyrie:schema:check`. Una nueva versión puede indexar o tipar una columna de otra forma: cuando `eyrie:schema:check` falla, genera una migración y revísala. Consulta [Migraciones](migrations.md).

## Reglas de compatibilidad

La API pública es la que describe la documentación, enumerada en el [ADR 0014][adr-0014]. Las clases y los métodos marcados `@internal` no forman parte de ella, ni el SQL generado, el contenido del directorio de caché, el panel del profiler y los mensajes de error.

- **Antes de la 1.0,** una versión menor podía romper la API pública. Cada ruptura se enumera en el registro de cambios en "Changed" o "Removed".
- **Desde la 1.0,** una versión menor o de corrección no rompe nada, salvo una consulta que ignoraba un tenant o un filtro sin avisar: ahora puede lanzar una excepción. Una función queda obsoleta durante al menos una versión menor antes de eliminarse en una versión mayor, y cada versión mayor viene con un archivo `UPGRADE-x.0.md`.
- **El [mapper de documentos](documents.md) es una excepción:** es experimental, y puede cambiar en una versión menor.

Exige `ostrel-php/eyrie:^1.0`: Composer acepta entonces todas las versiones 1.x, sin ruptura.

## De la 1.0 a la 1.1

Dos consultas funcionaban en la 1.0 aunque ignoraban un tenant o un filtro. Ahora lanzan una `Eyrie\Exception\LogicException`:

- **Una entidad con un `#[Tenant]` leída por un join dentro de una subconsulta,** como `array_any($p->comments, fn(Comment $c) => $c->author->name === $name)`, en una base de datos sin tenant: leía las filas de todos los tenants. Usa la copia de `forTenant()`, o `allTenants()` cuando es lo que quieres.
- **Una consulta dentro de una closure que parte de otra copia de la base de datos,** con un filtro o un tenant que la consulta que la rodea no tiene: no se aplicaban. Parte de la misma copia en las dos consultas.

En Symfony, un argumento de controlador tipado con una entidad lo resuelve ahora Eyrie. Tu propio resolver sigue yendo primero cuando la ruta tiene un `id`. Cuando la ruta nombra el argumento, como `/posts/{post}`, da al tuyo una prioridad superior a 110, o pon `#[MapEntity(disabled: true)]` en el argumento: consulta [Entidades en los controladores](symfony.md#entidades-en-los-controladores).

El SQL generado por `Query::count()` ya no ordena, y una consulta que lanzaba una excepción por un filtro sobre otra entidad ahora se ejecuta: consulta [Filtros para todas las consultas](queries.md#filtros-para-todas-las-consultas).

## De la 0.12 a la 1.0

Estos cambios forman parte de la 1.0.0. `UPGRADE-1.0.md`, en la raíz del repositorio, los resume.

### Excepciones

Cada excepción que lanza Eyrie implementa ahora `Eyrie\Exception\EyrieException`. Los malos usos lanzan `Eyrie\Exception\LogicException` o `Eyrie\Exception\InvalidArgumentException`, que extienden `\LogicException` e `\InvalidArgumentException`.

- **Los bloques `catch` existentes siguen funcionando:** `catch (\LogicException $e)` y `catch (\InvalidArgumentException $e)` siguen capturando estas excepciones.
- **`catch (EyrieException $e)`** captura ahora cada excepción de Eyrie. No captura los errores de PDO y de la base de datos, que siguen siendo `\PDOException`.
- **Un deadlock que cancela una transacción en MySQL** lanza `Eyrie\Exception\TransactionCancelledException`, que extiende `\PDOException`.

Consulta [Errores](errors.md) y la [referencia de la API](../api/exceptions.md).

### Driver pasado a `new Database()`

`new Database()` lanza ahora `Eyrie\Exception\InvalidArgumentException` cuando su `driver` difiere del de un objeto `PDO` pasado tal cual. Antes, el argumento se ignoraba.

```php
use Eyrie\Database;

// throws now: the connection is PostgreSQL
new Database(\PDO::connect('pgsql:host=localhost;dbname=app'), __DIR__.'/var/eyrie', driver: 'mysql');

// with a PDO object, leave the driver out: it is read from the connection
new Database(\PDO::connect('pgsql:host=localhost;dbname=app'), __DIR__.'/var/eyrie');
```

Con una closure, nada cambia: el driver sigue siendo `pgsql` por defecto, y una closure que abre una conexión de otro driver lanza `Eyrie\Exception\LogicException` en la primera sentencia.

### Escrituras de varias entidades en una transacción

`insert()`, `update()`, `delete()`, `softDelete()` y `restore()` con varias entidades, y `Tracker::save()`, se ejecutan en una transacción: se escriben todas las entidades, o ninguna. Antes, en PostgreSQL y MySQL, un fallo en una sentencia posterior podía dejar escrita una parte de las entidades.

- El código que capturaba el error para conservar las entidades ya escritas debe escribirlas ahora con una llamada cada una.
- Dentro de tu propio `$db->transaction()`, las escrituras usan un savepoint: el comportamiento de tu transacción no cambia.

Consulta [Escribir datos](writes.md#transacciones).

### Constructores internos

Los constructores de `Query` y `Tracker`, y `UntranslatableExpression::at()`, son internos. Crea una consulta con `$db->from()` y un tracker con `$db->track()`. El código que llamaba a `new Query(...)` o `new Tracker(...)` debe usar estos métodos.

### `wherePath()` con un operador desconocido

`wherePath()` con un operador que no existe lanza `Eyrie\Exception\InvalidArgumentException`. Antes lanzaba un `\UnhandledMatchError`. Reemplaza un `catch (\UnhandledMatchError $e)` a su alrededor, si tienes uno.

## Dentro de la 0.12

Exige `ostrel-php/eyrie:^1.0`: Composer acepta entonces todas las versiones 1.x, sin ruptura.

Desde la 0.11, las versiones 0.12 han cambiado estos comportamientos:

- **`upsert()` e `insertMissing()` rechazan una entidad con `#[SoftDelete]`,** cuya fila eliminada coincidiría con la clave. Una llamada con una sola entidad también se ejecuta en una transacción.
- **Tenants:** los joins de `orderByPath()`, `wherePath()`, los filtros y los `include()` filtrados tienen la condición del tenant. `orderByPath()` o `wherePath()` a través de una entidad filtrada lanza una excepción, como lo hace una closure. `link()` y `unlink()` rechazan una entidad o un destino de otro tenant.
- **MySQL y MariaDB:** `update()` de una entidad sin cambios con un `#[Tenant]` ya no lanza `Eyrie\Exception\StaleEntityException` en una conexión abierta sin `ATTR_FOUND_ROWS`.
- **`Database::$compiler`** es interno, como su clase: solo se puede leer su `stats`.
- **Las closures compiladas han cambiado:** vacía y precalienta la caché en el despliegue.

[adr-0014]: https://github.com/Ostrel-php/Eyrie/blob/main/docs/adr/0014-public-api-and-compatibility.md
[changelog]: https://github.com/Ostrel-php/Eyrie/blob/main/CHANGELOG.md
