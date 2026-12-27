<!-- source_blob: 90f4b9ee074e -->
<h1 align="center">
  <picture>
    <source media="(prefers-color-scheme: dark)" srcset="../assets/logo-dark.svg">
    <img src="../assets/logo.svg" alt="Eyrie" width="448">
  </picture>
</h1>

<p align="center">
  <a href="https://github.com/Ostrel-php/Eyrie/actions/workflows/ci.yaml"><img src="https://github.com/Ostrel-php/Eyrie/actions/workflows/ci.yaml/badge.svg?branch=main" alt="CI"></a>
  <a href="https://ostrel-php.github.io/Eyrie/coverage/"><img src="https://img.shields.io/endpoint?url=https%3A%2F%2Fostrel-php.github.io%2FEyrie%2Fcoverage.json" alt="Code coverage"></a>
  <a href="https://packagist.org/packages/ostrel-php/eyrie"><img src="https://img.shields.io/packagist/v/ostrel-php/eyrie" alt="Packagist version"></a>
  <img src="https://img.shields.io/badge/PHP-8.4%20%7C%208.5%20%7C%208.6-777bb4" alt="PHP 8.4, 8.5, 8.6">
  <img src="https://img.shields.io/badge/databases-PostgreSQL%20%7C%20MySQL%20%7C%20MariaDB%20%7C%20SQLite-336791" alt="PostgreSQL, MySQL, MariaDB, SQLite">
  <img src="https://img.shields.io/badge/PHPStan-level%20max-brightgreen" alt="PHPStan level max">
  <a href="../../LICENSE"><img src="https://img.shields.io/packagist/l/ostrel-php/eyrie" alt="License"></a>
  <a href="https://ostrel-php.github.io/Eyrie/es/"><img src="https://img.shields.io/badge/docs-ostrel--php.github.io%2FEyrie-ff8a42" alt="Documentation"></a>
</p>

[English][en] | [Français][fr] | **Español** | [Italiano][it] | [Deutsch][de] | [Português (Brasil)][pt-br]

Eyrie es un ORM para PHP inspirado en LINQ to Entities: las consultas son closures de PHP simples, comprobadas por tu IDE y por el análisis estático, y traducidas a SQL. Forma parte del ecosistema [Ostrel][ostrel].

> **Estado:** Eyrie sigue el versionado semántico desde la 1.0: una versión menor o de corrección no rompe la API pública. ¿Vienes de la 0.12? Lee [UPGRADE-1.0.md](../../UPGRADE-1.0.md).

## ¿Por qué Eyrie?

- **Las consultas son PHP:** sin cadenas DQL. `fn(User $u) => $u->age >= $min` tiene autocompletado, se puede refactorizar y su tipado se comprueba.
- **También documentos:** las mismas closures consultan [MongoDB][documents], con objetos embebidos y listas (experimental).
- **Rápido por defecto:** cada closure se traduce una sola vez y después se sirve desde memoria (modo worker) o desde una caché de archivos apoyada en opcache (php-fpm).
- **Errores explícitos:** una expresión que no se puede traducir lanza una `UntranslatableExpression` con su archivo y su línea, la primera vez que se ejecuta la consulta o al precalentar la caché. La regla de PHPStan, y el comando `eyrie:lint` del bundle de Symfony, la señalan antes de que se ejecute el código. Nada se evalúa en memoria de forma silenciosa.
- **Se conserva la semántica de PHP:** `$u->nickname !== 'ada'` también incluye los nicknames `NULL`, como en PHP.
- **Tus entidades son el esquema:** migraciones SQL generadas a partir de ellas y una comprobación de la base de datos para la CI. No hace falta ninguna otra herramienta.
- **Independiente del runtime:** funciona con [FrankenPHP][frankenphp] (incluido el modo worker) y con php-fpm + nginx.
- **Listo para tu framework:** un bundle de Symfony, un service provider de Laravel y un bridge para [Ostrel][ostrel], todos opcionales.

## Un vistazo

```php
$users = $db->from(User::class)
    ->where(fn(User $u) => $u->age >= $min && str_starts_with($u->email, $prefix))
    ->orderByDescending(fn(User $u) => $u->createdAt)
    ->select(fn(User $u) => new UserSummary($u->id, label: $u->firstName . ' ' . $u->lastName))
    ->take(20)
    ->toList();
```

`$min`, `$prefix` y la clase `UserSummary` son tus propios valores y tu propia clase: la [guía de inicio][getting-started] construye un ejemplo completo, desde la entidad hasta la primera consulta.

A partir de PHP 8.5, el operador pipe también funciona dentro de las consultas:

```php
->where(fn(User $u) => ($u->email |> trim(...) |> strtolower(...)) === $email)
```

## Requisitos

- PHP 8.4.28 o superior en la rama 8.4, 8.5.13 o superior en la rama 8.5, o PHP 8.6
- PostgreSQL con la extensión `pdo_pgsql`, [MySQL][mysql] 8.4 o MariaDB 10.11 con `pdo_mysql`, o [SQLite][sqlite] 3.40 con `pdo_sqlite`
- Para los documentos: MongoDB 8.0 con la extensión `mongodb`
- La extensión `mbstring`
- Opcional: Symfony 8.2, Laravel 13 u Ostrel 1.0

## Instalación

```bash
composer require ostrel-php/eyrie
```

En una aplicación Symfony, declara primero el [repositorio de recetas de Eyrie][recipes]: Flex registra entonces el bundle y crea su configuración. Laravel descubre el service provider. El [sitio de documentación][site] tiene una guía para cada uno.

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

Para proponer un cambio, lee [CONTRIBUTING.md](../../CONTRIBUTING.md). Para informar de una vulnerabilidad, lee [SECURITY.md](../../SECURITY.md).

## Documentación

Las guías están en el [sitio de documentación][site]. Los documentos de diseño están en inglés:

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
[site]: https://ostrel-php.github.io/Eyrie/es/
[getting-started]: https://ostrel-php.github.io/Eyrie/es/getting-started/
[documents]: https://ostrel-php.github.io/Eyrie/es/guides/documents/
[mysql]: https://ostrel-php.github.io/Eyrie/es/guides/mysql/
[sqlite]: https://ostrel-php.github.io/Eyrie/es/guides/sqlite/
[recipes]: https://github.com/Ostrel-php/eyrie-recipes
[roadmap]: ../roadmap.md
[adr]: ../adr/
[benchmark]: ../benchmark.md
[changelog]: ../../CHANGELOG.md
[license]: ../../LICENSE
