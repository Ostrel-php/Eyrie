<!-- source_blob: a3ea89cd3e04 -->
<h1 align="center">
  <picture>
    <source media="(prefers-color-scheme: dark)" srcset="../assets/logo-dark.svg">
    <img src="../assets/logo.svg" alt="Eyrie" width="448">
  </picture>
</h1>

[English][en] | [Français][fr] | **Español** | [Italiano][it] | [Deutsch][de] | [Português (Brasil)][pt-br]

Eyrie es un ORM para PHP inspirado en LINQ to Entities: las consultas son closures de PHP simples, comprobadas por tu IDE y por el análisis estático, y traducidas a SQL. Forma parte del ecosistema [Ostrel][ostrel].

> **Estado:** Eyrie es un spike técnico. Todavía no se ha publicado ninguna versión y cualquier API puede cambiar.

## ¿Por qué Eyrie?

- **Las consultas son PHP:** sin cadenas DQL. `fn(User $u) => $u->age >= $min` tiene autocompletado, se puede refactorizar y su tipado se comprueba.
- **Rápido por defecto:** cada closure se traduce una sola vez y después se sirve desde memoria (modo worker) o desde una caché de archivos apoyada en opcache (php-fpm).
- **Errores explícitos:** una expresión que no se puede traducir lanza una excepción en la compilación, con su archivo y su línea. Nada se evalúa en memoria de forma silenciosa.
- **Se conserva la semántica de PHP:** `$u->nickname !== 'ada'` también incluye los nicknames `NULL`, como en PHP.
- **Independiente del runtime:** funciona con [FrankenPHP][frankenphp] (incluido el modo worker) y con php-fpm + nginx.

## Un vistazo

```php
$users = $db->from(User::class)
    ->where(fn(User $u) => $u->age >= $min && str_starts_with($u->email, $prefix))
    ->orderByDescending(fn(User $u) => $u->createdAt)
    ->select(fn(User $u) => new UserSummary($u->id, label: $u->firstName . ' ' . $u->lastName))
    ->take(20)
    ->toList();
```

A partir de PHP 8.5, el operador pipe también funciona dentro de las consultas:

```php
->where(fn(User $u) => ($u->email |> trim(...) |> strtolower(...)) === $email)
```

## Requisitos

- PHP 8.4.28 o superior en la rama 8.4, 8.5.13 o superior en la rama 8.5, o PHP 8.6
- PostgreSQL (le seguirán otras bases de datos)

## Desarrollo

Todo se ejecuta en Docker. `PHP_VERSION` elige la versión de PHP (por defecto: 8.4).

```bash
make install
make up                     # RUNTIME=fpm (default), frankenphp or frankenphp-worker
make test
make smoke
PHP_VERSION=8.6 make up test
docker compose run --rm php php bench/compile.php
make help                   # every target
```

## Documentación

Las guías están en el [sitio de documentación][site]. Los documentos de diseño solo están disponibles en inglés.

- [Hoja de ruta][roadmap]
- [Benchmark frente a Doctrine][benchmark]
- [Architecture Decision Records][adr]

## Licencia

Eyrie se distribuye bajo la [Mozilla Public License 2.0][license] (MPL-2.0).

[en]: ../../README.md
[fr]: ../fr/README.md
[it]: ../it/README.md
[de]: ../de/README.md
[pt-br]: ../pt-br/README.md
[ostrel]: https://github.com/Ostrel-php/ostrel
[frankenphp]: https://frankenphp.dev/
[site]: https://ostrel-php.github.io/Eyrie/
[roadmap]: ../roadmap.md
[adr]: ../adr/
[benchmark]: ../benchmark.md
[license]: ../../LICENSE
