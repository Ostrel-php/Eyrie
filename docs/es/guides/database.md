---
title: Funciones y triggers
description: Mantener las funciones, los procedimientos y los triggers de PostgreSQL con el código, y usarlos desde las entidades y las consultas.
source_blob: 2eed3e1d904f
---

Algunas reglas las garantiza mejor la base de datos, como un total que debe ser correcto sea quien sea el que escriba la fila. Eyrie guarda su SQL en tu proyecto, sigue sus cambios en las migraciones, y permite que las entidades y las closures las usen.

Esta página muestra el SQL de PostgreSQL. [En MySQL](mysql.md#funciones-procedimientos-y-triggers), los archivos se escriben de otra forma; SQLite no tiene código almacenado.

## Funciones y procedimientos

Escribe cada uno en un archivo `.sql` del directorio `database/` (`functions` en la configuración), con `CREATE OR REPLACE`:

```sql
-- database/set_line_total.sql
CREATE OR REPLACE FUNCTION set_line_total() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    NEW.total := NEW.unit_price * NEW.quantity;
    RETURN NEW;
END $$;
```

`eyrie:migrations:generate` ejecuta estos archivos en una transacción que cancela, y pregunta a PostgreSQL qué ha cambiado: una función nueva, u otro cuerpo, pasa a la siguiente migración. `eyrie:schema:check` hace lo mismo en CI. Un archivo puede usar la función de otro, sean cuales sean sus nombres. No ejecutes estos comandos en una base de datos de producción con carga: bloquean un momento las tablas de los triggers.

Cuando desaparece el archivo de una función, la siguiente migración propone eliminarla, como comentario. `ignored_functions` enumera las que se deben conservar.

## Triggers

Un trigger se declara en su entidad, y su función se escribe en un archivo:

```php
#[Entity(table: 'order_lines')]
#[Trigger(before: ['insert', 'update'], function: 'set_line_total')]
final class OrderLine
{
    public private(set) int $id;

    #[Generated]
    public private(set) int $total;

    public function __construct(public int $unitPrice, public int $quantity)
    {
    }
}

$db->insert($line);
echo $line->total;   // computed by the trigger
```

| Opción | Significado |
|---|---|
| `before`, `after` | Las operaciones: `insert`, `update`, `delete`, `truncate` |
| `function` | La función que se ejecuta |
| `name` | El nombre del trigger, por defecto el de la función |
| `when` | Una condición SQL, como `'NEW.price <> OLD.price'` |
| `each` | `row`, por defecto, o `statement` |

Los triggers necesitan PostgreSQL 14 o posterior. Una nueva versión de una función no vuelve a calcular las filas existentes: añade un `UPDATE` a la migración si hace falta.

## Valores calculados por la base de datos

Una propiedad con `#[Generated]` nunca se escribe. Se vuelve a leer después de cada `insert()`, `update()` y `save()`, sin otra consulta.

Para un cálculo sobre la misma fila no hace falta ningún trigger: `#[Generated('unit_price * quantity')]` crea una columna calculada por PostgreSQL. Solo se vuelve a leer el trabajo de un trigger `before`: recarga la entidad después de un trigger `after` que la modifique.

## Funciones en las closures

Un método estático o una función con `#[SqlFunction]` representa una función de la base de datos. Su firma da los tipos:

```php
final class Text
{
    #[SqlFunction('similarity')]
    public static function similarity(string $a, string $b): float
    {
        throw new \LogicException('Only available in a query');
    }

    #[SqlFunction(expression: '{0} ILIKE {1}')]
    public static function like(string $text, string $pattern): bool
    {
        throw new \LogicException('Only available in a query');
    }
}

$db->from(Product::class)->where(fn(Product $p) => Text::similarity($p->name, $search) > 0.4);
```

Una consulta nunca llama al cuerpo PHP: puede lanzar una excepción, o hacer el mismo cálculo, para las closures que también usas con entidades cargadas. `expression` cubre los operadores, con los argumentos por posición.

## Procedimientos

`call()` ejecuta un procedimiento, y devuelve sus parámetros `OUT` e `INOUT` por nombre:

```php
$result = $db->call('close_month', 2026, 3);          // CALL close_month(?, ?)
$result = $db->call('close_month', year: 2026, month: 3);
```

## Funciones que devuelven filas

Una función que devuelve las filas de una tabla (`RETURNS SETOF customers`) se consulta como la tabla:

```php
$db->from(Customer::class, function: 'inactive_customers', arguments: [$since])
    ->where(fn(Customer $c) => $c->phone !== null)
    ->toList();                                       // FROM inactive_customers(?) t0
```

## Cuándo usar un trigger

Un trigger ralentiza cada escritura de su tabla, y los tests de PHP no ven su lógica. Resérvalo para la integridad de los datos, y mantén las reglas de la aplicación en PHP.
