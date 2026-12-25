---
title: Caché y runtimes
description: Cómo almacena Eyrie sus consultas en caché con php-fpm y FrankenPHP, incluido el modo worker.
source_blob: 3c23b3a0831a
---

Eyrie funciona con php-fpm detrás de nginx, con [FrankenPHP][frankenphp] en modo clásico, y con FrankenPHP en modo worker. Cada runtime se ha comprobado con PHP 8.4, 8.5 y 8.6.

## Cómo se almacena una consulta en caché

Traducir una closure implica leer y analizar su archivo fuente: unos milisegundos, una vez por closure. El resultado se guarda en dos niveles:

| Nivel | Duración | Usado por |
|---|---|---|
| Memoria | El proceso | El modo worker, después de la primera petición |
| Archivos PHP en el directorio de caché | Hasta que se vacía la caché | php-fpm y el modo clásico de FrankenPHP, compartidos por todos los procesos a través de opcache |

Una closure se identifica por su lugar en el código fuente, así que nada se vuelve a analizar una vez que la caché está caliente. Construir una consulta con cuatro closures cuesta entonces unos 5 µs desde memoria y 15 µs desde la caché de archivos.

## Precalentar la caché

La primera petición que usa una closure paga su traducción. Para pagarla en el despliegue, traduce cada consulta de la aplicación a la caché:

```php
use Eyrie\Database;

$result = $db->warm([__DIR__.'/src']);   // ['compiled' => 42, 'errors' => []]
```

El bundle de Symfony lo hace en `cache:warmup`, y el service provider de Laravel en `php artisan optimize`. El precalentamiento encuentra las closures escritas directamente en una consulta (`->where(fn(User $u) => ...)`) cuyo parámetro está tipado con una entidad. Una closure guardada antes en una variable se traduce cuando se ejecuta por primera vez.

Las closures que no se pueden traducir se señalan con su archivo y su línea: ejecuta `bin/console eyrie:lint` o `php artisan eyrie:warm` en la CI para encontrarlas antes de producción. La [referencia de configuración](configuration.md#comandos) relaciona estos comandos para cada integración.

### Sin framework

En cada despliegue, vacía el directorio de caché y después precaliéntalo. Un pequeño script hace ambas cosas, y termina con un código distinto de cero cuando una consulta no se puede traducir, lo que detiene el despliegue:

```php
<?php
// bin/warm.php
use Eyrie\Database;

require dirname(__DIR__).'/vendor/autoload.php';

$cacheDir = dirname(__DIR__).'/var/eyrie';

// the translated closures of the previous version
array_map(unlink(...), glob($cacheDir.'/*.php') ?: []);

// the closure is not called: warming up does not need the database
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

Indica el mismo `driver` que la aplicación: el SQL escrito en la caché depende de él. Ejecuta el script con el usuario que ejecuta PHP, o haz que ese usuario pueda escribir en el directorio de caché.

## Desarrollo y producción

Por defecto, Eyrie comprueba la fecha de modificación del archivo fuente y vuelve a traducir una closure cuando cambia su archivo. En producción, desactiva esta comprobación y vacía el directorio de caché en cada despliegue:

```php
$db = new Database($pdo, $cacheDirectory, autoReload: false);
```

Con `autoReload: false`, una closure cuyo archivo ha cambiado conserva su traducción anterior hasta que se vacía la caché. El bundle de Symfony sigue a `kernel.debug`, y el service provider de Laravel a `APP_DEBUG`.

## Conexiones persistentes

Con php-fpm, cada petición abre su propia conexión a PostgreSQL: unos 5 ms, a menudo más que las consultas de la página. Una conexión persistente la conserva el proceso php-fpm para sus siguientes peticiones:

```yaml
# config/packages/eyrie.yaml
eyrie:
    persistent: true
```

En Laravel, define `EYRIE_PERSISTENT=true`. Sin framework, pasa `[\PDO::ATTR_PERSISTENT => true]` al objeto `PDO` creado en la closure que recibe `Database`:

```php
$db = new Database(
    static fn (): \PDO => \PDO::connect('pgsql:host=db;dbname=app', 'app', 'secret', [\PDO::ATTR_PERSISTENT => true]),
    $cacheDirectory,
    autoReload: false,
);
```

Una conexión persistente puede conservar todavía el estado de la petición anterior. Eyrie la prepara cada vez que su closure devuelve una conexión, lo que ocurre en la primera sentencia de cada objeto `Database`, es decir una vez por petición con php-fpm:

- **PostgreSQL:** `DISCARD ALL`, cuando la conexión es persistente. Elimina las tablas temporales, las sentencias preparadas, los ajustes de sesión y los advisory locks de la petición anterior.
- **MySQL y MariaDB:** se vuelven a definir los ajustes de sesión de Eyrie (modo SQL, zona horaria UTC, collation). Se conservan las tablas temporales y las variables de usuario de la petición anterior.
- **SQLite:** se activan las claves foráneas y se registran las funciones PHP de Eyrie.

Si la preparación de la conexión falla con una `\PDOException`, como con una conexión persistente cerrada por el servidor, Eyrie llama a la closure una vez más y prepara la nueva conexión. Una conexión pasada como objeto `PDO`, en lugar de una closure, se prepara una vez en el constructor, sin `DISCARD ALL`.

PostgreSQL mantiene entonces una conexión por cada proceso php-fpm: su `max_connections` debe ser mayor que su número. El modo worker conserva su conexión de todas formas.

## Modo worker

En modo worker, crea el objeto `Database` una vez, antes del bucle de peticiones:

```php
use Eyrie\Database;

// pgsql by default: add driver: 'mysql', 'mariadb' or 'sqlite' for the other databases. A closure that opens a connection
// of another driver throws Eyrie\Exception\LogicException at the first statement.
$db = new Database(static fn() => new \PDO($dsn, $user, $password), $cacheDirectory, autoReload: false);

while (frankenphp_handle_request(static fn() => handle($db))) {
    gc_collect_cycles();
}
```

Eyrie no guarda nada ligado a una petición: su caché en memoria solo contiene closures traducidas, y su número está limitado por tu código fuente, así que la memoria se mantiene estable de una petición a otra.

Eyrie abre la conexión para la primera sentencia: crear el objeto `Database` no necesita la base de datos.

La base de datos puede cerrar la conexión de un worker: un reinicio, un timeout, un proxy. Con una closure que crea la conexión, como arriba, Eyrie la comprueba antes de una sentencia que sigue a un segundo de inactividad o a un error, y la vuelve a abrir cuando se ha perdido. Ninguna sentencia se ejecuta dos veces, y una transacción nunca continúa en otra conexión: la sentencia que pierde su conexión lanza su `PDOException`. Un objeto `PDO` pasado en lugar de la closure nunca se reemplaza.

En detalle, antes de una sentencia que se ejecuta fuera de una transacción abierta por Eyrie, la conexión se comprueba con `SELECT 1` cuando la sentencia anterior ha fallado, o cuando no se ha ejecutado ninguna sentencia durante más de un segundo y no hay ninguna transacción abierta en la conexión. Si la comprobación falla, se vuelve a llamar a la closure y la nueva conexión se prepara como se describe en [Conexiones persistentes](#conexiones-persistentes). Dentro de `$db->transaction()`, la conexión nunca se comprueba ni se reemplaza.

El bundle de Symfony y el service provider de Laravel proporcionan una closure así. Abre tus transacciones con `$db->transaction()`, no sobre el objeto `PDO`, para que Eyrie las conozca.

[frankenphp]: https://frankenphp.dev/
