---
title: Caché y runtimes
description: Cómo Eyrie almacena sus consultas en caché en php-fpm y FrankenPHP, incluido el modo worker.
source_blob: 207aad9cc7ed
---

Eyrie funciona en php-fpm detrás de nginx, en [FrankenPHP][frankenphp] en modo clásico y en FrankenPHP en modo worker. Cada runtime se ha probado con PHP 8.4, 8.5 y 8.6.

## Cómo se almacena una consulta en caché

Traducir una closure implica leer y analizar su archivo fuente: unos pocos milisegundos, una sola vez por closure. El resultado se guarda en dos niveles:

| Nivel | Duración | Usado por |
|---|---|---|
| Memoria | El proceso | Modo worker, a partir de la primera petición |
| Archivos PHP en el directorio de caché | Hasta que se vacía la caché | php-fpm y FrankenPHP en modo clásico, compartidos por todos los procesos a través de opcache |

Una closure se identifica por su posición en el código fuente, así que nada se vuelve a analizar una vez que la caché está caliente. Construir una consulta con cuatro closures tarda entonces unos 5 µs desde memoria y 15 µs desde la caché de archivos.

## Precalentar la caché

La primera petición que usa una closure paga su traducción. Para pagarla en el despliegue, traduce todas las consultas de la aplicación a la caché:

```php
$result = $db->warm([__DIR__.'/src']);   // ['compiled' => 42, 'errors' => []]
```

El bundle de Symfony lo hace en `cache:warmup`, y el service provider de Laravel en `php artisan optimize`. El precalentamiento encuentra las closures escritas directamente en una consulta (`->where(fn(User $u) => ...)`) cuyo parámetro está tipado con una entidad. Una closure guardada antes en una variable se traduce la primera vez que se ejecuta.

Las closures que no se pueden traducir se indican con su archivo y su línea: ejecuta `bin/console eyrie:lint` o `php artisan eyrie:warm` en la CI para encontrarlas antes de producción.

## Desarrollo y producción

Por defecto, Eyrie comprueba la fecha de modificación del archivo fuente y vuelve a traducir una closure cuando su archivo cambia. En producción, desactiva esta comprobación y vacía el directorio de caché en cada despliegue:

```php
$db = new Database($pdo, $cacheDirectory, autoReload: false);
```

## Conexiones persistentes

En php-fpm, cada petición abre su propia conexión a PostgreSQL: unos 5 ms, a menudo más que las consultas de la página. El proceso de php-fpm conserva una conexión persistente para sus siguientes peticiones:

```yaml
# config/packages/eyrie.yaml
eyrie:
    persistent: true
```

En Laravel, define `EYRIE_PERSISTENT=true`. Sin framework, pasa `[\PDO::ATTR_PERSISTENT => true]` al objeto `PDO` creado en la closure que recibe `Database`. Eyrie restablece la conexión al principio de cada petición, y la vuelve a abrir si se ha perdido.

PostgreSQL mantiene entonces una conexión por proceso de php-fpm: su `max_connections` debe ser mayor que el número de procesos. El modo worker conserva su conexión de todos modos.

## Modo worker

En modo worker, crea el objeto `Database` una sola vez, antes del bucle de peticiones:

```php
$db = new Database(static fn() => new \PDO($dsn, $user, $password), $cacheDirectory);

while (frankenphp_handle_request(static fn() => handle($db))) {
    gc_collect_cycles();
}
```

Eyrie no conserva nada ligado a una petición: su caché en memoria solo contiene closures traducidas, y su número está limitado por tu código fuente, así que la memoria se mantiene estable de una petición a otra.

Eyrie abre la conexión con la primera sentencia: crear el objeto `Database` no necesita la base de datos.

La base de datos puede cerrar la conexión de un worker: un reinicio, un tiempo de espera agotado, un proxy. Con una closure que crea la conexión, como arriba, Eyrie la comprueba antes de una sentencia que sigue a un segundo de inactividad o a un error, y la vuelve a abrir si se ha perdido. Ninguna sentencia se ejecuta dos veces, y una transacción nunca continúa en otra conexión: la sentencia que pierde su conexión lanza su `PDOException`. Un objeto `PDO` pasado en lugar de la closure nunca se sustituye.

El bundle de Symfony y el service provider de Laravel proporcionan esa closure. Abre tus transacciones con `$db->transaction()`, y no en el objeto `PDO`, para que Eyrie las conozca.

[frankenphp]: https://frankenphp.dev/
