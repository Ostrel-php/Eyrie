---
title: Caché y runtimes
description: Cómo Eyrie almacena sus consultas en caché en php-fpm y FrankenPHP, incluido el modo worker.
source_blob: d96d8dbda26d
---

Eyrie funciona en php-fpm detrás de nginx, en [FrankenPHP][frankenphp] en modo clásico y en FrankenPHP en modo worker. Cada runtime se ha probado con PHP 8.4, 8.5 y 8.6.

## Cómo se almacena una consulta en caché

Traducir una closure implica leer y analizar su archivo fuente: unos pocos milisegundos, una sola vez por closure. El resultado se guarda en dos niveles:

| Nivel | Duración | Usado por |
|---|---|---|
| Memoria | El proceso | Modo worker, a partir de la primera petición |
| Archivos PHP en el directorio de caché | Hasta que se vacía la caché | php-fpm y FrankenPHP en modo clásico, compartidos por todos los procesos a través de opcache |

Una closure se identifica por su posición en el código fuente, así que nada se vuelve a analizar una vez que la caché está caliente. Construir una consulta con cuatro closures tarda entonces unos 5 µs desde memoria y 15 µs desde la caché de archivos.

## Desarrollo y producción

Por defecto, Eyrie comprueba la fecha de modificación del archivo fuente y vuelve a traducir una closure cuando su archivo cambia. En producción, desactiva esta comprobación y vacía el directorio de caché en cada despliegue:

```php
$db = new Database($pdo, $cacheDirectory, autoReload: false);
```

## Modo worker

En modo worker, crea el objeto `Database` una sola vez, antes del bucle de peticiones:

```php
$db = new Database($pdo, $cacheDirectory);

while (frankenphp_handle_request(static fn() => handle($db))) {
    gc_collect_cycles();
}
```

Eyrie no conserva nada ligado a una petición: su caché en memoria solo contiene closures traducidas, y su número está limitado por tu código fuente, así que la memoria se mantiene estable de una petición a otra.

[frankenphp]: https://frankenphp.dev/
